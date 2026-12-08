<?php
declare(strict_types=1);

function finance_refund_statuses(): array
{
    return ['requested'=>'Awaiting approval','approved'=>'Approved for payout','paid'=>'Paid',
        'rejected'=>'Rejected','withdrawn'=>'Withdrawn','reversed'=>'Reversed'];
}

function finance_refund_display_status(array $row): string
{
    return $row['reversed_on']===null ? $row['status'] : 'reversed';
}

function find_finance_refund(PDO $pdo,int $id): ?array
{
    $args=[$id];
    $sql='SELECT f.*,i.invoice_number,i.customer_id,c.customer_code,c.name AS customer,o.name AS office,
                 maker.name AS requester,approver.name AS reviewer,payer.name AS recorder,rev.name AS reversed_by_name
          FROM finance_refunds f JOIN sales_invoices i ON i.id=f.invoice_id JOIN customers c ON c.id=i.customer_id
          JOIN offices o ON o.id=f.office_id JOIN users maker ON maker.id=f.created_by
          LEFT JOIN users approver ON approver.id=f.decided_by LEFT JOIN users payer ON payer.id=f.paid_by
          LEFT JOIN users rev ON rev.id=f.reversed_by WHERE f.id=?';
    $sql.=workflow_scope_filter('f.office_id','o.region_id',$args);
    $query=$pdo->prepare($sql);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function refund_reason(mixed $raw,string $message): string
{
    if (!is_string($raw) || trim($raw)==='' || mb_strlen(trim($raw))>500) { throw new DomainException($message); }
    return trim($raw);
}

function refund_reserved_cents(PDO $pdo,int $invoiceId,int $except=0): int
{
    $query=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance_refunds
                          WHERE invoice_id=? AND id<>? AND status IN ('requested','approved')");
    $query->execute([$invoiceId,$except]);
    return receivable_money_cents((string)$query->fetchColumn());
}

function available_return_credit_cents(PDO $pdo,array $invoice,int $except=0): int
{
    if ((float)$invoice['credited']<=0) { return 0; }
    $surplus=receivable_money_cents((string)$invoice['customer_credit']);
    return max(0,$surplus-refund_reserved_cents($pdo,(int)$invoice['id'],$except));
}

function require_refund_capacity(PDO $pdo,int $invoiceId,int $amount,int $except=0): void
{
    $invoice=find_receivable_invoice($pdo,$invoiceId,date('Y-m-d'));
    if (!$invoice || $amount>available_return_credit_cents($pdo,$invoice,$except)) {
        throw new DomainException('The refund exceeds the invoice credit available after other open refunds.');
    }
}

function request_finance_refund(PDO $pdo,int $invoiceId,array $input): int
{
    if (!can_access('finance','create')) { throw new DomainException('Your role cannot request refunds.'); }
    $amount=receivable_money_cents($input['amount'] ?? null);
    $method=$input['payment_method'] ?? '';
    $key=$input['request_key'] ?? '';
    $reason=refund_reason($input['reason'] ?? null,'Enter a refund reason of up to 500 characters.');
    if ($amount<1 || !is_string($method) || !isset(receivable_methods()[$method])
        || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter a positive refund amount and choose a payout method.');
    }

    $invoice=find_receivable_invoice($pdo,$invoiceId,date('Y-m-d'));
    if (!$invoice) { throw new DomainException('The invoice is outside your Finance scope.'); }
    $officeId=(int)$invoice['office_id'];
    $actor=(int)user()['id'];
    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,$officeId,(int)$invoice['customer_id']);
        $prior=$pdo->prepare('SELECT id FROM finance_refunds WHERE request_key=? AND invoice_id=? AND created_by=?');
        $prior->execute([$key,$invoiceId,$actor]);
        if ($id=$prior->fetchColumn()) { $pdo->commit(); return (int)$id; }

        require_refund_capacity($pdo,$invoiceId,$amount);
        $number='JDP-RFD-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(6)));
        $pdo->prepare('INSERT INTO finance_refunds
                       (refund_number,request_key,invoice_id,office_id,amount,payment_method,request_reason,created_by)
                       VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$number,$key,$invoiceId,$officeId,receivable_decimal($amount),$method,$reason,$actor]);
        $id=(int)$pdo->lastInsertId();
        audit($pdo,'finance_refund_requested','finance_refund',$id,['invoice_id'=>$invoiceId,'office_id'=>$officeId,
            'amount'=>receivable_decimal($amount),'method'=>$method,'reason'=>$reason]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function finance_refund_actions(array $row): array
{
    $status=finance_refund_display_status($row);
    $actor=(int)user()['id'];
    $creator=$actor===(int)$row['created_by'];
    $review=can_access('finance','approve');
    $create=can_access('finance','create');
    $actions=[];
    if ($review && !$creator && in_array($status,['requested','approved'],true)) {
        if ($status==='requested') { $actions[]='approve'; }
        $actions[]='reject';
    }
    if ($create && $creator && in_array($status,['requested','approved'],true)) { $actions[]='withdraw'; }
    if ($create && $status==='approved' && $actor!==(int)$row['decided_by']) { $actions[]='pay'; }
    if ($review && $status==='paid' && $actor!==(int)$row['paid_by']) { $actions[]='reverse'; }
    return $actions;
}

function record_finance_refund_payout(PDO $pdo,array $refund,array $input): void
{
    $date=$input['paid_on'] ?? '';
    $reference=$input['payout_reference'] ?? '';
    $today=date('Y-m-d');
    $approvedOn=substr($refund['decided_at'],0,10);
    if (!is_string($date) || str_contains($date,"\0") || !valid_iso_date($date) || $date<$approvedOn || $date>$today) {
        throw new DomainException('Enter a payout date between approval and today.');
    }
    if (!is_string($reference) || trim($reference)==='' || mb_strlen(trim($reference))>100 || preg_match('/[\r\n\0]/',$reference)) {
        throw new DomainException('Enter the bank, payment or cash voucher reference, up to 100 characters.');
    }
    $reference=trim($reference);
    $amount=receivable_money_cents((string)$refund['amount']);
    $invoiceId=(int)$refund['invoice_id'];
    $id=(int)$refund['id'];
    require_refund_capacity($pdo,$invoiceId,$amount,$id);
    $historical=find_receivable_invoice($pdo,$invoiceId,$date);
    if (!$historical || $amount>receivable_money_cents((string)$historical['customer_credit'])) {
        throw new DomainException('The invoice did not have enough customer credit on the payout date.');
    }
    $query=$pdo->prepare('SELECT id FROM finance_refunds WHERE office_id=? AND payment_method=? AND payout_reference=?');
    $query->execute([$refund['office_id'],$refund['payment_method'],$reference]);
    if ($query->fetchColumn()) { throw new DomainException('This payout reference is already recorded for the office and method.'); }

    try {
        $pdo->prepare("UPDATE finance_refunds SET status='paid',paid_by=?,paid_on=?,paid_at=NOW(),payout_reference=? WHERE id=?")
            ->execute([user()['id'],$date,$reference,$id]);
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0)===1062) {
            throw new DomainException('This payout reference is already recorded for the office and method.',0,$error);
        }
        throw $error;
    }
    audit($pdo,'finance_refund_paid','finance_refund',$id,['invoice_id'=>$invoiceId,'paid_on'=>$date,
        'method'=>$refund['payment_method'],'reference'=>$reference,'amount'=>$refund['amount']]);
}

function change_finance_refund(PDO $pdo,int $id,string $action,array $input): void
{
    $visible=find_finance_refund($pdo,$id);
    if (!$visible) { throw new DomainException('Refund not found in your Finance scope.'); }
    $actor=(int)user()['id'];
    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,(int)$visible['office_id'],(int)$visible['customer_id']);
        $query=$pdo->prepare('SELECT * FROM finance_refunds WHERE id=? FOR UPDATE');
        $query->execute([$id]);
        $refund=$query->fetch();
        if (!$refund) { throw new DomainException('The refund is unavailable.'); }
        // Retries of the same recorded payout do not create another ledger entry.
        if ($action==='pay' && can_access('finance','create') && finance_refund_display_status($refund)==='paid'
            && $actor===(int)$refund['paid_by'] && $refund['paid_on']===($input['paid_on'] ?? null)
            && is_string($input['payout_reference'] ?? null) && $refund['payout_reference']===trim($input['payout_reference'])) {
            $pdo->commit();
            return;
        }
        if (!in_array($action,finance_refund_actions($refund),true)) {
            throw new DomainException('This action is unavailable for your role or the current refund status.');
        }
        $invoiceId=(int)$refund['invoice_id'];
        if ($action==='pay') {
            record_finance_refund_payout($pdo,$refund,$input);
        } elseif ($action==='reverse') {
            $reason=refund_reason($input['note'] ?? null,'Explain why the payout was voided or recovered.');
            if (($input['confirmed'] ?? '')!=='1') { throw new DomainException('Confirm that the payout was voided or the funds were recovered.'); }
            $pdo->prepare('UPDATE finance_refunds SET reversed_by=?,reversed_on=?,reversed_at=NOW(),reversal_reason=? WHERE id=?')
                ->execute([$actor,date('Y-m-d'),$reason,$id]);
            audit($pdo,'finance_refund_reversed','finance_refund',$id,['invoice_id'=>$invoiceId,'amount'=>$refund['amount'],'reason'=>$reason]);
        } else {
            $reason=refund_reason($input['note'] ?? null,'Enter a decision reason of up to 500 characters.');
            $status=match ($action) {'approve'=>'approved','reject'=>'rejected','withdraw'=>'withdrawn'};
            if ($action==='approve') { require_refund_capacity($pdo,$invoiceId,receivable_money_cents((string)$refund['amount']),$id); }
            $pdo->prepare('UPDATE finance_refunds SET status=?,decided_by=?,decided_at=?,decision_reason=? WHERE id=?')
                ->execute([$status,$actor,date('Y-m-d H:i:s'),$reason,$id]);
            audit($pdo,'finance_refund_'.$status,'finance_refund',$id,['invoice_id'=>$invoiceId,'amount'=>$refund['amount'],'reason'=>$reason]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
