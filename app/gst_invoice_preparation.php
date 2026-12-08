<?php
declare(strict_types=1);

function gst_invoice_units(): array
{
    return explode(' ','BAG BAL BDL BKL BOU BOX BTL BUN CAN CBM CCM CMS CTN DOZ DRM GGK GMS GRS GYD KGS KLR KME LTR MTR MLT MTS NOS OTH PAC PCS PRS QTL ROL SET SQF SQM SQY TBS TGM THD TON TUB UGS UNT YDS');
}

function gst_invoice_gstin($value,string $party): string
{
    $gstin=is_string($value) ? strtoupper(trim($value)) : '';
    if (!preg_match('/\A(?:0[1-9]|[12][0-9]|3[0-8]|97)[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/',$gstin)) {
        throw new DomainException('Enter the '.$party.' GSTIN for a registered domestic business.');
    }
    return $gstin;
}

function gst_invoice_text($value,int $min,int $max,string $label): string
{
    $value=is_string($value) ? trim($value) : '';
    $len=mb_strlen($value);
    if ($len<$min || $len>$max || preg_match('/[\x00-\x1f\x7f"\\\\]/',$value)) {
        throw new DomainException($label.' must have '.$min.'–'.$max.' characters without double quotes, backslashes, or line breaks.');
    }
    return $value;
}

function gst_invoice_party(array $input,string $gstin,string $label): array
{
    $pin=$input['pin'] ?? null;
    if (!is_string($pin) || !preg_match('/\A[1-9][0-9]{5}\z/',trim($pin))) {
        throw new DomainException('Enter a six-digit '.$label.' PIN.');
    }
    $party=[
        'Gstin'=>$gstin,
        'LglNm'=>gst_invoice_text($input['legal_name'] ?? '',3,100,ucfirst($label).' legal name'),
        'Addr1'=>gst_invoice_text($input['address1'] ?? '',1,100,ucfirst($label).' address line 1'),
        'Loc'=>gst_invoice_text($input['locality'] ?? '',3,$label==='seller' ? 50 : 100,ucfirst($label).' locality'),
        'Pin'=>(int)$pin,'Stcd'=>substr($gstin,0,2),
    ];
    $second=$input['address2'] ?? '';
    if (!is_string($second) || trim($second)!=='') {
        $party['Addr2']=gst_invoice_text($second,3,100,ucfirst($label).' address line 2');
    }
    return $party;
}

function gst_invoice_office(PDO $pdo,int $office,bool $lock=false): ?array
{
    $args=[$office];
    $scope=workflow_scope_filter('o.id','o.region_id',$args);
    $query=$pdo->prepare('SELECT o.id,o.code,o.name FROM offices o WHERE o.id=? AND o.is_active=1'.$scope.($lock ? ' FOR UPDATE' : ''));
    $query->execute($args);
    return $query->fetch() ?: null;
}

function gst_seller_profile(PDO $pdo,int $office,bool $lock=false): ?array
{
    $query=$pdo->prepare('SELECT gstin,legal_name,address1,address2,locality,pin FROM gst_seller_profiles WHERE office_id=?'.($lock ? ' FOR UPDATE' : ''));
    $query->execute([$office]);
    return $query->fetch() ?: null;
}

function save_gst_seller_profile(PDO $pdo,int $office,array $input): void
{
    if (!gst_invoice_office($pdo,$office,true)) { throw new DomainException('Choose an active sales office in your scope.'); }
    $party=gst_invoice_party($input,gst_invoice_gstin($input['gstin'] ?? null,'seller'),'seller');
    $pdo->prepare('INSERT INTO gst_seller_profiles(office_id,gstin,legal_name,address1,address2,locality,pin,updated_by)
        VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE gstin=VALUES(gstin),legal_name=VALUES(legal_name),address1=VALUES(address1),
          address2=VALUES(address2),locality=VALUES(locality),pin=VALUES(pin),updated_by=VALUES(updated_by),updated_at=NOW(6)')
        ->execute([$office,$party['Gstin'],$party['LglNm'],$party['Addr1'],$party['Addr2'] ?? null,$party['Loc'],(string)$party['Pin'],(int)user()['id']]);
    audit($pdo,'update','gst_seller_profile',$office,['gstin'=>$party['Gstin']]);
}

function find_gst_sales_invoice(PDO $pdo,int $id,bool $lock=false): ?array
{
    $args=[$id];
    $scope=workflow_scope_filter('i.office_id','o.region_id',$args);
    $query=$pdo->prepare('SELECT i.*,o.name office_name,c.name customer_name,c.gstin customer_gstin,c.address customer_address,
        c.district_name customer_locality,c.pincode customer_pin
        FROM sales_invoices i JOIN offices o ON o.id=i.office_id JOIN customers c ON c.id=i.customer_id
        WHERE i.id=? AND o.is_active=1'.$scope.($lock ? ' FOR UPDATE' : ''));
    $query->execute($args);
    return $query->fetch() ?: null;
}

function gst_sales_invoice_items(PDO $pdo,int $id): array
{
    $query=$pdo->prepare('SELECT i.*,p.sku,p.name product_name,p.hsn_code,p.unit,
            ROUND(i.quantity*i.unit_price,2) expected_taxable,ROUND(i.taxable_amount*i.gst_rate/100,2) expected_gst
        FROM sales_invoice_items i JOIN products p ON p.id=i.product_id WHERE i.invoice_id=? ORDER BY i.id');
    $query->execute([$id]);
    return $query->fetchAll();
}

function gst_invoice_cents(string $value): int
{
    if (!preg_match('/\A-?[0-9]{1,12}(?:\.[0-9]{1,2})?\z/',$value)) {
        throw new DomainException('A stored invoice amount is invalid for GST preparation.');
    }
    return (int)round((float)$value*100);
}

function gst_invoice_payload(array $invoice,array $items,array $seller,array $input): array
{
    $number=is_string($input['document_number'] ?? null) ? strtoupper(trim($input['document_number'])) : '';
    if (!preg_match('~\A[A-Z1-9][A-Z0-9/-]{0,15}\z~',$number)) {
        throw new DomainException('Enter the statutory invoice number, up to 16 characters, starting with a letter or non-zero digit.');
    }
    if (!valid_iso_date($invoice['invoice_date']) || $invoice['invoice_date']>date('Y-m-d') || !$items) {
        throw new DomainException('The sales invoice needs a valid date and at least one goods line.');
    }

    $sellerParty=gst_invoice_party($seller,gst_invoice_gstin($seller['gstin'] ?? null,'seller'),'seller');
    $buyerParty=gst_invoice_party(is_array($input['buyer'] ?? null) ? $input['buyer'] : [],
        gst_invoice_gstin($invoice['customer_gstin'] ?? null,'buyer'),'buyer');
    if ($buyerParty['Gstin']===$sellerParty['Gstin']) { throw new DomainException('The seller and buyer GSTIN must be different.'); }
    if (($input['supply_confirmed'] ?? null)!=='1') {
        throw new DomainException('Confirm the ordinary domestic B2B supply details before preparing the payload.');
    }
    $buyerParty['Pos']=$buyerParty['Stcd'];
    $intra=$sellerParty['Stcd']===$buyerParty['Pos'];
    $classifications=$input['items'] ?? null;
    if (!is_array($classifications) || count($classifications)!==count($items)) {
        throw new DomainException('Confirm the HSN and quantity unit code for every invoice item.');
    }

    $totals=['taxable_amount'=>0,'cgst_amount'=>0,'sgst_amount'=>0,'igst_amount'=>0,'total_amount'=>0];
    $itemList=[];
    foreach ($items as $index=>$item) {
        $classification=$classifications[$item['id']] ?? null;
        $hsn=is_array($classification) && is_string($classification['hsn'] ?? null) ? trim($classification['hsn']) : '';
        $unit=is_array($classification) && is_string($classification['unit'] ?? null) ? strtoupper(trim($classification['unit'])) : '';
        $label='Line '.($index+1).' ('.$item['sku'].')';
        if (!preg_match('/\A(?:[0-9]{4}|[0-9]{6}|[0-9]{8})\z/',$hsn) || str_starts_with($hsn,'99')) {
            throw new DomainException($label.': enter a goods HSN code with 4, 6 or 8 digits.');
        }
        if (!in_array($unit,gst_invoice_units(),true)) {
            throw new DomainException($label.': select the GST unit quantity code that matches the invoiced quantity.');
        }
        $amounts=[];
        foreach ($totals as $field=>$ignored) {
            $amounts[$field]=gst_invoice_cents($item[$field]);
            $totals[$field]+=$amounts[$field];
        }
        $gst=gst_invoice_cents($item['gst_amount']);
        $taxable=$amounts['taxable_amount'];
        $cgst=$amounts['cgst_amount'];
        $sgst=$amounts['sgst_amount'];
        $igst=$amounts['igst_amount'];

        if (!gst_rate_within_limit($item['gst_rate'])) {
            throw new DomainException($label.': the GST rate must be between 0% and '.GST_RATE_MAX.'%.');
        }
        if ((float)$item['quantity']<=0 || (float)$item['unit_price']<0
            || min($taxable,$cgst,$sgst,$igst)<0 || $taxable!==gst_invoice_cents($item['expected_taxable'])
            || $gst!==gst_invoice_cents($item['expected_gst']) || $gst!==$cgst+$sgst+$igst
            || $amounts['total_amount']!==$taxable+$gst) {
            throw new DomainException($label.': the stored quantity, price, tax and item total do not reconcile.');
        }
        if (($intra && ($igst!==0 || abs($cgst-$sgst)>1)) || (!$intra && ($cgst!==0 || $sgst!==0))) {
            throw new DomainException($label.': the GST split does not match the seller state and place of supply.');
        }

        $itemList[]=[
            'SlNo'=>(string)($index+1),'PrdDesc'=>gst_invoice_text($item['product_name'],1,300,$label.' product description'),
            'IsServc'=>'N','HsnCd'=>$hsn,'Qty'=>(float)$item['quantity'],'Unit'=>$unit,'UnitPrice'=>(float)$item['unit_price'],
            'TotAmt'=>$taxable/100,'AssAmt'=>$taxable/100,'GstRt'=>(float)$item['gst_rate'],
            'CgstAmt'=>$cgst/100,'SgstAmt'=>$sgst/100,'IgstAmt'=>$igst/100,'TotItemVal'=>$amounts['total_amount']/100,
        ];
    }

    $round=gst_invoice_cents($invoice['round_off']);
    $net=gst_invoice_cents($invoice['net_payable']);
    if ($totals['taxable_amount']!==gst_invoice_cents($invoice['subtotal'])
        || $totals['cgst_amount']!==gst_invoice_cents($invoice['total_cgst'])
        || $totals['sgst_amount']!==gst_invoice_cents($invoice['total_sgst'])
        || $totals['igst_amount']!==gst_invoice_cents($invoice['total_igst'])
        || $totals['total_amount']!==gst_invoice_cents($invoice['grand_total'])
        || abs($round)>9999 || $net<0 || $totals['total_amount']+$round!==$net) {
        throw new DomainException('The posted invoice subtotal, taxes, round-off and payable amount do not reconcile.');
    }

    $date=new DateTimeImmutable($invoice['invoice_date']);
    return [
        'Version'=>'1.1','TranDtls'=>['TaxSch'=>'GST','SupTyp'=>'B2B','RegRev'=>'N'],
        'DocDtls'=>['Typ'=>'INV','No'=>$number,'Dt'=>$date->format('d/m/Y')],
        'SellerDtls'=>$sellerParty,'BuyerDtls'=>$buyerParty,'ItemList'=>$itemList,
        'ValDtls'=>['AssVal'=>$totals['taxable_amount']/100,'CgstVal'=>$totals['cgst_amount']/100,'SgstVal'=>$totals['sgst_amount']/100,
            'IgstVal'=>$totals['igst_amount']/100,'RndOffAmt'=>$round/100,'TotInvVal'=>$net/100],
    ];
}

function save_gst_invoice_preparation(PDO $pdo,int $invoiceId,array $input): void
{
    $invoice=find_gst_sales_invoice($pdo,$invoiceId,true);
    if (!$invoice) { throw new DomainException('This sales invoice is unavailable in your office scope.'); }
    $seller=gst_seller_profile($pdo,(int)$invoice['office_id'],true);
    if (!$seller) { throw new DomainException('Configure the selling office GST registration before preparing this invoice.'); }
    $payload=gst_invoice_payload($invoice,gst_sales_invoice_items($pdo,$invoiceId),$seller,$input);
    $date=new DateTimeImmutable($invoice['invoice_date']);
    $year=(int)$date->format('Y')-((int)$date->format('n')<4 ? 1 : 0);
    $sellerId=$payload['SellerDtls']['Gstin'];
    $number=$payload['DocDtls']['No'];
    $query=$pdo->prepare('SELECT invoice_id FROM gst_invoice_preparations WHERE seller_gstin=? AND fiscal_year_start=? AND document_number=? AND invoice_id<>?');
    $query->execute([$sellerId,$year,$number,$invoiceId]);
    if ($query->fetchColumn()) { throw new DomainException('This statutory number is already used for this seller GSTIN and financial year.'); }

    $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT invoice_id FROM gst_invoice_preparations WHERE invoice_id=?');
    $query->execute([$invoiceId]);
    if ($query->fetchColumn()) {
        $pdo->prepare('UPDATE gst_invoice_preparations SET seller_gstin=?,fiscal_year_start=?,document_number=?,
            payload_json=?,prepared_by=?,prepared_at=NOW(6) WHERE invoice_id=?')
            ->execute([$sellerId,$year,$number,$json,$actor,$invoiceId]);
    } else {
        $pdo->prepare('INSERT INTO gst_invoice_preparations(invoice_id,seller_gstin,fiscal_year_start,document_number,payload_json,prepared_by)
            VALUES(?,?,?,?,?,?)')->execute([$invoiceId,$sellerId,$year,$number,$json,$actor]);
    }
    audit($pdo,'prepare','gst_invoice',$invoiceId,['document_number'=>$number,'seller_gstin'=>$sellerId,'payload_hash'=>hash('sha256',$json)]);
}

function gst_invoice_can_prepare(): bool
{
    return (can_access('sales') && can_access('sales','create'))
        || (can_access('finance') && can_access('finance','edit'));
}

function gst_invoice_party_fields(string $prefix,array $values): void
{
    $fields=['legal_name'=>['Registered legal name',100,true],'address1'=>['Address line 1',100,true],
        'address2'=>['Address line 2',100,false],'locality'=>['City or locality',$prefix==='seller' ? 50 : 100,true],'pin'=>['PIN',6,true]];
    foreach ($fields as $field=>[$label,$maxlength,$required]) {
        $value=is_string($values[$field] ?? null) ? $values[$field] : '';
        ?>
        <label><?=e($label)?><input name="<?=e($prefix.'['.$field.']')?>" value="<?=e($value)?>" maxlength="<?=$maxlength?>"
            <?=$required?'required':''?> <?=$field==='pin'?'inputmode="numeric" pattern="[1-9][0-9]{5}"':''?>></label>
        <?php
    }
}

function gst_invoice_page(PDO $pdo,string $method): never
{
    auth();
    if (!can_access('sales') && !can_access('finance')) { http_response_code(403); exit('Sales or Finance access is required.'); }
    header('Cache-Control: private, no-store');
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $officeId=filter_var($_GET['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $input=[];
    $error='';
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        if ($action==='seller') { require_access('finance','view'); require_access('finance','approve'); }
        elseif ($action!=='prepare' || !gst_invoice_can_prepare()) { http_response_code(403); exit('GST preparation permission is required.'); }
        $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        $officeId=filter_var($_POST['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        $input=$_POST;
        try {
            $pdo->beginTransaction();
            if ($action==='seller') {
                save_gst_seller_profile($pdo,$officeId,is_array($input['seller'] ?? null) ? $input['seller'] : []);
            } else {
                save_gst_invoice_preparation($pdo,$id,$input);
            }
            $pdo->commit();
            flash($action==='seller' ? 'Selling office GST profile saved.' : 'GST payload prepared and saved.');
            go('gst-invoices?'.($action==='seller' ? 'office_id='.$officeId : 'id='.$id));
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($failure instanceof DomainException) {
                $error=$failure->getMessage();
            } elseif ($failure instanceof PDOException && (int)($failure->errorInfo[1] ?? 0)===1062) {
                $error='The statutory document number is already used for this seller GSTIN and financial year.';
            } else {
                error_log($failure->getMessage());
                $error='The GST preparation could not be saved.';
            }
            http_response_code(422);
        }
    }

    if ($id) {
        $invoice=find_gst_sales_invoice($pdo,$id);
        if (!$invoice) { http_response_code(404); exit('Invoice not found in your office scope.'); }
        $items=gst_sales_invoice_items($pdo,$id);
        $seller=gst_seller_profile($pdo,(int)$invoice['office_id']);
        $query=$pdo->prepare('SELECT p.*,u.name preparer FROM gst_invoice_preparations p JOIN users u ON u.id=p.prepared_by WHERE p.invoice_id=?');
        $query->execute([$id]);
        $prepared=$query->fetch() ?: null;
        if (($_GET['download'] ?? null)==='json') {
            if (!$prepared) { http_response_code(404); exit('Prepare the GST payload first.'); }
            header('Content-Type: application/json; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: attachment; filename="gst-invoice-'.$id.'.json"');
            echo $prepared['payload_json'];
            exit;
        }
        show_gst_invoice_preparation($invoice,$items,$seller,$prepared,$input,$error);
        exit;
    }

    $args=[];
    $scope=workflow_scope_filter('o.id','o.region_id',$args);
    $query=$pdo->prepare('SELECT o.id,o.name,o.code FROM offices o WHERE o.is_active=1'.$scope.' ORDER BY o.name');
    $query->execute($args);
    $offices=array_column($query->fetchAll(),null,'id');
    $office=$offices[$officeId] ?? null;
    $profile=$office ? (gst_seller_profile($pdo,$officeId) ?? []) : [];
    if (is_array($input['seller'] ?? null)) { $profile=$input['seller']; }
    $search=is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,120) : '';
    $args=[];
    $scope=workflow_scope_filter('i.office_id','o.region_id',$args);
    if ($office) { $scope.=' AND i.office_id=?'; $args[]=$officeId; }
    if ($search!=='') {
        $scope.=' AND (i.invoice_number LIKE ? OR c.name LIKE ? OR g.document_number LIKE ?)';
        array_push($args,...array_fill(0,3,'%'.$search.'%'));
    }
    $query=$pdo->prepare('SELECT i.id,i.invoice_number,i.invoice_date,o.name office_name,c.name buyer,c.gstin,g.document_number
        FROM sales_invoices i JOIN offices o ON o.id=i.office_id JOIN customers c ON c.id=i.customer_id
        LEFT JOIN gst_invoice_preparations g ON g.invoice_id=i.id WHERE o.is_active=1'.$scope.' ORDER BY i.id DESC LIMIT 100');
    $query->execute($args);
    $invoices=$query->fetchAll();
    layout('GST invoice preparation',function () use ($office,$offices,$officeId,$profile,$search,$invoices,$error) { ?>
        <div class="card formcard">
            <div class="section"><div><h3>GST invoice preparation</h3>
                <p>Prepare a JSON payload for ordinary domestic B2B goods invoices issued by a registered seller to a registered buyer.</p></div></div>
            <?php if ($error!==''): ?><p role="alert" class="notice"><?=e($error)?></p><?php endif; ?>
            <form method="get" class="compact-form">
                <label>Sales office<select name="office_id">
                    <option value="">All offices in scope</option>
                    <?php foreach ($offices as $option): ?>
                        <option value="<?=(int)$option['id']?>" <?=$officeId===(int)$option['id']?'selected':''?>><?=e($option['code'].' '.$option['name'])?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>Find invoice<input name="q" type="search" value="<?=e($search)?>" maxlength="120" placeholder="Invoice number or buyer"></label>
                <button class="btn">Apply filters</button>
            </form>
        </div>
        <?php if ($office && can_access('finance') && can_access('finance','approve')): ?>
            <div class="card formcard"><div class="section"><div><h3>Selling office GST profile</h3><p><?=e($office['name'])?></p></div></div>
                <form method="post" action="<?=e(url('gst-invoices'))?>">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="office_id" value="<?=$officeId?>">
                    <label>Seller GSTIN<input name="seller[gstin]" value="<?=e(is_string($profile['gstin'] ?? null) ? $profile['gstin'] : '')?>" maxlength="15" required></label>
                    <?php gst_invoice_party_fields('seller',$profile); ?>
                    <div class="actions wide"><button class="btn" name="action" value="seller">Save GST profile</button></div>
                </form>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Sales invoice register</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>Internal invoice</th><th>Date</th><th>Office</th><th>Buyer</th><th>GSTIN</th><th>Statutory number</th></tr></thead>
                <tbody>
                <?php foreach ($invoices as $invoice): ?>
                    <tr><td><a href="<?=e(url('gst-invoices?id='.$invoice['id']))?>"><?=e($invoice['invoice_number'])?></a></td>
                        <td><?=e($invoice['invoice_date'])?></td><td><?=e($invoice['office_name'])?></td>
                        <td><?=e($invoice['buyer'])?></td><td><?=e($invoice['gstin'] ?: '—')?></td><td><?=e($invoice['document_number'] ?? 'Awaiting preparation')?></td></tr>
                <?php endforeach; ?>
                <?php if (!$invoices): ?><tr><td colspan="6">No sales invoices match these filters.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
    exit;
}

function show_gst_invoice_preparation(array $invoice,array $items,?array $seller,?array $prepared,array $input,string $error): void
{
    $id=(int)$invoice['id'];
    $snapshot=$prepared ? (json_decode($prepared['payload_json'],true) ?: []) : [];
    $party=$snapshot['BuyerDtls'] ?? [];
    $buyer=is_array($input['buyer'] ?? null) ? $input['buyer'] : [
        'legal_name'=>$party['LglNm'] ?? $invoice['customer_name'],'address1'=>$party['Addr1'] ?? $invoice['customer_address'],
        'address2'=>$party['Addr2'] ?? '', 'locality'=>$party['Loc'] ?? $invoice['customer_locality'],
        'pin'=>isset($party['Pin']) ? (string)$party['Pin'] : $invoice['customer_pin'],
    ];
    $number=is_string($input['document_number'] ?? null) ? $input['document_number'] : ($prepared['document_number'] ?? '');
    $classifications=is_array($input['items'] ?? null) ? $input['items'] : [];
    $canPrepare=gst_invoice_can_prepare();
    layout('Prepare GST invoice',function () use ($invoice,$items,$seller,$prepared,$snapshot,$buyer,$number,$classifications,$error,$id,$canPrepare) { ?>
        <div class="procurement-shortcuts">
            <?php if (can_access('sales')): ?><a href="<?=e(url('invoice?id='.$id))?>">Internal sales invoice</a><?php endif; ?>
            <?php if ($prepared): ?><a class="btn" href="<?=e(url('gst-invoices?id='.$id.'&download=json'))?>">Download prepared JSON</a><?php endif; ?>
        </div>
        <div class="card"><div class="section"><div><h3><?=e($invoice['invoice_number'])?></h3>
            <p><?=e($invoice['office_name'].' / '.$invoice['invoice_date'].' / '.$invoice['customer_name'])?></p>
            <?php if ($prepared): ?>
                <p>Prepared document <?=e($prepared['document_number'])?> · <?=e($prepared['prepared_at'])?> by <?=e($prepared['preparer'])?></p>
                <p>Ready for IRP validation. IRN and signed QR code are issued by the IRP after registration.</p>
            <?php endif; ?>
            <?php if ($error!==''): ?><p class="notice" role="alert"><?=e($error)?></p><?php endif; ?>
        </div></div></div>
        <?php if ($canPrepare): ?>
            <?php if (!$seller): ?>
                <p class="notice">Configure the selling office registration before preparing this invoice.
                    <a href="<?=e(url('gst-invoices?office_id='.$invoice['office_id']))?>">Selling office GST profile</a></p>
            <?php elseif (!$invoice['customer_gstin']): ?>
                <p class="notice">Enter the registered buyer GSTIN in Customer master before preparing this invoice.</p>
            <?php elseif ($items): ?>
                <div class="card formcard"><div class="section"><div><h3>Statutory invoice details</h3>
                    <p>Seller GSTIN <?=e($seller['gstin'])?> · Buyer GSTIN <?=e($invoice['customer_gstin'])?></p>
                </div></div>
                    <form method="post" action="<?=e(url('gst-invoices'))?>">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="id" value="<?=$id?>">
                        <label class="wide">Statutory invoice number<input name="document_number" maxlength="16"
                            value="<?=e($number)?>" required></label>
                        <?php gst_invoice_party_fields('buyer',$buyer); ?>
                        <div class="scroll wide"><table>
                            <thead><tr><th>Product</th><th>Invoiced quantity</th><th>GST rate</th><th>HSN</th><th>GST unit code</th></tr></thead>
                            <tbody>
                            <?php foreach ($items as $index=>$item):
                                $itemId=(int)$item['id'];
                                $saved=$snapshot['ItemList'][$index] ?? [];
                                $hsn=$classifications[$itemId]['hsn'] ?? $saved['HsnCd'] ?? $item['hsn_code'] ?? '';
                                $unit=$classifications[$itemId]['unit'] ?? $saved['Unit'] ?? strtoupper((string)$item['unit']);
                                ?>
                                <tr>
                                    <td><?=e($item['sku'].' '.$item['product_name'])?></td><td><?=e($item['quantity'].' '.$item['unit'])?></td>
                                    <td><?=e($item['gst_rate'])?>%</td>
                                    <td><input name="items[<?=$itemId?>][hsn]" value="<?=e(is_string($hsn)?$hsn:'')?>" maxlength="8" inputmode="numeric" aria-label="<?=e('HSN for '.$item['sku'])?>" required></td>
                                    <td><select name="items[<?=$itemId?>][unit]" aria-label="<?=e('GST unit code for '.$item['sku'])?>" required>
                                        <option value="">Select UQC</option>
                                        <?php foreach (gst_invoice_units() as $code): ?><option value="<?=e($code)?>" <?=$code===$unit?'selected':''?>><?=e($code)?></option><?php endforeach; ?>
                                    </select></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                        <label class="wide"><input type="checkbox" name="supply_confirmed" value="1" required>
                            Confirm ordinary domestic B2B goods, with the buyer GST registration state as the place of supply and no reverse charge.</label>
                        <div class="actions wide"><button class="btn" name="action" value="prepare">Validate and prepare JSON</button></div>
                    </form>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($prepared): ?>
            <div class="card"><div class="section"><h3>Saved INV-01 payload</h3></div>
                <div class="scroll"><pre><?=e($prepared['payload_json'])?></pre></div>
            </div>
        <?php endif; ?>
    <?php }, ['gst-invoices', 'GST invoice register']);
}
