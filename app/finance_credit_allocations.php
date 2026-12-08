<?php
declare(strict_types=1);

function find_finance_credit_allocation(PDO $pdo,int $id): ?array
{
    $args=[$id];
    $sql='SELECT a.*,s.invoice_number AS source_number,t.invoice_number AS target_number,
                 s.office_id,s.customer_id,c.customer_code,c.name AS customer,o.name AS office,
                 maker.name AS applied_by_name,reviewer.name AS reversed_by_name
          FROM finance_credit_allocations a JOIN sales_invoices s ON s.id=a.source_invoice_id
          JOIN sales_invoices t ON t.id=a.target_invoice_id JOIN customers c ON c.id=s.customer_id
          JOIN offices o ON o.id=s.office_id JOIN users maker ON maker.id=a.created_by
          LEFT JOIN users reviewer ON reviewer.id=a.reversed_by WHERE a.id=?';
    $sql.=workflow_scope_filter('s.office_id','o.region_id',$args);
    $query=$pdo->prepare($sql);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function available_credit_targets(PDO $pdo,array $source,string $today): array
{
    [$sql,$args]=receivable_ledger_sql($today);
    $query=$pdo->prepare('SELECT * FROM ('.$sql.') balance
                          WHERE balance.customer_id=? AND balance.office_id=? AND balance.id<>?
                            AND balance.outstanding>0 ORDER BY balance.invoice_date,balance.id');
    $query->execute([...$args,$source['customer_id'],$source['office_id'],$source['id']]);
    return $query->fetchAll();
}

function apply_finance_credit(PDO $pdo,int $sourceId,array $input): int
{
    if (!can_access('finance','create')) { throw new DomainException('Your role cannot apply customer credit.'); }
    $targetId=filter_var($input['target_invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $cents=receivable_money_cents($input['amount'] ?? null);
    $key=$input['request_key'] ?? '';
    $notes=$input['notes'] ?? '';
    if (!$targetId || $targetId===$sourceId || $cents<1 || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)
        || !is_string($notes) || mb_strlen(trim($notes))>500) {
        throw new DomainException('Choose another invoice and enter a positive amount and optional note of up to 500 characters.');
    }

    $today=date('Y-m-d');
    $source=find_receivable_invoice($pdo,$sourceId,$today);
    if (!$source) { throw new DomainException('The source invoice is outside your Finance scope.'); }
    $actor=(int)user()['id'];
    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,(int)$source['office_id'],(int)$source['customer_id']);
        $prior=$pdo->prepare('SELECT id,target_invoice_id,amount FROM finance_credit_allocations
                              WHERE request_key=? AND source_invoice_id=? AND created_by=?');
        $prior->execute([$key,$sourceId,$actor]);
        if ($existing=$prior->fetch()) {
            if ((int)$existing['target_invoice_id']!==$targetId || receivable_money_cents((string)$existing['amount'])!==$cents) {
                throw new DomainException('This form already submitted a different allocation. Reload the page to apply more credit.');
            }
            $pdo->commit();
            return (int)$existing['id'];
        }

        $source=find_receivable_invoice($pdo,$sourceId,$today);
        $target=find_receivable_invoice($pdo,$targetId,$today);
        if (!$source || !$target || $target['customer_id']!==$source['customer_id'] || $target['office_id']!==$source['office_id']) {
            throw new DomainException('Choose an open invoice for the same customer and office.');
        }
        if ($cents>available_return_credit_cents($pdo,$source)) {
            throw new DomainException('The amount exceeds the unused credit on the source invoice after open refund requests.');
        }
        if ($cents>receivable_money_cents((string)$target['outstanding'])) {
            throw new DomainException('The amount exceeds the selected invoice’s outstanding balance.');
        }

        $number='JDP-CA-'.str_replace('-','',$today).'-'.strtoupper(bin2hex(random_bytes(6)));
        $amount=receivable_decimal($cents);
        $pdo->prepare('INSERT INTO finance_credit_allocations
                       (allocation_number,request_key,source_invoice_id,target_invoice_id,amount,applied_on,created_by,notes)
                       VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$number,$key,$sourceId,$targetId,$amount,$today,$actor,trim($notes) ?: null]);
        $id=(int)$pdo->lastInsertId();
        audit($pdo,'finance_credit_applied','finance_credit_allocation',$id,[
            'source_invoice_id'=>$sourceId,'target_invoice_id'=>$targetId,'office_id'=>$source['office_id'],'amount'=>$amount,
        ]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function reverse_finance_credit(PDO $pdo,int $id,mixed $reason): void
{
    if (!can_access('finance','approve')) { throw new DomainException('Your role cannot reverse credit allocations.'); }
    if (!is_string($reason) || trim($reason)==='' || mb_strlen(trim($reason))>500) {
        throw new DomainException('Enter a reversal reason of up to 500 characters.');
    }
    $allocation=find_finance_credit_allocation($pdo,$id);
    $actor=(int)user()['id'];
    if (!$allocation || (int)$allocation['created_by']===$actor) {
        throw new DomainException('A different Finance reviewer in scope must reverse the allocation.');
    }
    $pdo->beginTransaction();
    try {
        lock_receivable_account($pdo,(int)$allocation['office_id'],(int)$allocation['customer_id']);
        $query=$pdo->prepare('UPDATE finance_credit_allocations SET reversed_by=?,reversed_on=?,reversed_at=NOW(),reversal_reason=?
                              WHERE id=? AND reversed_on IS NULL');
        $query->execute([$actor,date('Y-m-d'),trim($reason),$id]);
        if (!$query->rowCount()) { throw new DomainException('This credit allocation has already been reversed.'); }
        audit($pdo,'finance_credit_reversed','finance_credit_allocation',$id,[
            'source_invoice_id'=>$allocation['source_invoice_id'],'target_invoice_id'=>$allocation['target_invoice_id'],
            'office_id'=>$allocation['office_id'],'amount'=>$allocation['amount'],'reason'=>trim($reason),
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
