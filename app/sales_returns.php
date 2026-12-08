<?php
declare(strict_types=1);

function sales_return_statuses(): array
{
    return ['requested'=>'Awaiting inspection','inspected'=>'Awaiting approval','posted'=>'Credit note posted',
            'rejected'=>'Rejected','withdrawn'=>'Withdrawn'];
}

function sales_return_quantity(mixed $value): float
{
    if (!is_string($value) || !preg_match('/\A\d{1,11}(?:\.\d{1,3})?\z/',trim($value))) {
        throw new DomainException('Enter quantities with up to three decimal places.');
    }
    return (float)$value;
}

function sales_return_note(mixed $value, string $message): string
{
    if (!is_string($value) || trim($value)==='' || mb_strlen(trim($value))>500) { throw new DomainException($message); }
    return trim($value);
}

function find_returnable_sale(PDO $pdo, int $id): ?array
{
    $args=[$id];
    $sql='SELECT i.id,i.office_id,i.customer_id,i.invoice_date,i.invoice_number,i.net_payable,
                 c.name AS customer,o.name AS office
          FROM sales_invoices i JOIN customers c ON c.id=i.customer_id JOIN offices o ON o.id=i.office_id WHERE i.id=?';
    $sql.=workflow_scope_filter('i.office_id','o.region_id',$args);
    $query=$pdo->prepare($sql);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function returnable_sale_lines(PDO $pdo, int $invoiceId): array
{
    $query=$pdo->prepare("SELECT i.*,p.sku,p.name AS product_name,p.unit,
                                 GREATEST(i.quantity-COALESCE(held.quantity,0),0) AS available
                          FROM sales_invoice_items i JOIN products p ON p.id=i.product_id
                          LEFT JOIN (SELECT l.invoice_item_id,SUM(l.quantity) AS quantity
                                     FROM sales_return_items l JOIN sales_returns r ON r.id=l.return_id
                                     WHERE r.invoice_id=? AND r.status IN ('requested','inspected','posted')
                                     GROUP BY l.invoice_item_id) held ON held.invoice_item_id=i.id
                          WHERE i.invoice_id=? ORDER BY i.id");
    $query->execute([$invoiceId,$invoiceId]);
    return $query->fetchAll();
}

function find_sales_return(PDO $pdo, int $id): ?array
{
    $args=[$id];
    $sql='SELECT r.*,i.office_id,i.customer_id,i.invoice_number,i.invoice_date,c.name AS customer,o.name AS office,
                  maker.name AS requester,qc.name AS inspector,reviewer.name AS approver
          FROM sales_returns r JOIN sales_invoices i ON i.id=r.invoice_id JOIN customers c ON c.id=i.customer_id
          JOIN offices o ON o.id=i.office_id JOIN users maker ON maker.id=r.created_by
          LEFT JOIN users qc ON qc.id=r.inspected_by LEFT JOIN users reviewer ON reviewer.id=r.decided_by
          WHERE r.id=?'.workflow_scope_filter('i.office_id','o.region_id',$args);
    $query=$pdo->prepare($sql);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function sales_return_lines(PDO $pdo, int $id): array
{
    $query=$pdo->prepare('SELECT l.*,i.quantity AS sold,p.sku,p.name AS product_name,p.unit,i.product_id
                         FROM sales_return_items l JOIN sales_invoice_items i ON i.id=l.invoice_item_id
                         JOIN products p ON p.id=i.product_id WHERE l.return_id=? ORDER BY i.product_id');
    $query->execute([$id]);
    return $query->fetchAll();
}

function lock_sales_return_invoice(PDO $pdo, array $invoice): void
{
    // Authorizations and payment allocation serialize on the invoice's office and customer.
    lock_receivable_account($pdo,(int)$invoice['office_id'],(int)$invoice['customer_id']);
    $query=$pdo->prepare('SELECT id FROM sales_invoices WHERE id=? FOR UPDATE');
    $query->execute([(int)($invoice['invoice_id'] ?? $invoice['id'])]);
    if (!$query->fetchColumn()) { throw new DomainException('The original invoice is unavailable.'); }
}

function submit_sales_return(PDO $pdo, array $invoice, array $input): int
{
    $reason=sales_return_note($input['reason'] ?? null,'Enter a return reason of up to 500 characters.');
    $key=$input['request_key'] ?? '';
    $quantities=$input['quantity'] ?? [];
    if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key) || !is_array($quantities)) {
        throw new DomainException('Reload the return form and select the items to return.');
    }
    $invoiceId=(int)$invoice['id'];
    $actor=(int)user()['id'];
    $pdo->beginTransaction();
    try {
        lock_sales_return_invoice($pdo,$invoice);
        $query=$pdo->prepare('SELECT id FROM sales_returns WHERE request_key=? AND invoice_id=? AND created_by=?');
        $query->execute([$key,$invoiceId,$actor]);
        if ($id=$query->fetchColumn()) { $pdo->commit(); return (int)$id; }
        if ($invoice['invoice_date']>date('Y-m-d')) { throw new DomainException('The return requires a posted invoice.'); }
        $lines=array_column(returnable_sale_lines($pdo,$invoiceId),null,'id');
        $returned=[];
        foreach ($quantities as $itemId=>$value) {
            if (!isset($lines[$itemId])) { throw new DomainException('Only original invoice items can be returned.'); }
            $quantity=$value==='' ? 0 : sales_return_quantity($value);
            if ($quantity>(float)$lines[$itemId]['available']) {
                throw new DomainException('The quantity for '.$lines[$itemId]['sku'].' exceeds the remaining returnable quantity.');
            }
            if ($quantity>0) { $returned[$itemId]=number_format($quantity,3,'.',''); }
        }
        if (!$returned) { throw new DomainException('Enter a positive return quantity for at least one item.'); }

        $number='JDP-SR-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(6)));
        $pdo->prepare('INSERT INTO sales_returns(return_number,request_key,invoice_id,created_by,reason) VALUES(?,?,?,?,?)')
            ->execute([$number,$key,$invoiceId,$actor,$reason]);
        $id=(int)$pdo->lastInsertId();
        $query=$pdo->prepare('INSERT INTO sales_return_items (return_id,invoice_item_id,quantity) VALUES(?,?,?)');
        foreach ($returned as $itemId=>$quantity) { $query->execute([$id,$itemId,$quantity]); }
        audit($pdo,'sales_return_requested','sales_return',$id,['invoice_id'=>$invoiceId,'lines'=>count($returned),'reason'=>$reason]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function can_inspect_sales_return(array $return): bool
{
    return $return['status']==='requested' && can_access('quality','approve')
        && (int)$return['created_by']!==(int)user()['id'];
}

function can_approve_sales_return(array $return, bool $reject=false): bool
{
    return ($return['status']==='inspected' || ($reject && $return['status']==='requested'))
        && can_access('sales','approve') && (int)$return['created_by']!==(int)user()['id']
        && (int)$return['inspected_by']!==(int)user()['id'];
}

function return_invoice_credit_limits(PDO $pdo, int $invoiceId): array
{
    // Assign invoice round-off across lines by the cumulative share, so full returns sum exactly to the invoice payable.
    $query=$pdo->prepare("SELECT priced.*,
                         COALESCE(ROUND(net_payable*cumulative_gross/NULLIF(gross,0),2) -
                         ROUND(net_payable*(cumulative_gross-total_amount)/NULLIF(gross,0),2),0) AS credit_cap
                         FROM (SELECT l.*,i.net_payable,
                                      SUM(l.total_amount) OVER () AS gross,
                                      SUM(l.total_amount) OVER (ORDER BY l.id ROWS UNBOUNDED PRECEDING) AS cumulative_gross
                               FROM sales_invoice_items l JOIN sales_invoices i ON i.id=l.invoice_id WHERE l.invoice_id=?) priced");
    $query->execute([$invoiceId]);
    return array_column($query->fetchAll(),null,'id');
}

function prorate_return_credit(PDO $pdo, array $sold, string $remainingBefore, string $quantity): array
{
    $fields=['taxable_amount','cgst_amount','sgst_amount','igst_amount','credit_cap'];
    $expressions=[];
    $args=[];
    foreach ($fields as $field) {
        $expressions[]='ROUND(CAST(? AS DECIMAL(14,2))*(CAST(? AS DECIMAL(14,3))+CAST(? AS DECIMAL(14,3)))/CAST(? AS DECIMAL(14,3)),2)
                       -ROUND(CAST(? AS DECIMAL(14,2))*CAST(? AS DECIMAL(14,3))/CAST(? AS DECIMAL(14,3)),2)';
        array_push($args,$sold[$field],$remainingBefore,$quantity,$sold['quantity'],$sold[$field],$remainingBefore,$sold['quantity']);
    }
    $query=$pdo->prepare('SELECT '.implode(',',$expressions));
    $query->execute($args);
    return $query->fetch(PDO::FETCH_NUM);
}

function post_sales_return(PDO $pdo, array $return, array $items, string $note): void
{
    $invoiceId=(int)$return['invoice_id'];
    $id=(int)$return['id'];
    $office=(int)$return['office_id'];
    $today=date('Y-m-d');
    $prices=return_invoice_credit_limits($pdo,$invoiceId);
    $query=$pdo->prepare("SELECT l.invoice_item_id,SUM(l.quantity) FROM sales_return_items l
                          JOIN sales_returns r ON r.id=l.return_id
                          WHERE r.invoice_id=? AND r.status='posted' GROUP BY l.invoice_item_id");
    $query->execute([$invoiceId]);
    $returned=$query->fetchAll(PDO::FETCH_KEY_PAIR);
    $update=$pdo->prepare('UPDATE sales_return_items SET taxable_credit=?,cgst_credit=?,sgst_credit=?,
                          igst_credit=?,net_credit=? WHERE id=?');
    $restock=$pdo->prepare('INSERT INTO product_stock(product_id,office_id,quantity) VALUES(?,?,?)
                            ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)');
    $total=0;
    foreach ($items as $item) {
        $lineId=$item['invoice_item_id'];
        $price=$prices[$lineId] ?? null;
        $prior=$returned[$lineId] ?? '0.000';
        if (!$price || (float)$price['quantity']<=0 || round((float)$prior+(float)$item['quantity'],3)>(float)$price['quantity']) {
            throw new DomainException('An item exceeds the quantity remaining on the original invoice.');
        }
        $amounts=prorate_return_credit($pdo,$price,(string)$prior,(string)$item['quantity']);
        $total+=receivable_money_cents((string)$amounts[4]);
        $update->execute([...$amounts,$item['id']]);
        if ((float)$item['restock_quantity']>0) {
            $restock->execute([$item['product_id'],$office,$item['restock_quantity']]);
            record_stock_movement($pdo,(int)$item['product_id'],$office,(float)$item['restock_quantity'],0.0,'receipt',
                'sales_return_item',(int)$item['id'],(int)user()['id'],'RETURN-'.$item['id'],$today);
        }
    }
    $creditNote='JDP-CN-'.str_replace('-','',$today).'-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);
    $pdo->prepare("UPDATE sales_returns SET status='posted',decided_by=?,decided_at=NOW(),decision_note=?,
                   credit_note_number=?,posted_on=?,net_credit=? WHERE id=?")
        ->execute([user()['id'],$note,$creditNote,$today,receivable_decimal($total),$id]);
    audit($pdo,'sales_return_posted','sales_return',$id,[
        'invoice_id'=>$invoiceId,'credit_note'=>$creditNote,'net_credit'=>receivable_decimal($total),'reason'=>$note,
    ]);
}

function change_sales_return(PDO $pdo, array $visible, string $action, array $input): void
{
    $actor=(int)user()['id'];
    $id=(int)$visible['id'];
    $note=sales_return_note($input['note'] ?? null,'Enter inspection findings or a decision reason of up to 500 characters.');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
    try {
        lock_sales_return_invoice($pdo,$visible);
        $query=$pdo->prepare('SELECT * FROM sales_returns WHERE id=? FOR UPDATE');
        $query->execute([$id]);
        $return=$query->fetch();
        if (!$return) { throw new DomainException('The return record is unavailable.'); }
        if ($action==='approve' && $return['status']==='posted' && (int)$return['decided_by']===$actor) {
            $pdo->commit();
            return;
        }
        $allowed=match ($action) {
            'inspect'=>can_inspect_sales_return($return),
            'approve'=>can_approve_sales_return($return),
            'reject'=>can_approve_sales_return($return,true),
            'withdraw'=>(int)$return['created_by']===$actor && in_array($return['status'],['requested','inspected'],true),
            default=>false,
        };
        if (!$allowed) { throw new DomainException('This action is unavailable for your role or the current return status.'); }
        if ($action==='inspect') {
            $items=sales_return_lines($pdo,$id);
            $quantities=$input['restock_quantity'] ?? [];
            if (!is_array($quantities) || count($quantities)!==count($items)) {
                throw new DomainException('Enter the saleable quantity for every inspected line.');
            }
            $query=$pdo->prepare('UPDATE sales_return_items SET restock_quantity=? WHERE id=?');
            foreach ($items as $item) {
                $quantity=sales_return_quantity($quantities[$item['id']] ?? null);
                if ($quantity>(float)$item['quantity']) { throw new DomainException('Saleable quantity cannot exceed the returned quantity.'); }
                $query->execute([number_format($quantity,3,'.',''),$item['id']]);
            }
            $pdo->prepare("UPDATE sales_returns SET status='inspected',inspected_by=?,inspected_at=NOW(),inspection_note=? WHERE id=?")
                ->execute([$actor,$note,$id]);
            audit($pdo,'sales_return_inspected','sales_return',$id,['note'=>$note]);
        } elseif ($action==='approve') {
            post_sales_return($pdo,$return+['office_id'=>$visible['office_id']],sales_return_lines($pdo,$id),$note);
        } else {
            $status=$action==='reject' ? 'rejected' : 'withdrawn';
            $pdo->prepare('UPDATE sales_returns SET status=?,decided_by=?,decided_at=NOW(),decision_note=? WHERE id=?')
                ->execute([$status,$actor,$note,$id]);
            audit($pdo,'sales_return_'.$status,'sales_return',$id,['reason'=>$note]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
