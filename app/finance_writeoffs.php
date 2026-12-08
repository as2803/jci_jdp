<?php
declare(strict_types=1);

function finance_writeoff_statuses(): array
{
    return ['requested'=>'Awaiting approval','posted'=>'Written off','reversed'=>'Reversed',
            'rejected'=>'Rejected','withdrawn'=>'Withdrawn'];
}

function finance_writeoff_status(array $row): string
{
    return $row['reversed_on']===null ? $row['status'] : 'reversed';
}

function finance_writeoff_scope(array &$args): string
{
    if (user()['role_code']==='FINANCE_HEAD') { return ''; }
    return workflow_scope_filter('i.office_id','o.region_id',$args);
}

function find_writeoff_invoice(PDO $pdo,int $id,string $today): ?array
{
    [$sql,$args]=receivable_ledger_sql($today,false);
    $args[]=$id;
    $scope=finance_writeoff_scope($args);
    $query=$pdo->prepare($sql.' AND i.id=?'.$scope);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function find_finance_writeoff(PDO $pdo,int $id): ?array
{
    $args=[$id];
    $sql='SELECT w.*,i.office_id,i.customer_id,i.invoice_number,c.customer_code,c.name AS customer,o.name AS office,
                 maker.name AS requester,reviewer.name AS reviewer,rev.name AS reverser,authority.name AS approval_role_name
          FROM finance_writeoffs w JOIN sales_invoices i ON i.id=w.invoice_id
          JOIN customers c ON c.id=i.customer_id JOIN offices o ON o.id=i.office_id
          JOIN users maker ON maker.id=w.created_by LEFT JOIN users reviewer ON reviewer.id=w.decided_by
          LEFT JOIN users rev ON rev.id=w.reversed_by LEFT JOIN roles authority ON authority.id=w.approval_role_id
          WHERE w.id=?'.finance_writeoff_scope($args);
    $query=$pdo->prepare($sql);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function pending_finance_writeoff(PDO $pdo,int $invoiceId): ?int
{
    $query=$pdo->prepare("SELECT id FROM finance_writeoffs WHERE invoice_id=? AND status='requested'");
    $query->execute([$invoiceId]);
    $id=$query->fetchColumn();
    return $id ? (int)$id : null;
}

function writeoff_reason(mixed $value,string $message): string
{
    if (!is_string($value) || trim($value)==='' || mb_strlen(trim($value))>500) { throw new DomainException($message); }
    return trim($value);
}

function request_finance_writeoff(PDO $pdo,int $invoiceId,array $input): int
{
    if (!can_access('writeoffs','create')) { throw new DomainException('Your role cannot request write-offs.'); }
    $amount=receivable_money_cents($input['amount'] ?? null);
    $key=$input['request_key'] ?? '';
    $reason=writeoff_reason($input['reason'] ?? null,'Enter a write-off reason and recovery details of up to 500 characters.');
    if ($amount<1 || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter a positive write-off amount and reload the form if needed.');
    }
    $today=date('Y-m-d');
    $invoice=find_writeoff_invoice($pdo,$invoiceId,$today);
    if (!$invoice) { throw new DomainException('Invoice not found in your write-off scope.'); }
    $actor=(int)user()['id'];

    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,(int)$invoice['office_id'],(int)$invoice['customer_id']);
        $query=$pdo->prepare('SELECT id,amount FROM finance_writeoffs WHERE request_key=? AND invoice_id=? AND created_by=?');
        $query->execute([$key,$invoiceId,$actor]);
        if ($prior=$query->fetch()) {
            if (receivable_money_cents((string)$prior['amount'])!==$amount) {
                throw new DomainException('This form already submitted a different write-off. Reload the page to make a new request.');
            }
            $pdo->commit();
            return (int)$prior['id'];
        }
        if (pending_finance_writeoff($pdo,$invoiceId)) { throw new DomainException('An open write-off request already exists for this invoice.'); }
        $invoice=find_writeoff_invoice($pdo,$invoiceId,$today);
        if (!$invoice || $amount>receivable_money_cents((string)$invoice['outstanding'])) {
            throw new DomainException('The amount exceeds the invoice’s outstanding balance.');
        }

        // Include earlier write-offs to keep split requests within the approval authority.
        $basis=receivable_money_cents((string)$invoice['posted_writeoff'])+$amount;
        $role=finance_approval_authority($pdo,$basis,'writeoff');
        $number='JDP-WO-'.str_replace('-','',$today).'-'.strtoupper(bin2hex(random_bytes(6)));
        $pdo->prepare('INSERT INTO finance_writeoffs
                       (writeoff_number,request_key,invoice_id,amount,approval_basis,approval_role_id,request_reason,created_by)
                       VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$number,$key,$invoiceId,receivable_decimal($amount),receivable_decimal($basis),$role['id'],$reason,$actor]);
        $id=(int)$pdo->lastInsertId();
        audit($pdo,'finance_writeoff_requested','finance_writeoff',$id,[
            'invoice_id'=>$invoiceId,'office_id'=>$invoice['office_id'],'amount'=>receivable_decimal($amount),
            'approval_basis'=>receivable_decimal($basis),'approval_role'=>$role['code'],'reason'=>$reason,
        ]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function finance_writeoff_actions(array $row): array
{
    $status=finance_writeoff_status($row);
    $actor=(int)user()['id'];
    $owner=$actor===(int)$row['created_by'];
    $review=!$owner && can_access('writeoffs','approve') && (int)user()['role_id']===(int)$row['approval_role_id'];
    if ($status==='requested' && $review) { return ['approve','reject']; }
    if ($status==='requested' && $owner && can_access('writeoffs','create')) { return ['withdraw']; }
    if ($status==='posted' && $review) { return ['reverse']; }
    return [];
}

function change_finance_writeoff(PDO $pdo,int $id,string $action,mixed $note): void
{
    $reason=writeoff_reason($note,'Enter a decision reason of up to 500 characters.');
    $visible=find_finance_writeoff($pdo,$id);
    if (!$visible) { throw new DomainException('Write-off not found in your scope.'); }
    $actor=(int)user()['id'];
    $today=date('Y-m-d');

    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,(int)$visible['office_id'],(int)$visible['customer_id']);
        $query=$pdo->prepare('SELECT * FROM finance_writeoffs WHERE id=? FOR UPDATE');
        $query->execute([$id]);
        $row=$query->fetch();
        if ($row && $action==='approve' && finance_writeoff_status($row)==='posted'
            && (int)$row['decided_by']===$actor && can_access('writeoffs','approve')) {
            $pdo->commit();
            return;
        }
        if (!$row || !in_array($action,finance_writeoff_actions($row),true)) {
            throw new DomainException('This action is unavailable for your role or the current write-off status.');
        }
        if ($action==='reverse') {
            $pdo->prepare('UPDATE finance_writeoffs SET reversed_by=?,reversed_on=?,reversed_at=NOW(),reversal_reason=? WHERE id=?')
                ->execute([$actor,$today,$reason,$id]);
            $event='reversed';
        } else {
            if ($action==='approve') {
                $invoice=find_writeoff_invoice($pdo,(int)$row['invoice_id'],$today);
                if (!$invoice || receivable_money_cents((string)$row['amount'])>receivable_money_cents((string)$invoice['outstanding'])) {
                    throw new DomainException('The outstanding balance has changed. Reject or withdraw this request and submit the current amount.');
                }
            }
            $event=match ($action) {'approve'=>'posted','reject'=>'rejected','withdraw'=>'withdrawn'};
            $pdo->prepare('UPDATE finance_writeoffs SET status=?,decided_by=?,decided_at=NOW(),decision_reason=?,posted_on=? WHERE id=?')
                ->execute([$event,$actor,$reason,$action==='approve' ? $today : null,$id]);
        }
        audit($pdo,'finance_writeoff_'.$event,'finance_writeoff',$id,[
            'invoice_id'=>$row['invoice_id'],'amount'=>$row['amount'],'reason'=>$reason,
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
