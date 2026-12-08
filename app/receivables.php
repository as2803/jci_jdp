<?php
declare(strict_types=1);

function receivable_money_cents(mixed $amount): int
{
    if (!is_string($amount) || !preg_match('/\A\d{1,12}(?:\.\d{1,2})?\z/',trim($amount))) {
        throw new DomainException('Enter payment amounts in rupees with up to two decimal places.');
    }
    [$rupees,$paise]=array_pad(explode('.',trim($amount),2),2,'');
    return 100*(int)$rupees+(int)str_pad($paise,2,'0');
}

function receivable_decimal(int $cents): string
{
    return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
}

function receivable_methods(): array
{
    return ['bank'=>'Bank transfer','upi'=>'UPI','cheque'=>'Cheque','cash'=>'Cash','card'=>'Card'];
}

function receivable_ledger_sql(string $asOf,bool $scoped=true): array
{
    $args=array_fill(0,12,$asOf);
    $debits='i.net_payable+COALESCE(f.refunded,0)+COALESCE(outgoing.amount,0)';
    $credits='COALESCE(p.paid,0)+COALESCE(n.credited,0)+COALESCE(incoming.amount,0)';
    $netDebt='('.$debits.')-('.$credits.')';
    $sql='SELECT i.id,i.invoice_number,i.invoice_date,i.due_on,i.office_id,i.customer_id,o.name AS office,
                 c.customer_code,c.name AS customer,i.net_payable AS invoiced,
                 COALESCE(p.paid,0) AS paid,COALESCE(n.credited,0) AS credited,
                 COALESCE(f.refunded,0) AS refunded,COALESCE(incoming.amount,0) AS credit_in,COALESCE(outgoing.amount,0) AS credit_out,
                 COALESCE(w.written_off,0) AS posted_writeoff,
                 LEAST(COALESCE(w.written_off,0),GREATEST('.$netDebt.',0)) AS written_off,
                 GREATEST('.$netDebt.'-COALESCE(w.written_off,0),0) AS outstanding,
                 GREATEST(-('.$netDebt.'),0) AS customer_credit
          FROM sales_invoices i JOIN customers c ON c.id=i.customer_id JOIN offices o ON o.id=i.office_id
          LEFT JOIN (
              SELECT a.invoice_id,SUM(a.amount) AS paid
              FROM finance_payment_allocations a JOIN finance_receipts r ON r.id=a.receipt_id
              LEFT JOIN finance_payment_reversals x ON x.receipt_id=r.id AND x.reversed_on<=?
              WHERE r.received_on<=? AND x.receipt_id IS NULL GROUP BY a.invoice_id
          ) p ON p.invoice_id=i.id
          LEFT JOIN (
              SELECT invoice_id,SUM(net_credit) AS credited FROM sales_returns
              WHERE status=\'posted\' AND posted_on<=? GROUP BY invoice_id
          ) n ON n.invoice_id=i.id
          LEFT JOIN (
              SELECT invoice_id,SUM(amount) AS refunded FROM finance_refunds
              WHERE status=\'paid\' AND paid_on<=? AND (reversed_on IS NULL OR reversed_on>?) GROUP BY invoice_id
          ) f ON f.invoice_id=i.id
          LEFT JOIN (
              SELECT target_invoice_id,SUM(amount) AS amount FROM finance_credit_allocations
              WHERE applied_on<=? AND (reversed_on IS NULL OR reversed_on>?) GROUP BY target_invoice_id
          ) incoming ON incoming.target_invoice_id=i.id
          LEFT JOIN (
              SELECT source_invoice_id,SUM(amount) AS amount FROM finance_credit_allocations
              WHERE applied_on<=? AND (reversed_on IS NULL OR reversed_on>?) GROUP BY source_invoice_id
          ) outgoing ON outgoing.source_invoice_id=i.id
          LEFT JOIN (
              SELECT invoice_id,SUM(amount) AS written_off FROM finance_writeoffs
              WHERE status=\'posted\' AND posted_on<=? AND (reversed_on IS NULL OR reversed_on>?) GROUP BY invoice_id
          ) w ON w.invoice_id=i.id WHERE i.invoice_date<=?';
    if ($scoped) { $sql.=workflow_scope_filter('i.office_id','o.region_id',$args); }
    return [$sql,$args];
}

function find_receivable_invoice(PDO $pdo,int $invoiceId,string $asOf): ?array
{
    [$sql,$args]=receivable_ledger_sql($asOf);
    $q=$pdo->prepare($sql.' AND i.id=?');
    $q->execute([...$args,$invoiceId]);
    return $q->fetch() ?: null;
}

function find_finance_receipt(PDO $pdo,int $id): ?array
{
    $args=[$id];
    $sql='SELECT r.*,c.customer_code,c.name AS customer,o.name AS office,u.name AS maker,
                 x.reversed_on,x.reason AS reversal_reason,checker.name AS reversed_by_name
          FROM finance_receipts r JOIN customers c ON c.id=r.customer_id JOIN offices o ON o.id=r.office_id
          JOIN users u ON u.id=r.created_by LEFT JOIN finance_payment_reversals x ON x.receipt_id=r.id
          LEFT JOIN users checker ON checker.id=x.reversed_by WHERE r.id=?';
    $sql.=workflow_scope_filter('r.office_id','o.region_id',$args);
    $query=$pdo->prepare($sql);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function lock_receivable_account(PDO $pdo,int $officeId,int $customerId): void
{
    // Capture and reversal take the same locks in the same order.
    $office=$pdo->prepare('SELECT id FROM offices WHERE id=? FOR UPDATE');
    $office->execute([$officeId]);
    $customer=$pdo->prepare('SELECT id FROM customers WHERE id=? FOR UPDATE');
    $customer->execute([$customerId]);
    if (!$office->fetchColumn() || !$customer->fetchColumn()) {
        throw new DomainException('The customer or office is unavailable.');
    }
}

function record_finance_receipt(PDO $pdo,int $anchorInvoice,array $input): int
{
    $date=$input['received_on'] ?? '';
    $method=$input['payment_method'] ?? '';
    $reference=$input['external_reference'] ?? '';
    $notes=$input['notes'] ?? '';
    $key=$input['request_key'] ?? '';
    $allocations=$input['allocation'] ?? null;
    $today=date('Y-m-d');
    if (!is_string($date) || str_contains($date,"\0") || !valid_iso_date($date) || $date>$today
        || !is_string($method) || !isset(receivable_methods()[$method])
        || !is_string($reference) || mb_strlen(trim($reference))>100 || ($method!=='cash' && trim($reference)==='')
        || !is_string($notes) || mb_strlen(trim($notes))>500 || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)
        || !is_array($allocations) || count($allocations)>100) {
        throw new DomainException('Enter a valid payment date, method, reference, and invoice allocations.');
    }
    $reference=trim($reference);
    $amount=receivable_money_cents($input['amount'] ?? '');
    $applied=[];
    foreach ($allocations as $invoiceId=>$raw) {
        $id=filter_var($invoiceId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id || !is_string($raw)) { throw new DomainException('Enter valid amounts against the listed invoices.'); }
        if (trim($raw)==='') { continue; }
        $cents=receivable_money_cents($raw);
        if ($cents>0) { $applied[$id]=$cents; }
    }
    if (!$applied || $amount<1 || array_sum($applied)!==$amount) {
        throw new DomainException('Allocate the full payment amount across one or more invoices.');
    }
    $anchor=find_receivable_invoice($pdo,$anchorInvoice,$today);
    if (!$anchor) { throw new DomainException('The selected invoice is outside your office scope.'); }
    $officeId=(int)$anchor['office_id'];
    $customerId=(int)$anchor['customer_id'];
    $userId=(int)user()['id'];

    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,$officeId,$customerId);
        $existing=$pdo->prepare('SELECT id FROM finance_receipts WHERE request_key=? AND office_id=? AND customer_id=? AND created_by=?');
        $existing->execute([$key,$officeId,$customerId,$userId]);
        if ($existingId=$existing->fetchColumn()) {
            $pdo->commit();
            return (int)$existingId;
        }
        if ($reference!=='') {
            $duplicate=$pdo->prepare('SELECT r.id FROM finance_receipts r LEFT JOIN finance_payment_reversals x ON x.receipt_id=r.id
                                      WHERE r.office_id=? AND r.payment_method=? AND r.external_reference=? AND x.receipt_id IS NULL LIMIT 1');
            $duplicate->execute([$officeId,$method,$reference]);
            if ($duplicate->fetchColumn()) { throw new DomainException('An active receipt already uses this payment reference in the office.'); }
        }
        $ids=array_keys($applied);
        sort($ids,SORT_NUMERIC);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $query=$pdo->prepare("SELECT id,invoice_date,net_payable FROM sales_invoices
                              WHERE office_id=? AND customer_id=? AND id IN ($marks) ORDER BY id FOR UPDATE");
        $query->execute([$officeId,$customerId,...$ids]);
        $invoices=$query->fetchAll();
        if (count($invoices)!==count($ids)) { throw new DomainException('All allocations must belong to the same customer and invoice office.'); }

        $query=$pdo->prepare("SELECT a.invoice_id,a.amount,r.received_on,x.reversed_on
                              FROM finance_payment_allocations a JOIN finance_receipts r ON r.id=a.receipt_id
                              LEFT JOIN finance_payment_reversals x ON x.receipt_id=r.id WHERE a.invoice_id IN ($marks)");
        $query->execute($ids);
        $events=[];
        foreach ($query->fetchAll() as $row) {
            $id=(int)$row['invoice_id'];
            $cents=receivable_money_cents((string)$row['amount']);
            $events[$id][$row['received_on']]=($events[$id][$row['received_on']] ?? 0)+$cents;
            if ($row['reversed_on']) {
                $events[$id][$row['reversed_on']]=($events[$id][$row['reversed_on']] ?? 0)-$cents;
            }
        }
        $creditNotes=$pdo->prepare("SELECT invoice_id,posted_on,net_credit FROM sales_returns
                                     WHERE status='posted' AND invoice_id IN ($marks)");
        $creditNotes->execute($ids);
        foreach ($creditNotes->fetchAll() as $note) {
            $id=(int)$note['invoice_id'];
            $day=$note['posted_on'];
            $events[$id][$day]=($events[$id][$day] ?? 0)+receivable_money_cents((string)$note['net_credit']);
        }
        $payouts=$pdo->prepare("SELECT invoice_id,amount,paid_on,reversed_on FROM finance_refunds
                                 WHERE status='paid' AND invoice_id IN ($marks)");
        $payouts->execute($ids);
        foreach ($payouts->fetchAll() as $payout) {
            $id=(int)$payout['invoice_id'];
            $day=$payout['paid_on'];
            $cents=receivable_money_cents((string)$payout['amount']);
            $events[$id][$day]=($events[$id][$day] ?? 0)-$cents;
            if ($payout['reversed_on']) {
                $day=$payout['reversed_on'];
                $events[$id][$day]=($events[$id][$day] ?? 0)+$cents;
            }
        }
        $credits=$pdo->prepare("SELECT source_invoice_id AS invoice_id,amount,applied_on,reversed_on,-1 AS credit_sign
                                 FROM finance_credit_allocations WHERE source_invoice_id IN ($marks)
                                 UNION ALL
                                 SELECT target_invoice_id,amount,applied_on,reversed_on,1
                                 FROM finance_credit_allocations WHERE target_invoice_id IN ($marks)");
        $credits->execute([...$ids,...$ids]);
        foreach ($credits->fetchAll() as $allocation) {
            $id=(int)$allocation['invoice_id'];
            $day=$allocation['applied_on'];
            $change=receivable_money_cents((string)$allocation['amount'])*(int)$allocation['credit_sign'];
            $events[$id][$day]=($events[$id][$day] ?? 0)+$change;
            if ($allocation['reversed_on']) {
                $day=$allocation['reversed_on'];
                $events[$id][$day]=($events[$id][$day] ?? 0)-$change;
            }
        }
        $writeoffs=$pdo->prepare("SELECT invoice_id,amount,posted_on,reversed_on FROM finance_writeoffs
                                  WHERE status='posted' AND invoice_id IN ($marks)");
        $writeoffs->execute($ids);
        foreach ($writeoffs->fetchAll() as $writeoff) {
            $id=(int)$writeoff['invoice_id'];
            $day=$writeoff['posted_on'];
            $cents=receivable_money_cents((string)$writeoff['amount']);
            $events[$id][$day]=($events[$id][$day] ?? 0)+$cents;
            if ($writeoff['reversed_on']) {
                $day=$writeoff['reversed_on'];
                $events[$id][$day]=($events[$id][$day] ?? 0)-$cents;
            }
        }
        foreach ($invoices as $invoice) {
            $id=(int)$invoice['id'];
            if ($date<$invoice['invoice_date']) { throw new DomainException('A payment cannot be dated before an allocated invoice.'); }
            $timeline=$events[$id] ?? [];
            $timeline[$date]=($timeline[$date] ?? 0)+$applied[$id];
            ksort($timeline);
            $running=0;
            $limit=receivable_money_cents((string)$invoice['net_payable']);
            foreach ($timeline as $day=>$change) {
                $running+=$change;
                if ($day>=$date && $running>$limit) {
                    throw new DomainException('An allocation exceeds the invoice balance on the payment date or a subsequent date. Review existing payments, credit activity, refunds and write-offs.');
                }
            }
        }
        $pdo->prepare('INSERT INTO finance_receipts(receipt_number,request_key,office_id,customer_id,received_on,payment_method,external_reference,amount,notes,created_by)
                       VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(['TMP-'.bin2hex(random_bytes(8)),$key,$officeId,$customerId,$date,$method,
                           $reference === '' ? null : $reference,receivable_decimal($amount),trim($notes) === '' ? null : trim($notes),$userId]);
        $id=(int)$pdo->lastInsertId();
        $number='JDP-RCT-'.str_replace('-','',$date).'-'.str_pad((string)$id,5,'0',STR_PAD_LEFT);
        $pdo->prepare('UPDATE finance_receipts SET receipt_number=? WHERE id=?')->execute([$number,$id]);
        $insert=$pdo->prepare('INSERT INTO finance_payment_allocations(receipt_id,invoice_id,amount) VALUES(?,?,?)');
        foreach ($applied as $invoiceId=>$cents) { $insert->execute([$id,$invoiceId,receivable_decimal($cents)]); }
        audit($pdo,'receipt_allocated','finance_receipt',$id,['office_id'=>$officeId,'customer_id'=>$customerId,
            'invoices'=>$ids,'amount'=>receivable_decimal($amount),'received_on'=>$date]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function reverse_finance_receipt(PDO $pdo,int $id,string $reason): void
{
    $reason=trim($reason);
    if ($reason==='' || mb_strlen($reason)>500) { throw new DomainException('Provide a reversal reason of up to 500 characters.'); }
    $receipt=find_finance_receipt($pdo,$id);
    if (!$receipt || (int)$receipt['created_by']===(int)user()['id']) {
        throw new DomainException('A different authorized reviewer in scope must reverse the receipt.');
    }
    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,(int)$receipt['office_id'],(int)$receipt['customer_id']);
        $check=$pdo->prepare('SELECT receipt_id FROM finance_payment_reversals WHERE receipt_id=? FOR UPDATE');
        $check->execute([$id]);
        if ($check->fetchColumn()) { throw new DomainException('The receipt has already been reversed.'); }
        $pdo->prepare('INSERT INTO finance_payment_reversals(receipt_id,reversed_on,reversed_by,reason) VALUES(?,?,?,?)')
            ->execute([$id,date('Y-m-d'),(int)user()['id'],$reason]);
        audit($pdo,'receipt_reversed','finance_receipt',$id,['receipt_number'=>$receipt['receipt_number'],'reason'=>$reason]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function handle_receivables(PDO $pdo,string $path,string $method): void
{
    if (!in_array($path,['receivables','receivable-payment','receivable-receipt','receivable-payments'],true)) { return; }
    require_access('finance');
    $today=date('Y-m-d');
    if ($path==='receivable-payment') {
        require_access('finance','create');
        $invoiceId=filter_var($_GET['invoice_id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
        $url='receivable-payment?invoice_id='.$invoiceId;
        if ($method==='POST') {
            verify_csrf();
            try {
                $receiptId=record_finance_receipt($pdo,$invoiceId,$_POST);
                flash('Payment recorded and allocated.');
                go('receivable-receipt?id='.$receiptId);
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) { error_log($error->getMessage()); flash('The receipt could not be recorded.','error'); }
            go($url);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        $invoice=find_receivable_invoice($pdo,$invoiceId,$today);
        if (!$invoice) { http_response_code(404); exit('Invoice not found.'); }
        [$sql,$args]=receivable_ledger_sql($today);
        $query=$pdo->prepare('SELECT * FROM ('.$sql.') a WHERE a.customer_id=? AND a.office_id=? AND a.outstanding>0
                              ORDER BY (a.id=?) DESC,a.invoice_date,a.id LIMIT 100');
        $query->execute([...$args,$invoice['customer_id'],$invoice['office_id'],$invoiceId]);
        render_receivable_payment($invoice,$query->fetchAll(),$today,$url);
        exit;
    }

    if ($path==='receivable-receipt') {
        $id=filter_var($_GET['id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
        if ($method==='POST') {
            require_access('finance','approve');
            verify_csrf();
            $reason=$_POST['reason'] ?? '';
            try {
                if (!is_string($reason)) { throw new DomainException('Enter a valid reversal reason.'); }
                reverse_finance_receipt($pdo,$id,$reason);
                flash('Receipt reversed. Its invoice balances were restored.');
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) { error_log($error->getMessage()); flash('The receipt could not be reversed.','error'); }
            go('receivable-receipt?id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        $receipt=find_finance_receipt($pdo,$id);
        if (!$receipt) { http_response_code(404); exit('Receipt not found.'); }
        $query=$pdo->prepare('SELECT i.invoice_number,i.invoice_date,a.amount FROM finance_payment_allocations a
                              JOIN sales_invoices i ON i.id=a.invoice_id WHERE a.receipt_id=? ORDER BY i.invoice_date,i.id');
        $query->execute([$id]);
        render_receivable_receipt($receipt,$query->fetchAll());
        exit;
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    if ($path==='receivable-payments') {
        render_receivable_payments($pdo);
        exit;
    }
    render_receivables_ledger($pdo,$today);
    exit;
}
