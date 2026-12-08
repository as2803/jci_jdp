<?php
declare(strict_types=1);
require_once __DIR__.'/supplier_payables.php';

function supplier_match_order(PDO $pdo,int $id,bool $lock=false): ?array
{
    $args=[$id];
    $scope=workflow_scope_filter('p.office_id','o.region_id',$args);
    $query=$pdo->prepare('SELECT p.*,v.name vendor_name,v.vendor_code,o.name office_name
        FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id
        WHERE p.id=? AND o.is_active=1'.$scope.($lock ? ' FOR UPDATE' : ''));
    $query->execute($args);
    return $query->fetch() ?: null;
}

function supplier_match_receipts(PDO $pdo,int $poId,int $excludedInvoice=0): array
{
    $query=$pdo->prepare("SELECT g.id receipt_item_id,r.id receipt_id,r.receipt_number,r.received_on,g.batch_number,
            i.id po_item_id,i.line_number,i.quantity ordered,i.unit_price,i.gst_rate,p.sku,p.name,p.unit,
            g.quantity_accepted,COALESCE(billed.quantity,0) reserved,
            g.quantity_accepted-COALESCE(billed.quantity,0) available
        FROM purchase_order_items i JOIN products p ON p.id=i.product_id
        JOIN goods_receipt_items g ON g.purchase_order_item_id=i.id
        JOIN goods_receipts r ON r.id=g.goods_receipt_id AND r.purchase_order_id=i.purchase_order_id
        LEFT JOIN (
            SELECT a.receipt_item_id,SUM(a.quantity) quantity
            FROM supplier_invoice_allocations a JOIN supplier_invoice_items l ON l.id=a.invoice_item_id
            JOIN supplier_invoice_versions ver ON ver.id=l.version_id
            JOIN supplier_invoices v ON v.id=ver.invoice_id
            WHERE v.purchase_order_id=? AND v.status IN ('submitted','approved') AND v.id<>?
              AND ver.id=(SELECT MAX(latest.id) FROM supplier_invoice_versions latest WHERE latest.invoice_id=v.id)
            GROUP BY a.receipt_item_id
        ) billed ON billed.receipt_item_id=g.id
        WHERE i.purchase_order_id=? AND g.quantity_accepted>0
        ORDER BY i.line_number,r.received_on,r.id,g.id");
    $query->execute([$poId,$excludedInvoice,$poId]);
    return $query->fetchAll();
}

function supplier_invoice_minor(string $value,int $places,string $label): int
{
    $value=trim($value);
    $wholeDigits=14-$places;
    if (!preg_match('/\A[0-9]{1,'.$wholeDigits.'}(?:\.[0-9]{1,'.$places.'})?\z/',$value)) {
        throw new DomainException('Enter a valid '.$label.' with up to '.$places.' decimal places.');
    }
    [$whole,$fraction]=array_pad(explode('.',$value,2),2,'');
    return (int)($whole.str_pad($fraction,$places,'0',STR_PAD_RIGHT));
}

function supplier_invoice_decimal(int $minor,int $places): string
{
    $digits=str_pad((string)$minor,$places+1,'0',STR_PAD_LEFT);
    return substr($digits,0,-$places).'.'.substr($digits,-$places);
}

function calculate_supplier_invoice_match(PDO $pdo,int $poId,int $invoiceId,array $input): array
{
    $allocations=$input['allocations'] ?? null;
    $billLines=$input['bill_lines'] ?? null;
    $total=$input['invoice_total'] ?? null;
    if (!is_array($allocations) || !is_array($billLines) || !is_string($total)) {
        throw new DomainException('Enter the supplier invoice total and at least one accepted receipt quantity.');
    }

    $receipts=array_column(supplier_match_receipts($pdo,$poId,$invoiceId),null,'receipt_item_id');
    $reservedByLine=[];
    foreach ($receipts as $receipt) {
        $lineId=(int)$receipt['po_item_id'];
        $reservedByLine[$lineId]=($reservedByLine[$lineId] ?? 0)+supplier_invoice_minor((string)$receipt['reserved'],3,'already billed quantity');
    }
    $lines=[];
    foreach ($allocations as $id=>$raw) {
        if (!is_string($raw)) { throw new DomainException('Enter valid quantities for the selected receipts.'); }
        if (trim($raw)==='') { continue; }
        $quantity=supplier_invoice_minor($raw,3,'invoice quantity');
        if ($quantity===0) { continue; }
        $receipt=$receipts[$id] ?? null;
        if (!$receipt || (float)$receipt['available']<=0
            || $quantity>supplier_invoice_minor((string)$receipt['available'],3,'available receipt quantity')) {
            throw new DomainException('A billed quantity exceeds the accepted, unbilled quantity on the selected receipt.');
        }
        $lineId=(int)$receipt['po_item_id'];
        if (!isset($lines[$lineId])) {
            $lines[$lineId]=['receipt'=>$receipt,'quantity_milli'=>0,'allocations'=>[]];
        }
        $lines[$lineId]['quantity_milli']+=$quantity;
        $lines[$lineId]['allocations'][(int)$id]=$quantity;
    }
    if (!$lines) { throw new DomainException('Enter a positive billed quantity against an accepted goods receipt.'); }
    foreach ($billLines as $lineId=>$bill) {
        if (!is_array($bill) || !is_string($bill['gst_amount'] ?? '')) {
            throw new DomainException('Enter valid invoice prices and GST amounts.');
        }
        if (!isset($lines[$lineId]) && trim($bill['gst_amount'] ?? '')!==''
            && supplier_invoice_minor($bill['gst_amount'],2,'GST amount')!==0) {
            throw new DomainException('GST was entered for a product without a billed quantity.');
        }
    }

    ksort($lines,SORT_NUMERIC);
    $taxableTotal=0;
    $gstTotal=0;
    $calc=$pdo->prepare('SELECT taxable,ROUND(taxable*CAST(? AS DECIMAL(5,2))/100,2) gst
        FROM (SELECT ROUND(CAST(? AS DECIMAL(14,3))*CAST(? AS DECIMAL(14,2)),2) taxable) computed');
    foreach ($lines as $lineId=>&$line) {
        $poLine=$line['receipt'];
        $bill=$billLines[$lineId] ?? [];
        $price=$bill['unit_price'] ?? null;
        $gst=$bill['gst_amount'] ?? null;
        $label='PO line '.$poLine['line_number'].' ('.$poLine['sku'].')';
        if (!is_string($price) || !is_string($gst) || trim($gst)==='') {
            throw new DomainException($label.': enter the supplier unit price and GST amount. Enter 0 if GST is zero.');
        }
        $priceCents=supplier_invoice_minor($price,2,'unit price');
        if ($priceCents!==supplier_invoice_minor((string)$poLine['unit_price'],2,'PO unit price')) {
            throw new DomainException($label.': supplier unit price differs from the approved purchase order.');
        }
        if ($line['quantity_milli']+$reservedByLine[$lineId]>supplier_invoice_minor((string)$poLine['ordered'],3,'PO quantity')) {
            throw new DomainException($label.': billed quantity exceeds the purchase order quantity.');
        }
        $line['quantity']=supplier_invoice_decimal($line['quantity_milli'],3);
        $line['unit_price']=supplier_invoice_decimal($priceCents,2);
        $calc->execute([$poLine['gst_rate'],$line['quantity'],$line['unit_price']]);
        $expected=$calc->fetch();
        $taxable=supplier_invoice_minor($expected['taxable'],2,'taxable amount');
        $gstCents=supplier_invoice_minor($gst,2,'GST amount');
        if ($gstCents!==supplier_invoice_minor($expected['gst'],2,'expected GST amount')) {
            throw new DomainException($label.': supplier GST differs from the approved PO calculation (expected INR '.$expected['gst'].').');
        }
        $line['taxable_amount']=supplier_invoice_decimal($taxable,2);
        $line['gst_amount']=supplier_invoice_decimal($gstCents,2);
        $line['gst_rate']=$poLine['gst_rate'];
        ksort($line['allocations'],SORT_NUMERIC);
        $taxableTotal+=$taxable;
        $gstTotal+=$gstCents;
        unset($line['receipt'],$line['quantity_milli']);
    }
    unset($line);
    if ($taxableTotal+$gstTotal!==supplier_invoice_minor($total,2,'invoice total')) {
        throw new DomainException('The supplier invoice total differs from the matched taxable amount plus GST (expected INR '
            .supplier_invoice_decimal($taxableTotal+$gstTotal,2).').');
    }
    return [
        'taxable_amount'=>supplier_invoice_decimal($taxableTotal,2),'gst_amount'=>supplier_invoice_decimal($gstTotal,2),
        'invoice_total'=>supplier_invoice_decimal($taxableTotal+$gstTotal,2),'lines'=>$lines,
    ];
}

function submit_supplier_invoice_match(PDO $pdo,int $poId,int $invoiceId,array $input): int
{
    $order=supplier_match_order($pdo,$poId,true);
    if (!$order || $order['status']!=='released') { throw new DomainException('Select a released purchase order in your office scope.'); }
    $number=is_string($input['invoice_number'] ?? null) ? trim($input['invoice_number']) : '';
    $date=$input['invoice_date'] ?? null;
    $key=$input['request_key'] ?? null;
    if ($number==='' || mb_strlen($number)>100 || preg_match('/[\x00-\x1f\x7f]/',$number)
        || !is_string($date) || str_contains($date,"\0") || !valid_iso_date($date) || $date>date('Y-m-d')
        || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter the supplier invoice number and a valid invoice date on or before today.');
    }

    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT v.id,v.purchase_order_id,s.submitted_by,s.payload_hash FROM supplier_invoice_versions s
        JOIN supplier_invoices v ON v.id=s.invoice_id WHERE s.request_key=?');
    $query->execute([$key]);
    $prior=$query->fetch();
    $payloadHash=hash('sha256',serialize([$invoiceId,$poId,$number,$date,$input['invoice_total'] ?? null,$input['bill_lines'] ?? null,$input['allocations'] ?? null]));
    if ($prior) {
        if ((int)$prior['purchase_order_id']!==$poId || (int)$prior['submitted_by']!==$actor || $prior['payload_hash']!==$payloadHash) {
            throw new DomainException('This invoice form has already been submitted. Open a new form.');
        }
        return (int)$prior['id'];
    }

    if ($invoiceId) {
        $query=$pdo->prepare('SELECT status,invoice_number FROM supplier_invoices WHERE id=? AND purchase_order_id=? FOR UPDATE');
        $query->execute([$invoiceId,$poId]);
        $invoice=$query->fetch();
        if (!$invoice || $invoice['status']!=='returned') {
            throw new DomainException('Only returned invoices can be corrected and resubmitted.');
        }
    }
    $query=$pdo->prepare('SELECT id FROM supplier_invoices WHERE vendor_id=? AND invoice_number=? AND id<>?');
    $query->execute([$order['vendor_id'],$number,$invoiceId]);
    if ($query->fetchColumn()) { throw new DomainException('This invoice number is already registered for this supplier.'); }

    $match=calculate_supplier_invoice_match($pdo,$poId,$invoiceId,$input);
    if (!$invoiceId) {
        $pdo->prepare("INSERT INTO supplier_invoices(purchase_order_id,vendor_id,office_id,invoice_number,status)
            VALUES(?,?,?,?,'submitted')")->execute([$poId,$order['vendor_id'],$order['office_id'],$number]);
        $invoiceId=(int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("UPDATE supplier_invoices SET invoice_number=?,status='submitted',reviewed_by=NULL,reviewed_at=NULL,review_comment=NULL WHERE id=?")
            ->execute([$number,$invoiceId]);
    }

    $pdo->prepare('INSERT INTO supplier_invoice_versions
        (invoice_id,invoice_number,invoice_date,taxable_amount,gst_amount,invoice_total,submitted_by,request_key,payload_hash)
        VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$invoiceId,$number,$date,$match['taxable_amount'],$match['gst_amount'],$match['invoice_total'],$actor,$key,$payloadHash]);
    $version=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO supplier_invoice_items
        (version_id,purchase_order_item_id,quantity,unit_price,gst_rate,taxable_amount,gst_amount) VALUES(?,?,?,?,?,?,?)');
    $allocate=$pdo->prepare('INSERT INTO supplier_invoice_allocations(invoice_item_id,receipt_item_id,quantity) VALUES(?,?,?)');
    foreach ($match['lines'] as $lineId=>$line) {
        $insert->execute([$version,$lineId,$line['quantity'],$line['unit_price'],$line['gst_rate'],$line['taxable_amount'],$line['gst_amount']]);
        $item=(int)$pdo->lastInsertId();
        foreach ($line['allocations'] as $receiptId=>$quantity) {
            $allocate->execute([$item,$receiptId,supplier_invoice_decimal($quantity,3)]);
        }
    }
    audit($pdo,'submit_match','supplier_invoice',$invoiceId,[
        'purchase_order_id'=>$poId,'supplier_id'=>$order['vendor_id'],'version_id'=>$version,'invoice_total'=>$match['invoice_total'],
    ]);
    return $invoiceId;
}

function review_supplier_invoice_match(PDO $pdo,int $id,int $expectedVersion,string $decision,string $comment,?string $dueOn=null): void
{
    $query=$pdo->prepare('SELECT purchase_order_id FROM supplier_invoices WHERE id=?');
    $query->execute([$id]);
    $poId=$query->fetchColumn();
    $order=$poId ? supplier_match_order($pdo,(int)$poId,true) : null;
    if (!$order || $order['status']!=='released') { throw new DomainException('The matched purchase order is unavailable.'); }

    $query=$pdo->prepare('SELECT v.status,s.id version_id,s.submitted_by FROM supplier_invoices v
        JOIN supplier_invoice_versions s ON s.id=(SELECT MAX(latest.id) FROM supplier_invoice_versions latest WHERE latest.invoice_id=v.id)
        WHERE v.id=? FOR UPDATE');
    $query->execute([$id]);
    $invoice=$query->fetch();
    $actor=(int)user()['id'];
    if (!$invoice || $invoice['status']!=='submitted' || $actor===(int)$invoice['submitted_by']) {
        throw new DomainException('A different Finance reviewer must decide on a submitted match.');
    }
    if ((int)$invoice['version_id']!==$expectedVersion) {
        throw new DomainException('The invoice version changed. Open the latest version before reviewing it.');
    }
    if (!in_array($decision,['approved','returned'],true) || mb_strlen($comment)>500 || ($decision==='returned' && $comment==='')) {
        throw new DomainException('Enter a valid review decision and a correction reason when returning the invoice.');
    }
    if ($decision==='approved') {
        $query=$pdo->prepare('SELECT a.receipt_item_id,a.quantity FROM supplier_invoice_allocations a
            JOIN supplier_invoice_items i ON i.id=a.invoice_item_id WHERE i.version_id=?');
        $query->execute([$invoice['version_id']]);
        $rows=$query->fetchAll();
        $available=array_column(supplier_match_receipts($pdo,(int)$poId,$id),null,'receipt_item_id');
        foreach ($rows as $row) {
            $receipt=$available[$row['receipt_item_id']] ?? null;
            if (!$receipt || (float)$row['quantity']>(float)$receipt['available']) {
                throw new DomainException('The accepted receipt balances changed. Return the invoice for correction.');
            }
        }
        if (!$rows) { throw new DomainException('The invoice has no matched receipt allocations.'); }
    }
    $pdo->prepare('UPDATE supplier_invoices SET status=?,reviewed_by=?,reviewed_at=NOW(),review_comment=? WHERE id=?')
        ->execute([$decision,$actor,$comment!=='' ? $comment : null,$id]);
    if ($decision==='approved') { supplier_payable_invoice($pdo,$id,$expectedVersion,$dueOn); }
    audit($pdo,$decision,'supplier_invoice',$id,['version_id'=>$invoice['version_id'],'comment'=>$comment]);
}

function find_supplier_invoice_match(PDO $pdo,int $id): ?array
{
    $args=[$id];
    $scope=workflow_scope_filter('v.office_id','o.region_id',$args);
    $query=$pdo->prepare('SELECT v.*,p.po_number,s.name vendor_name,s.vendor_code,o.name office_name,r.name reviewer
        FROM supplier_invoices v JOIN purchase_orders p ON p.id=v.purchase_order_id JOIN vendors s ON s.id=v.vendor_id
        JOIN offices o ON o.id=v.office_id LEFT JOIN users r ON r.id=v.reviewed_by
        WHERE v.id=? AND o.is_active=1'.$scope);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function supplier_invoice_versions(PDO $pdo,int $id): array
{
    $query=$pdo->prepare('SELECT ver.*,u.name submitter FROM supplier_invoice_versions ver JOIN users u ON u.id=ver.submitted_by
        WHERE ver.invoice_id=? ORDER BY ver.id DESC');
    $query->execute([$id]);
    return array_column($query->fetchAll(),null,'id');
}

function supplier_invoice_version_items(PDO $pdo,int $version): array
{
    $query=$pdo->prepare('SELECT l.*,p.sku,p.name,p.unit,i.line_number FROM supplier_invoice_items l
        JOIN purchase_order_items i ON i.id=l.purchase_order_item_id JOIN products p ON p.id=i.product_id
        WHERE l.version_id=? ORDER BY i.line_number');
    $query->execute([$version]);
    $items=$query->fetchAll();
    $query=$pdo->prepare('SELECT a.*,r.id receipt_id,r.receipt_number,r.received_on,g.batch_number
        FROM supplier_invoice_allocations a JOIN supplier_invoice_items l ON l.id=a.invoice_item_id
        JOIN goods_receipt_items g ON g.id=a.receipt_item_id JOIN goods_receipts r ON r.id=g.goods_receipt_id
        WHERE l.version_id=? ORDER BY r.received_on,r.id,g.id');
    $query->execute([$version]);
    $allocations=[];
    foreach ($query as $row) { $allocations[(int)$row['invoice_item_id']][]=$row; }
    return [$items,$allocations];
}

function supplier_invoice_match_page(PDO $pdo,string $method): never
{
    require_access('finance','view');
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $poId=filter_var($_GET['po_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $edit=isset($_GET['edit']);
    $state=[];
    $error='';
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        $poId=filter_var($_POST['po_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        if (!in_array($action,['submit','approved','returned'],true)) { http_response_code(405); exit; }
        require_access('finance',$action==='submit' ? 'create' : 'approve');
        try {
            if ($action!=='submit') { workflow_check_approval_role($pdo,'supplier_invoice_review'); }
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            if ($action==='submit') {
                if (($_POST['form_complete'] ?? null)!=='1') {
                    throw new DomainException('The invoice form was incomplete. Reload it and enter the billed quantities again.');
                }
                $id=submit_supplier_invoice_match($pdo,$poId,$id,$_POST);
            } else {
                $comment=is_string($_POST['comment'] ?? null) ? trim($_POST['comment']) : '';
                $version=filter_var($_POST['version_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$version) { throw new DomainException('Open the latest invoice version before reviewing it.'); }
                $dueOn=is_string($_POST['due_on'] ?? null) ? $_POST['due_on'] : null;
                review_supplier_invoice_match($pdo,$id,$version,$action,$comment,$dueOn);
            }
            $pdo->commit();
            flash(match($action) {
                'submit'=>'Invoice matched and submitted for independent approval.',
                'approved'=>'Supplier invoice approved and posted to payables.',
                'returned'=>'Invoice returned for correction. Receipt quantities are available for matching again.',
            });
            go('supplier-invoice-matching?id='.$id);
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($failure instanceof DomainException) {
                $error=$failure->getMessage();
            } else {
                error_log($failure->getMessage());
                $error='The supplier invoice could not be saved. Refresh the purchase order balances and try again.';
            }
            if ($action!=='submit') {
                flash($error,'error');
                go('supplier-invoice-matching?id='.$id);
            }
            $state=$_POST;
            $edit=true;
            http_response_code(422);
        }
    }

    $invoice=$id ? find_supplier_invoice_match($pdo,$id) : null;
    if ($id && !$invoice) { http_response_code(404); exit('Supplier invoice not found in your scope.'); }

    if (($invoice && $edit) || (!$invoice && $poId)) {
        require_access('finance','create');
        if ($invoice && $invoice['status']!=='returned') {
            flash('Only returned invoices can be edited.','error');
            go('supplier-invoice-matching?id='.$id);
        }
        $poId=$invoice ? (int)$invoice['purchase_order_id'] : $poId;
        $order=supplier_match_order($pdo,$poId);
        if (!$order || $order['status']!=='released') {
            flash('Select a released purchase order.','error');
            go('supplier-invoice-matching');
        }
        if ($invoice && !$state) {
            $versions=supplier_invoice_versions($pdo,$id);
            $version=reset($versions);
            [$items,$allocations]=supplier_invoice_version_items($pdo,(int)$version['id']);
            $state=$version;
            unset($state['request_key']);
            foreach ($items as $item) {
                $state['bill_lines'][$item['purchase_order_item_id']]=$item;
                foreach ($allocations[$item['id']] ?? [] as $allocation) {
                    $state['allocations'][$allocation['receipt_item_id']]=$allocation['quantity'];
                }
            }
        }
        show_supplier_invoice_match_form($order,supplier_match_receipts($pdo,$poId,$id),$id,$state,$error);
        exit;
    }

    if ($invoice) {
        $versions=supplier_invoice_versions($pdo,$id);
        $latest=reset($versions);
        $requested=filter_var($_GET['version'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $version=$requested ? ($versions[$requested] ?? null) : $latest;
        if (!$version) { http_response_code(404); exit('Invoice version not found.'); }
        [$items,$allocations]=supplier_invoice_version_items($pdo,(int)$version['id']);
        $query=$pdo->prepare('SELECT id FROM supplier_payables WHERE supplier_invoice_id=?');
        $query->execute([$id]);
        show_supplier_invoice_match_detail($invoice,$latest,$version,$items,$allocations,$versions,(int)$query->fetchColumn());
        exit;
    }

    $args=[];
    $scope=workflow_scope_filter('v.office_id','o.region_id',$args);
    $search=is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,100) : '';
    if ($search!=='') {
        $scope.=' AND (v.invoice_number LIKE ? OR p.po_number LIKE ? OR s.name LIKE ?)';
        array_push($args,...array_fill(0,3,'%'.$search.'%'));
    }
    $query=$pdo->prepare('SELECT v.*,p.po_number,s.name vendor_name,o.name office_name,ver.invoice_date,ver.invoice_total
        FROM supplier_invoices v JOIN purchase_orders p ON p.id=v.purchase_order_id JOIN vendors s ON s.id=v.vendor_id
        JOIN offices o ON o.id=v.office_id
        JOIN supplier_invoice_versions ver ON ver.id=(SELECT MAX(latest.id) FROM supplier_invoice_versions latest WHERE latest.invoice_id=v.id)
        WHERE o.is_active=1'.$scope.' ORDER BY ver.id DESC LIMIT 200');
    $query->execute($args);
    $invoices=$query->fetchAll();
    $orders=[];
    if (can_access('finance','create')) {
        $args=[];
        $scope=workflow_scope_filter('p.office_id','o.region_id',$args);
        $query=$pdo->prepare("SELECT p.id,p.po_number,s.name vendor_name,o.name office_name
            FROM purchase_orders p JOIN vendors s ON s.id=p.vendor_id JOIN offices o ON o.id=p.office_id
            WHERE p.status='released' AND o.is_active=1".$scope."
            AND EXISTS(SELECT 1 FROM goods_receipts g JOIN goods_receipt_items gi ON gi.goods_receipt_id=g.id
                       WHERE g.purchase_order_id=p.id AND gi.quantity_accepted>0) ORDER BY p.id DESC LIMIT 200");
        $query->execute($args);
        $orders=$query->fetchAll();
    }
    show_supplier_invoice_match_register($invoices,$orders,$search);
    exit;
}

function show_supplier_invoice_match_register(array $invoices,array $orders,string $search): void
{
    layout('Supplier invoice matching',function () use ($invoices,$orders,$search) { ?>
        <?php if (can_access('finance','create')): ?>
            <div class="card formcard"><div class="section"><div><h3>Match a supplier invoice</h3>
                <p>Choose a released purchase order with accepted goods receipts.</p></div></div>
                <?php if ($orders): ?>
                    <form method="get" class="compact-form">
                        <label>Purchase order<select name="po_id" required>
                            <option value="">Select purchase order</option>
                            <?php foreach ($orders as $order): ?>
                                <option value="<?=(int)$order['id']?>"><?=e($order['po_number'].' / '.$order['vendor_name'].' / '.$order['office_name'])?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <button class="btn">Open matching form</button>
                    </form>
                <?php else: ?><p>No released purchase orders with accepted receipts in your scope.</p><?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Supplier invoice register</h3></div>
            <form method="get" class="compact-form">
                <label>Find invoice<input type="search" name="q" value="<?=e($search)?>" placeholder="Invoice, PO or supplier" maxlength="100"></label>
                <button class="btn">Search</button>
            </form>
            <div class="scroll"><table>
                <thead><tr><th>Invoice</th><th>Date</th><th>Supplier</th><th>PO</th><th>Office</th><th>Total (INR)</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($invoices as $invoice): ?>
                    <tr><td><a href="<?=e(url('supplier-invoice-matching?id='.$invoice['id']))?>"><?=e($invoice['invoice_number'])?></a></td>
                        <td><?=e($invoice['invoice_date'])?></td><td><?=e($invoice['vendor_name'])?></td>
                        <td><?=e($invoice['po_number'])?></td><td><?=e($invoice['office_name'])?></td>
                        <td><?=e($invoice['invoice_total'])?></td><td><?=e(ucfirst($invoice['status']))?></td></tr>
                <?php endforeach; ?>
                <?php if (!$invoices): ?><tr><td colspan="7">No matching supplier invoice records.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
}

function show_supplier_invoice_match_form(array $order,array $receipts,int $id,array $state,string $error): void
{
    $groups=[];
    foreach ($receipts as $row) { $groups[$row['po_item_id']][]=$row; }
    $billed=is_array($state['bill_lines'] ?? null) ? $state['bill_lines'] : [];
    $allocated=is_array($state['allocations'] ?? null) ? $state['allocations'] : [];
    $key=is_string($state['request_key'] ?? null) ? $state['request_key'] : bin2hex(random_bytes(32));
    layout('Match supplier invoice',function () use ($order,$id,$state,$error,$groups,$billed,$allocated,$key) { ?>
        <div class="card formcard">
            <div class="section"><div><h3><?=e($order['po_number'].' / '.$order['vendor_name'])?></h3>
                <p><?=e($order['office_name'])?></p><p>Allocate the supplier quantities to accepted receipt lines. Enter the supplier unit price and total GST for each billed PO line.</p>
            </div></div>
            <?php if ($error!==''): ?><p role="alert" class="notice"><?=e($error)?></p><?php endif; ?>
            <?php if (!$groups): ?><p>No accepted receipt lines are available.</p><?php else: ?>
                <form method="post" action="<?=e(url('supplier-invoice-matching'))?>">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=$id?>">
                    <input type="hidden" name="po_id" value="<?=(int)$order['id']?>">
                    <input type="hidden" name="request_key" value="<?=e($key)?>">
                    <label>Supplier invoice number<input name="invoice_number" maxlength="100" value="<?=e(is_string($state['invoice_number'] ?? null) ? $state['invoice_number'] : '')?>" required></label>
                    <label>Invoice date<input name="invoice_date" type="date" max="<?=e(date('Y-m-d'))?>" value="<?=e(is_string($state['invoice_date'] ?? null) ? $state['invoice_date'] : date('Y-m-d'))?>" required></label>
                    <label>Supplier invoice total (INR)<input name="invoice_total" type="number" min="0" step="0.01" value="<?=e(is_string($state['invoice_total'] ?? null) ? $state['invoice_total'] : '')?>" required></label>
                    <?php foreach ($groups as $lineId=>$group): $po=$group[0]; ?>
                        <fieldset class="wide">
                            <legend><?=e('PO line '.$po['line_number'].' / '.$po['sku'].' '.$po['name'])?></legend>
                            <p>Ordered <?=e($po['ordered'].' '.$po['unit'])?> · PO unit price INR <?=e($po['unit_price'])?> · GST <?=e($po['gst_rate'])?>%</p>
                            <div class="scroll"><table>
                                <thead><tr><th>Goods receipt</th><th>Batch</th><th>Accepted</th><th>Reserved</th><th>Available</th><th>Billed quantity</th></tr></thead>
                                <tbody>
                                <?php foreach ($group as $receipt): $rid=(int)$receipt['receipt_item_id']; ?>
                                    <tr>
                                        <td><?=e($receipt['receipt_number'])?><small><?=e($receipt['received_on'])?></small></td>
                                        <td><?=e($receipt['batch_number'] ?? '—')?></td>
                                        <td><?=e($receipt['quantity_accepted'])?></td><td><?=e($receipt['reserved'])?></td><td><?=e($receipt['available'])?></td>
                                        <td><?php if ((float)$receipt['available']>0): ?>
                                            <input type="number" name="allocations[<?=$rid?>]" min="0" max="<?=e($receipt['available'])?>" step="0.001"
                                                value="<?=e(is_string($allocated[$rid] ?? null) ? $allocated[$rid] : '')?>" aria-label="<?=e('Billed quantity from '.$receipt['receipt_number'])?>">
                                            <?php else: ?>—<?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                            <label>Supplier unit price (INR)<input name="bill_lines[<?=(int)$lineId?>][unit_price]" type="number" min="0" step="0.01"
                                value="<?=e(is_string($billed[$lineId]['unit_price'] ?? null) ? $billed[$lineId]['unit_price'] : $po['unit_price'])?>"></label>
                            <label>Supplier GST for this PO line (INR)<input name="bill_lines[<?=(int)$lineId?>][gst_amount]" type="number" min="0" step="0.01"
                                value="<?=e(is_string($billed[$lineId]['gst_amount'] ?? null) ? $billed[$lineId]['gst_amount'] : '')?>"></label>
                        </fieldset>
                    <?php endforeach; ?>
                    <input type="hidden" name="form_complete" value="1">
                    <div class="actions wide"><button class="btn" name="action" value="submit">Match and submit</button></div>
                </form>
            <?php endif; ?>
        </div>
    <?php }, $id ? ['supplier-invoice-matching?id='.(int)$id, 'Supplier invoice match'] : ['supplier-invoice-matching', 'Supplier invoices']);
}

function show_supplier_invoice_match_detail(array $invoice,array $latest,array $version,array $items,array $allocations,array $versions,int $payableId): void
{
    $id=(int)$invoice['id'];
    $isLatest=$version['id']===$latest['id'];
    $canReview=$isLatest && $invoice['status']==='submitted' && can_access('finance','approve')
        && (int)user()['id']!==(int)$version['submitted_by'];
    layout('Supplier invoice match',function () use ($invoice,$version,$items,$allocations,$versions,$isLatest,$canReview,$id,$payableId) { ?>
        <div class="procurement-shortcuts">
            <?php if (can_access('procurement')): ?><a href="<?=e(url('purchase-order?id='.$invoice['purchase_order_id']))?>">View purchase order</a><?php endif; ?>
            <?php if ($payableId): ?><a href="<?=e(url('supplier-payables?id='.$payableId))?>">View payable and journal</a><?php endif; ?>
            <?php if ($invoice['status']==='returned' && can_access('finance','create')): ?>
                <a href="<?=e(url('supplier-invoice-matching?id='.$id.'&edit=1'))?>">Correct and resubmit</a>
            <?php endif; ?>
        </div>
        <div class="card"><div class="section"><div>
            <h3><?=e($version['invoice_number'].' / '.$invoice['vendor_name'])?></h3>
            <p><?=e($invoice['po_number'].' · '.$invoice['office_name'].' · '.$version['invoice_date'])?></p>
            <p><?=e($isLatest ? ucfirst($invoice['status']) : 'Historical submission')?> · Submitted by <?=e($version['submitter'])?></p>
            <p>Taxable INR <?=e($version['taxable_amount'])?> · GST INR <?=e($version['gst_amount'])?> · Total INR <?=e($version['invoice_total'])?></p>
            <?php if ($isLatest && $invoice['reviewer']): ?><p>Reviewed by <?=e($invoice['reviewer'])?> <?=e($invoice['reviewed_at'])?></p><?php endif; ?>
            <?php if ($isLatest && $invoice['review_comment']): ?><p><?=e($invoice['review_comment'])?></p><?php endif; ?>
        </div></div>
            <div class="scroll"><table>
                <thead><tr><th>PO line</th><th>Matched receipt quantities</th><th>Quantity</th><th>Unit price</th><th>Taxable</th><th>GST</th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><?=e($item['line_number'].' / '.$item['sku'].' '.$item['name'])?></td>
                        <td><?php foreach ($allocations[$item['id']] ?? [] as $entry): ?>
                            <div><?=e($entry['receipt_number'].' · '.$entry['quantity'].' '.$item['unit'])?>
                                <?php if ($entry['batch_number']): ?><small>Batch <?=e($entry['batch_number'])?></small><?php endif; ?></div>
                        <?php endforeach; ?></td>
                        <td><?=e($item['quantity'].' '.$item['unit'])?></td><td><?=e($item['unit_price'])?></td>
                        <td><?=e($item['taxable_amount'])?></td><td><?=e($item['gst_amount'].' ('.$item['gst_rate'].'%)')?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
        <?php if ($canReview): ?>
            <div class="card formcard"><div class="section"><h3>Independent Finance review</h3></div>
                <form method="post" action="<?=e(url('supplier-invoice-matching'))?>" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=$id?>">
                    <input type="hidden" name="version_id" value="<?=(int)$version['id']?>">
                    <label>Review comment<input name="comment" maxlength="500" placeholder="Required when returning an invoice"></label>
                    <label>Supplier due date (optional)<input type="date" name="due_on" min="<?=e($version['invoice_date'])?>"></label>
                    <button class="btn" name="action" value="approved">Approve match and post payable</button>
                    <button class="btn btn-light" name="action" value="returned">Return for correction</button>
                </form>
            </div>
        <?php endif; ?>
        <?php if ($isLatest && $invoice['status']==='approved' && !$payableId && can_access('finance','approve')): ?>
            <div class="card formcard"><div class="section"><h3>Post previously approved invoice</h3></div>
                <form method="post" class="compact-form" action="<?=e(url('supplier-payables'))?>">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="invoice_id" value="<?=$id?>">
                    <label>Supplier due date (optional)<input type="date" name="due_on" min="<?=e($version['invoice_date'])?>"></label>
                    <button class="btn" name="action" value="open">Post payable</button>
                </form>
            </div>
        <?php endif; ?>
        <?php if (count($versions)>1): ?>
            <div class="card"><div class="section"><h3>Submission history</h3></div>
                <ul><?php foreach ($versions as $entry): ?>
                    <li><a href="<?=e(url('supplier-invoice-matching?id='.$id.'&version='.$entry['id']))?>"><?=e($entry['submitted_at'].' / '.$entry['submitter'].' / '.$entry['invoice_number'])?></a></li>
                <?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
    <?php }, ['supplier-invoice-matching', 'Supplier invoices']);
}
