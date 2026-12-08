<?php
declare(strict_types=1);

function sales_gl_accounts(): array
{
    return [
        'RECEIVABLE'=>'Customer receivables', 'REVENUE'=>'Sales revenue', 'RETURNS'=>'Sales returns',
        'CGST'=>'Output CGST', 'SGST'=>'Output SGST', 'IGST'=>'Output IGST',
        'ROUNDING'=>'Sales rounding', 'CLEARING'=>'Receipt and refund clearing',
        'WRITEOFF'=>'Receivable write-off',
    ];
}

function sales_gl_events(PDO $pdo,int $office,string $from,string $to): array
{
    // Reversals are separate dated events so a later reversal cannot hide an earlier posting.
    $sql="WITH events AS (
        SELECT 'invoice' kind,s.id source_id,s.office_id,s.customer_id,s.invoice_date posted_on,s.invoice_number COLLATE utf8mb4_unicode_ci AS reference,
            NULL payment_method,s.net_payable amount,s.subtotal taxable,s.total_cgst cgst,s.total_sgst sgst,s.total_igst igst,s.round_off expected_rounding
        FROM sales_invoices s
        UNION ALL
        SELECT 'return_credit',r.id,s.office_id,s.customer_id,r.posted_on,r.credit_note_number,NULL,r.net_credit,
            a.taxable,a.cgst,a.sgst,a.igst,NULL
        FROM sales_returns r JOIN sales_invoices s ON s.id=r.invoice_id
        LEFT JOIN (
            SELECT return_id,SUM(taxable_credit) taxable,SUM(cgst_credit) cgst,SUM(sgst_credit) sgst,SUM(igst_credit) igst
            FROM sales_return_items GROUP BY return_id
        ) a ON a.return_id=r.id WHERE r.status='posted'
        UNION ALL
        SELECT 'receipt',r.id,r.office_id,r.customer_id,r.received_on,r.receipt_number,r.payment_method COLLATE utf8mb4_unicode_ci,r.amount,0,0,0,0,NULL
        FROM finance_receipts r
        UNION ALL
        SELECT 'receipt_reversal',r.id,r.office_id,r.customer_id,x.reversed_on,r.receipt_number,r.payment_method COLLATE utf8mb4_unicode_ci,r.amount,0,0,0,0,NULL
        FROM finance_payment_reversals x JOIN finance_receipts r ON r.id=x.receipt_id
        UNION ALL
        SELECT 'refund',r.id,s.office_id,s.customer_id,r.paid_on,r.refund_number,r.payment_method,r.amount,0,0,0,0,NULL
        FROM finance_refunds r JOIN sales_invoices s ON s.id=r.invoice_id WHERE r.status='paid'
        UNION ALL
        SELECT 'refund_reversal',r.id,s.office_id,s.customer_id,r.reversed_on,r.refund_number,r.payment_method,r.amount,0,0,0,0,NULL
        FROM finance_refunds r JOIN sales_invoices s ON s.id=r.invoice_id WHERE r.status='paid' AND r.reversed_on IS NOT NULL
        UNION ALL
        SELECT 'writeoff',w.id,s.office_id,s.customer_id,w.posted_on,w.writeoff_number,NULL,w.amount,0,0,0,0,NULL
        FROM finance_writeoffs w JOIN sales_invoices s ON s.id=w.invoice_id WHERE w.status='posted'
        UNION ALL
        SELECT 'writeoff_reversal',w.id,s.office_id,s.customer_id,w.reversed_on,w.writeoff_number,NULL,w.amount,0,0,0,0,NULL
        FROM finance_writeoffs w JOIN sales_invoices s ON s.id=w.invoice_id WHERE w.status='posted' AND w.reversed_on IS NOT NULL
    )
    SELECT e.*,c.customer_code FROM events e JOIN customers c ON c.id=e.customer_id
    WHERE e.office_id=? AND e.posted_on BETWEEN ? AND ?
        AND NOT EXISTS(SELECT 1 FROM sales_gl_journals j WHERE j.kind COLLATE utf8mb4_unicode_ci=e.kind AND j.source_id=e.source_id)
    ORDER BY e.posted_on,e.kind,e.source_id";
    $query=$pdo->prepare($sql);
    $query->execute([$office,$from,$to]);
    return $query->fetchAll();
}

function sales_gl_posting(array $row): array
{
    $amount=receivable_money_cents($row['amount']);
    $kind=$row['kind'];
    if ($kind==='invoice' || $kind==='return_credit') {
        $parts=[];
        foreach (['taxable','cgst','sgst','igst'] as $field) {
            $parts[$field]=receivable_money_cents($row[$field]);
        }
        $rounding=$amount-array_sum($parts);
        if ($kind==='invoice') {
            $stored=(string)$row['expected_rounding'];
            $expected=receivable_money_cents(ltrim($stored,'-'))*(str_starts_with($stored,'-') ? -1 : 1);
            if ($rounding!==$expected) {
                throw new DomainException('Invoice '.$row['reference'].' does not reconcile with its recorded rounding.');
            }
        }
        $partAccount=$kind==='invoice' ? 'REVENUE' : 'RETURNS';
        $lines=['RECEIVABLE'=>$amount,$partAccount=>-$parts['taxable'],
            'CGST'=>-$parts['cgst'],'SGST'=>-$parts['sgst'],'IGST'=>-$parts['igst'],'ROUNDING'=>-$rounding];
        $invert=$kind==='return_credit';
    } else {
        $lines=match ($kind) {
            'receipt','receipt_reversal'=>['CLEARING'=>$amount,'RECEIVABLE'=>-$amount],
            'refund','refund_reversal'=>['RECEIVABLE'=>$amount,'CLEARING'=>-$amount],
            'writeoff','writeoff_reversal'=>['WRITEOFF'=>$amount,'RECEIVABLE'=>-$amount],
            default=>throw new DomainException('Unknown Sales GL transaction type.'),
        };
        $invert=str_ends_with($kind,'_reversal');
    }
    if ($invert) {
        $lines=array_map(static fn(int $value)=>-$value,$lines);
    }
    return array_filter($lines,static fn(int $value)=>$value!==0);
}

function sales_gl_mappings(PDO $pdo,int $office): array
{
    $query=$pdo->prepare('SELECT local_account,gl_account FROM sales_gl_account_map WHERE office_id=?');
    $query->execute([$office]);
    return $query->fetchAll(PDO::FETCH_KEY_PAIR);
}

function save_sales_gl_mappings(PDO $pdo,int $office,array $input): void
{
    supplier_gl_office($pdo,$office,true);
    $query=$pdo->prepare('INSERT INTO sales_gl_account_map(office_id,local_account,gl_account,updated_by)
        VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE gl_account=VALUES(gl_account),updated_by=VALUES(updated_by),updated_at=NOW(6)');
    $delete=$pdo->prepare('DELETE FROM sales_gl_account_map WHERE office_id=? AND local_account=?');
    $previous=sales_gl_mappings($pdo,$office);
    $changes=[];
    foreach (sales_gl_accounts() as $code=>$label) {
        $value=$input[$code] ?? null;
        if (!is_string($value) || (trim($value)!=='' && !preg_match('~\A[A-Za-z0-9][A-Za-z0-9 ._/-]{0,59}\z~',trim($value)))) {
            throw new DomainException('Enter a valid GL account code for '.$label.'.');
        }
        $value=trim($value);
        if ($value===($previous[$code] ?? '')) { continue; }
        if ($value==='') {
            $delete->execute([$office,$code]);
        } else {
            $query->execute([$office,$code,$value,(int)user()['id']]);
        }
        $changes[$code]=['from'=>$previous[$code] ?? null,'to'=>$value ?: null];
    }
    if ($changes) { audit($pdo,'update','sales_gl_mapping',$office,['changes'=>$changes]); }
}

function create_sales_gl_export(PDO $pdo,int $office,string $from,string $to,string $key): int
{
    $location=supplier_gl_office($pdo,$office,true);
    if (str_contains($from.$to,"\0") || !valid_iso_date($from) || !valid_iso_date($to)
        || $from>$to || $to>date('Y-m-d') || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Choose a valid posting date range ending on or before today.');
    }
    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT id,office_id,from_on,to_on,created_by FROM sales_gl_exports WHERE request_key=?');
    $query->execute([$key]);
    if ($prior=$query->fetch()) {
        if ((int)$prior['office_id']!==$office || $prior['from_on']!==$from || $prior['to_on']!==$to || (int)$prior['created_by']!==$actor) {
            throw new DomainException('This export form has already been used.');
        }
        return (int)$prior['id'];
    }
    $mapping=sales_gl_mappings($pdo,$office);
    $entries=[];
    foreach (sales_gl_events($pdo,$office,$from,$to) as $event) {
        $lines=sales_gl_posting($event);
        if (!$lines) { continue; }
        $debit=0;
        $posting=[];
        foreach ($lines as $account=>$value) {
            if (!isset($mapping[$account])) {
                throw new DomainException('Map the '.$account.' account before exporting '.$event['reference'].'.');
            }
            $debit+=max(0,$value);
            $posting[]=['local_account'=>$account,'gl_account'=>$mapping[$account],
                'debit'=>receivable_decimal(max(0,$value)),'credit'=>receivable_decimal(max(0,-$value))];
        }
        if ($debit<=0 || array_sum($lines)!==0 || $debit>99999999999999) {
            throw new DomainException('The journal for '.$event['reference'].' is unbalanced or exceeds the supported amount.');
        }
        $entries[]=[$event['kind'],$event['source_id'],$event['posted_on'],$event['reference'],$event['customer_code'],
            $event['payment_method'],receivable_decimal($debit),json_encode($posting,JSON_THROW_ON_ERROR)];
    }
    if (!$entries) { throw new DomainException('There are no new sales journals with amounts in this date range.'); }
    $pdo->prepare('INSERT INTO sales_gl_exports(office_id,office_code,from_on,to_on,created_by,request_key)
        VALUES(?,?,?,?,?,?)')->execute([$office,$location['code'],$from,$to,$actor,$key]);
    $id=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO sales_gl_journals
        (export_id,kind,source_id,posted_on,reference,customer_code,payment_method,total,lines_json) VALUES(?,?,?,?,?,?,?,?,?)');
    foreach ($entries as $entry) { $insert->execute([$id,...$entry]); }
    audit($pdo,'export','sales_gl_export',$id,['office_id'=>$office,'journals'=>count($entries),'from'=>$from,'to'=>$to,'mapping'=>$mapping]);
    return $id;
}

function sales_gl_export_record(PDO $pdo,int $id): array
{
    $args=[$id];
    $scope=workflow_scope_filter('x.office_id','o.region_id',$args);
    $query=$pdo->prepare('SELECT x.*,o.name AS office_name FROM sales_gl_exports x JOIN offices o ON o.id=x.office_id
        WHERE x.id=?'.$scope);
    $query->execute($args);
    $export=$query->fetch();
    if (!$export) { throw new DomainException('Sales GL export unavailable in your office scope.'); }
    return $export;
}

function sales_gl_journals(PDO $pdo,int $id): array
{
    $query=$pdo->prepare('SELECT j.*,r.outcome,r.gl_reference,r.actual_debit,r.actual_credit,r.message
        FROM sales_gl_journals j LEFT JOIN sales_gl_result_lines r ON r.journal_id=j.id
        AND r.result_id=(SELECT MAX(old.result_id) FROM sales_gl_result_lines old WHERE old.journal_id=j.id)
        WHERE j.export_id=? ORDER BY j.posted_on,j.id');
    $query->execute([$id]);
    return $query->fetchAll();
}

function reconcile_sales_gl_export(PDO $pdo,int $id,string $reference,string $key,array $rows): void
{
    if ($reference==='' || mb_strlen($reference)>200 || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter the accounting result reference.');
    }
    $export=sales_gl_export_record($pdo,$id);
    $lock=$pdo->prepare('SELECT id FROM sales_gl_exports WHERE id=? FOR UPDATE');
    $lock->execute([$id]);
    $actor=(int)user()['id'];
    $hash=hash('sha256',json_encode([$reference,$rows],JSON_THROW_ON_ERROR));
    $query=$pdo->prepare('SELECT export_id,recorded_by,payload_hash FROM sales_gl_results WHERE request_key=?');
    $query->execute([$key]);
    if ($prior=$query->fetch()) {
        if ((int)$prior['export_id']!==$id || (int)$prior['recorded_by']!==$actor || $prior['payload_hash']!==$hash) {
            throw new DomainException('This result form has already been used.');
        }
        return;
    }
    $journals=array_column(sales_gl_journals($pdo,$id),null,'id');
    $results=[];
    foreach ($rows as $journalId=>[$decision,$glReference,$debit,$credit,$message]) {
        $journal=$journals[$journalId] ?? null;
        if (!$journal || $journal['outcome']==='matched') {
            throw new DomainException('Journal #'.$journalId.' is already reconciled or is outside this export.');
        }
        $outcome='rejected';
        if ($decision==='posted') {
            $expected=receivable_money_cents($journal['total']);
            $outcome=receivable_money_cents($debit)===$expected && receivable_money_cents($credit)===$expected
                ? 'matched' : 'amount_mismatch';
        }
        $results[]=[$journalId,$outcome,$glReference,$debit,$credit,$message];
    }
    $pdo->prepare('INSERT INTO sales_gl_results(export_id,reference,request_key,payload_hash,recorded_by)
        VALUES(?,?,?,?,?)')->execute([$id,$reference,$key,$hash,$actor]);
    $resultId=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO sales_gl_result_lines
        (result_id,journal_id,outcome,gl_reference,actual_debit,actual_credit,message) VALUES(?,?,?,?,?,?,?)');
    foreach ($results as $row) { $insert->execute([$resultId,...$row]); }
    audit($pdo,'reconcile','sales_gl_export',$id,[
        'office_id'=>(int)$export['office_id'],'result_id'=>$resultId,'reference'=>$reference,'journal_count'=>count($results),
    ]);
}

function sales_gl_download(array $export,array $journals,bool $template): never
{
    $id=(int)$export['id'];
    $name=$template ? 'sales-gl-result-template-' : 'sales-gl-export-';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.$name.$id.'.csv"');
    $out=fopen('php://output','w');
    if ($template) {
        fputcsv($out,['journal_id','result','gl_reference','debit_inr','credit_inr','message'],',','"','');
        foreach ($journals as $entry) {
            if ($entry['outcome']!=='matched') { fputcsv($out,[$entry['id'],'','','','',''],',','"',''); }
        }
    } else {
        fputcsv($out,['journal_id','office_code','posting_date','transaction_type','reference','customer_code',
            'payment_method','local_account','gl_account','debit_inr','credit_inr'],',','"','');
        foreach ($journals as $entry) {
            foreach (json_decode($entry['lines_json'],true,512,JSON_THROW_ON_ERROR) as $line) {
                $row=[$entry['id'],$export['office_code'],$entry['posted_on'],$entry['kind'],$entry['reference'],
                    $entry['customer_code'],$entry['payment_method'],$line['local_account'],$line['gl_account'],$line['debit'],$line['credit']];
                fputcsv($out,array_map(static fn($value)=>is_string($value) && preg_match('/^\s*[=+@-]/',$value)
                    ? "'".$value : $value,$row),',','"','');
            }
        }
    }
    exit;
}

function sales_gl_page(PDO $pdo,string $method): never
{
    require_access('finance','view');
    header('Cache-Control: private, no-store');
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $office=filter_var($_GET['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        if (!in_array($action,['mapping','export','result'],true)) { http_response_code(405); exit; }
        require_access('finance',match ($action) {'mapping'=>'approve','export'=>'create','result'=>'edit'});
        $office=(int)($_POST['office_id'] ?? 0);
        $id=(int)($_POST['id'] ?? 0);
        $key=is_string($_POST['request_key'] ?? null) ? $_POST['request_key'] : '';
        try {
            $rows=$action==='result' ? read_supplier_gl_result_upload($_FILES['result_csv'] ?? []) : [];
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            if ($action==='mapping') {
                save_sales_gl_mappings($pdo,$office,is_array($_POST['mapping'] ?? null) ? $_POST['mapping'] : []);
            } elseif ($action==='export') {
                $from=is_string($_POST['from_on'] ?? null) ? $_POST['from_on'] : '';
                $to=is_string($_POST['to_on'] ?? null) ? $_POST['to_on'] : '';
                $id=create_sales_gl_export($pdo,$office,$from,$to,$key);
            } else {
                $reference=is_string($_POST['result_reference'] ?? null) ? trim($_POST['result_reference']) : '';
                reconcile_sales_gl_export($pdo,$id,$reference,$key,$rows);
            }
            $pdo->commit();
            flash(match ($action) {'mapping'=>'Sales GL accounts saved.','export'=>'Sales GL export created.','result'=>'Accounting results compared and recorded.'});
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The Sales GL action could not be completed.','error');
            }
        }
        go('sales-gl?'.http_build_query($id>0 ? ['id'=>$id] : ['office_id'=>$office]));
    }
    if ($method!=='GET') { http_response_code(405); exit; }
    if ($id) {
        try {
            $export=sales_gl_export_record($pdo,$id);
        } catch (DomainException $error) {
            http_response_code(404);
            exit('Sales GL export not found in your scope.');
        }
        $journals=sales_gl_journals($pdo,$id);
        $download=$_GET['download'] ?? '';
        if (in_array($download,['csv','result-template'],true)) { sales_gl_download($export,$journals,$download==='result-template'); }
        show_sales_gl_export($export,$journals);
    } else {
        $args=[];
        $scope=workflow_scope_filter('o.id','o.region_id',$args);
        $query=$pdo->prepare('SELECT o.id,o.code,o.name FROM offices o WHERE o.is_active=1'.$scope.' ORDER BY o.name');
        $query->execute($args);
        $offices=array_column($query->fetchAll(),null,'id');
        $office=isset($offices[$office]) ? $office : (int)array_key_first($offices);
        $mapping=$office ? sales_gl_mappings($pdo,$office) : [];
        $query=$pdo->prepare('SELECT x.*,(SELECT COUNT(*) FROM sales_gl_journals j WHERE j.export_id=x.id) AS journal_count
            FROM sales_gl_exports x WHERE x.office_id=? ORDER BY x.id DESC LIMIT 100');
        $query->execute([$office]);
        show_sales_gl_register($offices,$office,$mapping,$query->fetchAll());
    }
    exit;
}
