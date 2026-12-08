<?php
declare(strict_types=1);

function supplier_payable_invoice(PDO $pdo,int $invoiceId,int $versionId,?string $dueOn=null): int
{
    $args=[$versionId,$invoiceId];
    $scope=workflow_scope_filter('i.office_id','o.region_id',$args);
    $query=$pdo->prepare("SELECT i.id,i.invoice_number,v.invoice_total,v.taxable_amount,v.gst_amount,v.invoice_date
        FROM supplier_invoices i JOIN offices o ON o.id=i.office_id
        JOIN supplier_invoice_versions v ON v.invoice_id=i.id AND v.id=?
        WHERE i.id=? AND i.status='approved' AND o.is_active=1
          AND v.id=(SELECT MAX(latest.id) FROM supplier_invoice_versions latest WHERE latest.invoice_id=i.id)".$scope." FOR UPDATE");
    $query->execute($args);
    $invoice=$query->fetch();
    if (!$invoice) { throw new DomainException('Select an approved supplier invoice in your office scope.'); }

    $query=$pdo->prepare('SELECT id,invoice_version_id FROM supplier_payables WHERE supplier_invoice_id=?');
    $query->execute([$invoiceId]);
    if ($existing=$query->fetch()) {
        if ((int)$existing['invoice_version_id']!==$versionId) {
            throw new DomainException('A different invoice version has already been posted.');
        }
        return (int)$existing['id'];
    }
    $dueOn=$dueOn===null ? null : trim($dueOn);
    if ($dueOn==='' || $dueOn===null) {
        $dueOn=null;
    } elseif (str_contains($dueOn,"\0") || !valid_iso_date($dueOn) || $dueOn<$invoice['invoice_date']) {
        throw new DomainException('Enter a valid supplier due date on or after the invoice date.');
    }

    $total=supplier_invoice_minor($invoice['invoice_total'],2,'invoice total');
    $taxable=supplier_invoice_minor($invoice['taxable_amount'],2,'taxable amount');
    $gst=supplier_invoice_minor($invoice['gst_amount'],2,'GST amount');
    if ($taxable+$gst!==$total) { throw new DomainException('The invoice amounts do not balance.'); }

    $actor=(int)user()['id'];
    $pdo->prepare('INSERT INTO supplier_payables(supplier_invoice_id,invoice_version_id,due_on,opened_by) VALUES(?,?,?,?)')
        ->execute([$invoiceId,$versionId,$dueOn,$actor]);
    $id=(int)$pdo->lastInsertId();
    if ($total>0) {
        write_supplier_journal($pdo,$id,null,'invoice',[
            ['PURCHASE_CLEARING',$taxable,0],
            ['PURCHASE_TAX_CLEARING',$gst,0],
            ['SUPPLIER_PAYABLE',0,$total],
        ]);
    }
    audit($pdo,'open','supplier_payable',$id,['invoice_id'=>$invoiceId,'invoice_version_id'=>$versionId,'due_on'=>$dueOn,'amount'=>$invoice['invoice_total']]);
    return $id;
}

function write_supplier_journal(PDO $pdo,int $payable,?int $payment,string $kind,array $lines): void
{
    $debit=array_sum(array_column($lines,1));
    $credit=array_sum(array_column($lines,2));
    if ($debit<=0 || $debit!==$credit) { throw new DomainException('The supplier journal does not balance.'); }
    $source=$payment ?? $payable;
    $pdo->prepare('INSERT INTO supplier_journals(payable_id,payment_id,entry_type,source_id,posted_by) VALUES(?,?,?,?,?)')
        ->execute([$payable,$payment,$kind,$source,(int)user()['id']]);
    $journal=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO supplier_journal_lines(journal_id,account_code,debit,credit) VALUES(?,?,?,?)');
    foreach ($lines as [$account,$dr,$cr]) {
        if (!$dr && !$cr) { continue; }
        $insert->execute([$journal,$account,supplier_invoice_decimal($dr,2),supplier_invoice_decimal($cr,2)]);
    }
}

function supplier_payable_scope_sql(array &$args): string
{
    return ' AND o.is_active=1'.workflow_scope_filter('i.office_id','o.region_id',$args);
}

function supplier_payable_row(PDO $pdo,int $id,bool $lock=false): ?array
{
    $args=[$id];
    $scope=supplier_payable_scope_sql($args);
    $query=$pdo->prepare('SELECT p.*,v.invoice_total,v.invoice_date,v.invoice_number,i.vendor_id,i.office_id,s.name vendor_name,o.name office_name
        FROM supplier_payables p JOIN supplier_invoices i ON i.id=p.supplier_invoice_id
        JOIN supplier_invoice_versions v ON v.id=p.invoice_version_id JOIN vendors s ON s.id=i.vendor_id
        JOIN offices o ON o.id=i.office_id WHERE p.id=?'.$scope.($lock ? ' FOR UPDATE' : ''));
    $query->execute($args);
    return $query->fetch() ?: null;
}

function supplier_payment_totals(PDO $pdo,int $payable): array
{
    $query=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN status='posted' THEN amount ELSE 0 END),0) paid,
        COALESCE(SUM(CASE WHEN status='submitted' THEN amount ELSE 0 END),0) reserved
        FROM supplier_payments WHERE payable_id=?");
    $query->execute([$payable]);
    return $query->fetch();
}

function request_supplier_payment(PDO $pdo,int $payable,array $input): int
{
    $row=supplier_payable_row($pdo,$payable,true);
    if (!$row) { throw new DomainException('Select a payable in your office scope.'); }
    $amount=is_string($input['amount'] ?? null) ? supplier_invoice_minor($input['amount'],2,'payment amount') : 0;
    $date=$input['payment_date'] ?? null;
    $method=$input['method'] ?? null;
    $reference=is_string($input['reference'] ?? null) ? trim($input['reference']) : '';
    $key=$input['request_key'] ?? null;
    if ($amount<=0 || !is_string($date) || str_contains($date,"\0") || !valid_iso_date($date)
        || $date<$row['invoice_date'] || $date>date('Y-m-d') || !is_string($method) || !isset(receivable_methods()[$method])
        || $reference==='' || mb_strlen($reference)>120 || preg_match('/[\x00-\x1f\x7f]/',$reference)
        || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter a positive payment amount, a date from the invoice date through today, a payment method, and the actual payment reference.');
    }
    $actor=(int)user()['id'];
    $decimal=supplier_invoice_decimal($amount,2);
    $query=$pdo->prepare('SELECT * FROM supplier_payments WHERE request_key=?');
    $query->execute([$key]);
    if ($existing=$query->fetch()) {
        if ((int)$existing['payable_id']!==$payable || (int)$existing['submitted_by']!==$actor || $existing['amount']!==$decimal
            || $existing['payment_date']!==$date || $existing['method']!==$method || $existing['external_reference']!==$reference) {
            throw new DomainException('This payment form has already been submitted.');
        }
        return (int)$existing['id'];
    }
    $query=$pdo->prepare("SELECT id FROM supplier_payments WHERE payable_id=? AND method=? AND active_reference=?");
    $query->execute([$payable,$method,$reference]);
    if ($query->fetchColumn()) { throw new DomainException('This payment reference is already recorded against the invoice.'); }
    $totals=supplier_payment_totals($pdo,$payable);
    $available=supplier_invoice_minor($row['invoice_total'],2,'invoice total')
        -supplier_invoice_minor($totals['paid'],2,'posted payments')-supplier_invoice_minor($totals['reserved'],2,'pending payments');
    if ($amount>$available) { throw new DomainException('This payment exceeds the balance available after posted and pending payments.'); }

    $pdo->prepare('INSERT INTO supplier_payments(payable_id,amount,payment_date,method,external_reference,submitted_by,request_key)
        VALUES(?,?,?,?,?,?,?)')->execute([$payable,$decimal,$date,$method,$reference,$actor,$key]);
    $id=(int)$pdo->lastInsertId();
    audit($pdo,'submit_supplier_payment','supplier_payment',$id,['payable_id'=>$payable,'amount'=>$decimal,'reference'=>$reference]);
    return $id;
}

function review_supplier_payment(PDO $pdo,int $payable,int $id,string $action,string $comment): void
{
    $row=supplier_payable_row($pdo,$payable,true);
    if (!$row) { throw new DomainException('Select a payable in your office scope.'); }
    $query=$pdo->prepare('SELECT * FROM supplier_payments WHERE id=? AND payable_id=? FOR UPDATE');
    $query->execute([$id,$payable]);
    $payment=$query->fetch();
    $actor=(int)user()['id'];
    if (!$payment || (int)$payment['submitted_by']===$actor) {
        throw new DomainException('A different Finance reviewer must review or reverse this payment.');
    }
    if (mb_strlen($comment)>500 || ($action!=='post' && $comment==='')) {
        throw new DomainException('Enter a reason of up to 500 characters when returning or reversing a payment.');
    }
    $amount=supplier_invoice_minor($payment['amount'],2,'payment amount');
    if ($action==='reverse') {
        if ($payment['status']!=='posted') { throw new DomainException('Only posted payments can be reversed.'); }
        write_supplier_journal($pdo,$payable,$id,'payment_reversal',[
            ['PAYMENT_CLEARING',$amount,0],['SUPPLIER_PAYABLE',0,$amount],
        ]);
        $pdo->prepare("UPDATE supplier_payments SET status='reversed',reversed_by=?,reversed_at=NOW(6),reversal_reason=? WHERE id=?")
            ->execute([$actor,$comment,$id]);
    } elseif (in_array($action,['post','return'],true)) {
        if ($payment['status']!=='submitted') { throw new DomainException('Only submitted payments can be reviewed.'); }
        $status='returned';
        if ($action==='post') {
            $totals=supplier_payment_totals($pdo,$payable);
            $open=supplier_invoice_minor($row['invoice_total'],2,'invoice total')-supplier_invoice_minor($totals['paid'],2,'posted payments');
            if ($amount>$open) { throw new DomainException('The payment exceeds the current outstanding invoice balance.'); }
            write_supplier_journal($pdo,$payable,$id,'payment',[
                ['SUPPLIER_PAYABLE',$amount,0],['PAYMENT_CLEARING',0,$amount],
            ]);
            $status='posted';
        }
        $pdo->prepare('UPDATE supplier_payments SET status=?,reviewed_by=?,reviewed_at=NOW(6),review_comment=? WHERE id=?')
            ->execute([$status,$actor,$comment!=='' ? $comment : null,$id]);
    } else {
        throw new DomainException('Choose a valid supplier payment action.');
    }
    audit($pdo,$action,'supplier_payment',$id,['payable_id'=>$payable,'amount'=>$payment['amount'],'comment'=>$comment]);
}

function supplier_payables_page(PDO $pdo,string $method): never
{
    require_access('finance','view');
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        $payment=filter_var($_POST['payment_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        $invoice=filter_var($_POST['invoice_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        if (!in_array($action,['open','request','post','return','reverse'],true)) { http_response_code(405); exit; }
        require_access('finance',$action==='request' ? 'create' : 'approve');
        try {
            if (!in_array($action,['open','request'],true)) { workflow_check_approval_role($pdo,'supplier_payment_review'); }
            if ($action==='open') { workflow_check_approval_role($pdo,'supplier_invoice_review'); }
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            if ($action==='open') {
                $versions=supplier_invoice_versions($pdo,$invoice);
                $latest=reset($versions);
                $dueOn=is_string($_POST['due_on'] ?? null) ? $_POST['due_on'] : null;
                $id=supplier_payable_invoice($pdo,$invoice,(int)($latest['id'] ?? 0),$dueOn);
            } elseif ($action==='request') {
                request_supplier_payment($pdo,$id,$_POST);
            } else {
                $comment=is_string($_POST['comment'] ?? null) ? trim($_POST['comment']) : '';
                review_supplier_payment($pdo,$id,$payment,$action,$comment);
            }
            $pdo->commit();
            flash(match($action) {
                'open'=>'Approved invoice posted to supplier payables.',
                'request'=>'Recorded payment submitted for independent review.',
                'post'=>'Payment posted and supplier balance updated.',
                'return'=>'Payment returned for correction.',
                'reverse'=>'Payment posting reversed and payable balance restored.',
            });
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The payable action could not be saved. No journal changes were posted.','error');
            }
        }
        go($id ? 'supplier-payables?id='.$id : ($invoice ? 'supplier-invoice-matching?id='.$invoice : 'supplier-payables'));
    }

    $paymentLink=filter_var($_GET['payment_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id && $paymentLink) {
        $query=$pdo->prepare('SELECT payable_id FROM supplier_payments WHERE id=?');
        $query->execute([$paymentLink]);
        $id=(int)$query->fetchColumn();
        if (!$id) { http_response_code(404); exit('Supplier payment not found.'); }
    }

    if ($id) {
        $row=supplier_payable_row($pdo,$id);
        if (!$row) { http_response_code(404); exit('Payable not found in your office scope.'); }
        $totals=supplier_payment_totals($pdo,$id);
        $query=$pdo->prepare('SELECT p.*,u.name submitter,r.name reviewer,o.name reverser FROM supplier_payments p
            JOIN users u ON u.id=p.submitted_by LEFT JOIN users r ON r.id=p.reviewed_by LEFT JOIN users o ON o.id=p.reversed_by
            WHERE p.payable_id=? ORDER BY p.id DESC');
        $query->execute([$id]);
        $payments=$query->fetchAll();
        $query=$pdo->prepare('SELECT j.id journal_id,j.entry_type,j.posted_at,j.payment_id,l.account_code,l.debit,l.credit
            FROM supplier_journals j JOIN supplier_journal_lines l ON l.journal_id=j.id
            WHERE j.payable_id=? ORDER BY j.id,l.id');
        $query->execute([$id]);
        $journal=$query->fetchAll();
        if (($_GET['download'] ?? '')==='journal') { download_supplier_journal($id,$journal); }
        show_supplier_payable($row,$totals,$payments,$journal);
        exit;
    }

    $args=[];
    $scope=supplier_payable_scope_sql($args);
    $search=is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,100) : '';
    if ($search!=='') {
        $scope.=' AND (v.invoice_number LIKE ? OR s.name LIKE ?)';
        $args[]='%'.$search.'%';
        $args[]='%'.$search.'%';
    }
    $query=$pdo->prepare("SELECT p.id,p.due_on,v.invoice_number,v.invoice_total,v.invoice_date,s.name vendor_name,o.name office_name,
            v.invoice_total-COALESCE((SELECT SUM(m.amount) FROM supplier_payments m WHERE m.payable_id=p.id AND m.status='posted'),0) outstanding
        FROM supplier_payables p JOIN supplier_invoices i ON i.id=p.supplier_invoice_id JOIN supplier_invoice_versions v ON v.id=p.invoice_version_id
        JOIN vendors s ON s.id=i.vendor_id JOIN offices o ON o.id=i.office_id
        WHERE 1=1".$scope." ORDER BY p.id DESC LIMIT 200");
    $query->execute($args);
    $rows=$query->fetchAll();
    $args=[];
    $scope=supplier_payable_scope_sql($args);
    $query=$pdo->prepare("SELECT i.id,i.invoice_number,s.name vendor_name,o.name office_name FROM supplier_invoices i
        JOIN vendors s ON s.id=i.vendor_id JOIN offices o ON o.id=i.office_id LEFT JOIN supplier_payables p ON p.supplier_invoice_id=i.id
        WHERE i.status='approved' AND p.id IS NULL".$scope.' ORDER BY i.id DESC LIMIT 50');
    $query->execute($args);
    $unposted=$query->fetchAll();

    layout('Supplier payables',function () use ($rows,$search,$unposted) { ?>
        <div class="procurement-shortcuts"><a href="<?=e(url('supplier-invoice-matching'))?>">Supplier invoice matching</a>
            <a href="<?=e(url('supplier-gl-export'))?>">GL mapping and export</a></div>
        <div class="card"><div class="section"><div><h3>Supplier balances</h3><p>Approved invoices and posted payments by office.</p></div></div>
            <form method="get" class="compact-form">
                <label>Find payable<input type="search" name="q" maxlength="100" value="<?=e($search)?>" placeholder="Invoice or supplier"></label>
                <button class="btn">Search</button>
            </form>
            <div class="scroll"><table>
                <thead><tr><th>Supplier invoice</th><th>Supplier</th><th>Office</th><th>Invoice date</th><th>Due</th><th>Total (INR)</th><th>Outstanding (INR)</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr><td><a href="<?=e(url('supplier-payables?id='.$row['id']))?>"><?=e($row['invoice_number'])?></a></td>
                        <td><?=e($row['vendor_name'])?></td><td><?=e($row['office_name'])?></td><td><?=e($row['invoice_date'])?></td>
                        <td><?=e($row['due_on'] ?? '—')?></td><td><?=e($row['invoice_total'])?></td><td><?=e($row['outstanding'])?></td></tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="7">No posted supplier payables in your scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <?php if ($unposted): ?>
            <div class="card"><div class="section"><h3>Previously approved invoices awaiting posting</h3></div>
                <ul><?php foreach ($unposted as $old): ?>
                    <li><a href="<?=e(url('supplier-invoice-matching?id='.$old['id']))?>"><?=e($old['invoice_number'].' / '.$old['vendor_name'].' / '.$old['office_name'])?></a></li>
                <?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
    <?php });
    exit;
}

function download_supplier_journal(int $payable,array $rows): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="supplier-journal-'.$payable.'.csv"');
    header('Cache-Control: private, no-store');
    $output=fopen('php://output','wb');
    fputcsv($output,['journal_id','entry_type','posted_at','payment_id','account_code','debit_inr','credit_inr'],',','"','');
    foreach ($rows as $line) { fputcsv($output,array_values($line),',','"',''); }
    fclose($output);
    exit;
}

function show_supplier_payable(array $row,array $totals,array $payments,array $journal): void
{
    $id=(int)$row['id'];
    $open=supplier_invoice_minor($row['invoice_total'],2,'invoice total')-supplier_invoice_minor($totals['paid'],2,'payments');
    $available=$open-supplier_invoice_minor($totals['reserved'],2,'pending payments');
    $isDue=$row['due_on']!==null && $row['due_on']<date('Y-m-d') && $open>0;
    layout('Supplier payable',function () use ($row,$totals,$payments,$journal,$id,$open,$available,$isDue) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('supplier-invoice-matching?id='.$row['supplier_invoice_id']))?>">View matched invoice</a>
            <a href="<?=e(url('supplier-payables?id='.$id.'&download=journal'))?>">Download journal CSV</a>
        </div>
        <div class="card"><div class="section"><div>
            <h3><?=e($row['invoice_number'].' / '.$row['vendor_name'])?></h3>
            <p><?=e($row['office_name'].' · Invoice date '.$row['invoice_date'])?></p>
            <p>Due <?=e($row['due_on'] ?? '—')?><?php if ($isDue): ?> · Overdue<?php endif; ?></p>
            <p>Invoiced INR <?=e($row['invoice_total'])?> · Posted payments INR <?=e($totals['paid'])?> · Outstanding INR <?=e(supplier_invoice_decimal($open,2))?></p>
            <p>Reserved for review INR <?=e($totals['reserved'])?> · Available to record INR <?=e(supplier_invoice_decimal($available,2))?></p>
        </div></div></div>
        <?php if (can_access('finance','create') && $available>0): ?>
            <div class="card formcard"><div class="section"><div><h3>Record a supplier payment</h3>
                <p>Enter the reference and date from the payment confirmation.</p></div></div>
                <form method="post" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=$id?>">
                    <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                    <label>Payment amount (INR)<input name="amount" type="number" min="0.01" max="<?=e(supplier_invoice_decimal($available,2))?>" step="0.01" required></label>
                    <label>Payment date<input name="payment_date" type="date" min="<?=e($row['invoice_date'])?>" max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
                    <label>Method<select name="method" required><option value="">Select payment method</option>
                        <?php foreach (receivable_methods() as $method=>$label): ?><option value="<?=e($method)?>"><?=e($label)?></option><?php endforeach; ?>
                    </select></label>
                    <label>Payment reference<input name="reference" maxlength="120" required></label>
                    <button class="btn" name="action" value="request">Submit payment for review</button>
                </form>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Payment history</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>Payment</th><th>Reference</th><th>Date</th><th>Amount (INR)</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <tr><td>#<?=(int)$payment['id']?><small>By <?=e($payment['submitter'])?></small></td>
                        <td><?=e($payment['external_reference'])?><small><?=e(ucfirst($payment['method']))?></small></td>
                        <td><?=e($payment['payment_date'])?></td><td><?=e($payment['amount'])?></td>
                        <td><?=e(ucfirst($payment['status']))?>
                            <?php if ($payment['reviewer']): ?><small>Reviewed by <?=e($payment['reviewer'])?></small><?php endif; ?>
                            <?php if ($payment['review_comment']): ?><small><?=e($payment['review_comment'])?></small><?php endif; ?>
                            <?php if ($payment['reverser']): ?><small>Reversed by <?=e($payment['reverser'])?> · <?=e($payment['reversal_reason'])?></small><?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int)user()['id']!==(int)$payment['submitted_by'] && can_access('finance','approve')
                                && in_array($payment['status'],['submitted','posted'],true)): ?>
                                <form method="post">
                                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                                    <input type="hidden" name="id" value="<?=$id?>">
                                    <input type="hidden" name="payment_id" value="<?=(int)$payment['id']?>">
                                    <input name="comment" maxlength="500" aria-label="Review or reversal comment" placeholder="Reason for return or reversal">
                                    <?php if ($payment['status']==='submitted'): ?>
                                        <button class="btn" name="action" value="post">Post payment</button>
                                        <button class="btn btn-light" name="action" value="return">Return</button>
                                    <?php else: ?>
                                        <button class="btn btn-light" name="action" value="reverse">Reverse posting</button>
                                    <?php endif; ?>
                                </form>
                            <?php else: ?>—<?php endif; ?>
                        </td></tr>
                <?php endforeach; ?>
                <?php if (!$payments): ?><tr><td colspan="6">No payments recorded.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <div class="card"><div class="section"><div><h3>Supplier journal</h3><p>Local postings use internal clearing account codes.</p></div></div>
            <div class="scroll"><table>
                <thead><tr><th>Journal</th><th>Posting type</th><th>Posted at</th><th>Account</th><th>Debit (INR)</th><th>Credit (INR)</th></tr></thead>
                <tbody>
                <?php foreach ($journal as $line): ?>
                    <tr><td>#<?=(int)$line['journal_id']?></td><td><?=e(ucfirst(str_replace('_',' ',$line['entry_type'])))?></td><td><?=e($line['posted_at'])?></td>
                        <td><?=e($line['account_code'])?></td><td><?=e($line['debit'])?></td><td><?=e($line['credit'])?></td></tr>
                <?php endforeach; ?>
                <?php if (!$journal): ?><tr><td colspan="6">No monetary postings for this invoice.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php }, ['supplier-payables', 'Supplier payables']);
}
