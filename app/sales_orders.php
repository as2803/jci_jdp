<?php
declare(strict_types=1);

function sales_order_for_quotation(PDO $pdo, int $quotationId): ?int
{
    $query=$pdo->prepare('SELECT id FROM sales_order_headers WHERE quotation_id=?');
    $query->execute([$quotationId]);
    $id=$query->fetchColumn();
    return $id ? (int)$id : null;
}

function sales_order_customer(PDO $pdo, int $officeId, int $customerId): array
{
    // Receipts, invoices and order confirmation take office and customer locks in this order.
    $office=$pdo->prepare('SELECT id,state_name FROM offices WHERE id=? LOCK IN SHARE MODE');
    $office->execute([$officeId]);
    $seller=$office->fetch();
    $query=$pdo->prepare('SELECT id,office_id,state_name,active,credit_days FROM customers WHERE id=? FOR UPDATE');
    $query->execute([$customerId]);
    $customer=$query->fetch();
    if (!$seller || !$customer) { throw new DomainException('The order office or customer is unavailable.'); }
    $customer['seller_state']=$seller['state_name'];
    return $customer;
}

function require_order_customer_active(array $customer): void
{
    if (!$customer['active']) { throw new DomainException('The customer must be active before the order can proceed.'); }
}

function check_order_stock(PDO $pdo, int $officeId, array $items): void
{
    if (!$items) { throw new DomainException('The quotation has no order lines.'); }
    usort($items,static fn(array $a,array $b): int => (int)$a['product_id']<=>(int)$b['product_id']);
    $query=$pdo->prepare('SELECT s.quantity FROM products p JOIN product_stock s ON s.product_id=p.id
                          WHERE p.id=? AND p.active=1 AND s.office_id=? FOR UPDATE');
    foreach ($items as $item) {
        if (!gst_rate_within_limit($item['gst_rate'])) {
            throw new DomainException('The quotation has a GST rate outside 0% to '.GST_RATE_MAX.'%. Review it before proceeding.');
        }
        $query->execute([$item['product_id'],$officeId]);
        $quantity=$query->fetchColumn();
        if ($quantity===false || (float)$quantity<(float)$item['quantity']) {
            throw new DomainException('Insufficient active stock for '.$item['sku'].' at the order office.');
        }
    }
}

function sales_order_approval_role(string $amount): string
{
    return match (true) {
        (float)$amount<=200000=>'SALES_MANAGER',
        (float)$amount<=1000000=>'SALES_HEAD',
        default=>'DIRECTOR',
    };
}

function prepare_sales_order(PDO $pdo, int $quotationId, string $deliveryDate): int
{
    $quote=find_sales_quotation($pdo,$quotationId);
    if (!$quote || $quote['status']!=='approved') {
        throw new DomainException('Choose an approved quotation in your Sales scope.');
    }
    $pdo->beginTransaction();
    try {
        $office=(int)$quote['office_id'];
        $customerId=(int)$quote['customer_id'];
        $customer=sales_order_customer($pdo,$office,$customerId);
        if ($existing=sales_order_for_quotation($pdo,$quotationId)) {
            $pdo->commit();
            return $existing;
        }
        $today=date('Y-m-d');
        if ($quote['valid_until']<$today) { throw new DomainException('The approved quotation has expired.'); }
        if (str_contains($deliveryDate,"\0") || !valid_iso_date($deliveryDate) || $deliveryDate<$today) {
            throw new DomainException('Choose a delivery date on or after today.');
        }
        require_order_customer_active($customer);
        $amount=round((float)$quote['total_amount'],0);
        if ($amount>999999999999.99) { throw new DomainException('The order total is too large.'); }
        $pdo->prepare('INSERT INTO sales_order_headers
                        (order_number,quotation_id,office_id,customer_id,created_by,delivery_on,net_payable)
                        VALUES(?,?,?,?,?,?,?)')->execute(['JDP-SO-'.str_replace('-','',$today).'-'.strtoupper(bin2hex(random_bytes(6))),
                            $quotationId,$office,$customerId,(int)user()['id'],$deliveryDate,number_format($amount,2,'.','')]);
        $id=(int)$pdo->lastInsertId();
        audit($pdo,'sales_order_submitted','sales_order',$id,['quotation_id'=>$quotationId,'customer_id'=>$customerId,
            'office_id'=>$office,'delivery_on'=>$deliveryDate,'net_payable'=>$amount]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function sales_order_scope_sql(array &$args): string
{
    if (user()['role_code']==='SALES_HEAD') { return ''; }
    return workflow_scope_filter('s.office_id','o.region_id',$args);
}

function find_sales_order(PDO $pdo, int $id): ?array
{
    $args=[$id];
    $sql='SELECT s.*,q.quotation_number,q.customer_code,q.customer_name,q.subtotal,q.tax_amount,q.total_amount,q.notes,
                 q.valid_until,o.name AS office_name,u.name AS issuer
          FROM sales_order_headers s JOIN sales_quotations q ON q.id=s.quotation_id
          JOIN offices o ON o.id=s.office_id JOIN users u ON u.id=s.created_by WHERE s.id=?';
    $query=$pdo->prepare($sql.sales_order_scope_sql($args));
    $query->execute($args);
    return $query->fetch() ?: null;
}

function can_confirm_sales_order(array $order): bool
{
    return can_access('sales_orders','approve') && (int)$order['created_by']!==(int)user()['id']
        && user()['role_code']===sales_order_approval_role((string)$order['total_amount']);
}

function can_cancel_sales_order(array $order): bool
{
    return (can_access('sales','create') && (int)$order['created_by']===(int)user()['id']) || can_confirm_sales_order($order);
}

function change_sales_order(PDO $pdo, array $visible, string $action, array $input): ?int
{
    $id=(int)$visible['id'];
    $office=(int)$visible['office_id'];
    $customerId=(int)$visible['customer_id'];
    $actor=(int)user()['id'];

    $allowed=match ($action) {
        'confirm'=>can_confirm_sales_order($visible),
        'cancel'=>can_cancel_sales_order($visible),
        'request_qc','dispatch','invoice'=>can_access('sales','create'),
        default=>false,
    };
    if (!$allowed) { throw new DomainException('Your role cannot perform this order action.'); }

    // Dispatch reads current batch balances after taking the stock locks.
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
    try {
        $customer=sales_order_customer($pdo,$office,$customerId);
        $query=$pdo->prepare('SELECT * FROM sales_order_headers WHERE id=? FOR UPDATE');
        $query->execute([$id]);
        $order=$query->fetch();
        if (!$order) { throw new DomainException('The order is unavailable.'); }
        $today=date('Y-m-d');
        $status=$order['status'];
        if ($action==='invoice' && $status==='invoiced') { $pdo->commit(); return (int)$order['invoice_id']; }
        if ($action==='cancel' && $status==='cancelled') { $pdo->commit(); return null; }
        $required=match ($action) {'confirm'=>['pending'],'cancel'=>['pending','confirmed'],'request_qc','dispatch'=>['confirmed'],'invoice'=>['dispatched']};
        if (!in_array($status,$required,true)) { throw new DomainException('The order is no longer at the required stage. Reload it and try again.'); }

        if ($action==='cancel') {
            $reason=$input['reason'] ?? '';
            if (!is_string($reason) || trim($reason)==='' || mb_strlen(trim($reason))>500) {
                throw new DomainException('Enter a cancellation reason of up to 500 characters.');
            }
            $pdo->prepare("UPDATE sales_order_headers SET status='cancelled',cancel_reason=? WHERE id=?")->execute([trim($reason),$id]);
            audit($pdo,'sales_order_cancelled','sales_order',$id,['reason'=>trim($reason),'office_id'=>$office]);
            $pdo->commit();
            return null;
        }

        $quoted=sales_quotation_items($pdo,(int)$order['quotation_id']);
        if ($action==='confirm') {
            if ($visible['valid_until']<$today) { throw new DomainException('The approved quotation has expired.'); }
            require_order_customer_active($customer);
            check_order_stock($pdo,$office,$quoted);
            require_available_sale_credit($pdo,$customerId,(string)$order['net_payable'],$today,document:'order');
            $pdo->prepare("UPDATE sales_order_headers SET status='confirmed',confirmed_by=?,confirmed_on=? WHERE id=?")->execute([$actor,$today,$id]);
            audit($pdo,'sales_order_confirmed','sales_order',$id,['customer_id'=>$customerId,'office_id'=>$office,'net_payable'=>$order['net_payable']]);
            $pdo->commit();
            return null;
        }

        if ($action==='request_qc') {
            request_sales_dispatch_quality($pdo,$order,$quoted,$input['qc_correction'] ?? '');
            $pdo->commit();
            return null;
        }
        if ($action==='dispatch') {
            $vehicle=$input['dispatch_vehicle'] ?? '';
            $date=$input['dispatch_on'] ?? '';
            if (!is_string($vehicle) || trim($vehicle)==='' || mb_strlen(trim($vehicle))>100
                || !is_string($date) || str_contains($date,"\0") || !valid_iso_date($date) || $date<$order['confirmed_on'] || $date>$today) {
                throw new DomainException('Enter a vehicle or carrier reference and a dispatch date between confirmation and today.');
            }
            require_order_customer_active($customer);
            check_order_stock($pdo,$office,$quoted);
            require_available_sale_credit($pdo,$customerId,(string)$order['net_payable'],$today,$id,'order');
            require_sales_dispatch_quality($pdo,$id,$quoted,$date);
            $sellerState=strtoupper(trim((string)$customer['seller_state']));
            $customerState=strtoupper(trim((string)$customer['state_name']));
            $local=$sellerState!=='' && $sellerState===$customerState;
            foreach ($quoted as $line) {
                deduct_sales_stock($pdo,$office,(int)$line['product_id'],(float)$line['quantity'],'sales_order_dispatch',(int)$line['id']);
            }
            $pdo->prepare("UPDATE sales_order_headers SET status='dispatched',dispatched_by=?,dispatched_on=?,
                           dispatch_vehicle=?,intra_state=? WHERE id=?")->execute([$actor,$date,trim($vehicle),(int)$local,$id]);
            audit($pdo,'sales_order_dispatched','sales_order',$id,['office_id'=>$office,'dispatched_on'=>$date,'vehicle'=>trim($vehicle)]);
            $pdo->commit();
            return null;
        }

        // An already dispatched order remains a commitment until its invoice replaces it.
        $items=[];
        $cgst=$sgst=$igst=0.0;
        foreach ($quoted as $line) {
            $tax=(float)$line['tax_amount'];
            $central=$order['intra_state'] ? round($tax/2,2) : 0;
            $state=$order['intra_state'] ? $tax-$central : 0;
            $interstate=$order['intra_state'] ? 0 : $tax;
            $cgst+=$central;
            $sgst+=$state;
            $igst+=$interstate;
            $items[]=['id'=>(int)$line['product_id'],'qty'=>(float)$line['quantity'],'price'=>$line['unit_price'],
                      'rate'=>$line['gst_rate'],'taxable'=>$line['taxable_amount'],'gst'=>$line['tax_amount'],
                      'cgst'=>$central,'sgst'=>$state,'igst'=>$interstate,'total'=>$line['total_amount']];
        }
        $totals=['subtotal'=>(float)$visible['subtotal'],'cgst'=>$cgst,'sgst'=>$sgst,'igst'=>$igst,
                 'grand'=>(float)$visible['total_amount'],'net'=>(float)$order['net_payable']];
        $invoice=post_sales_invoice($pdo,$office,$customer,$today,$items,$totals,$visible['notes'] ?? '',issueStock:false);
        $pdo->prepare("UPDATE sales_order_headers SET status='invoiced',invoice_id=? WHERE id=?")->execute([$invoice['id'],$id]);
        audit($pdo,'sales_order_invoiced','sales_order',$id,['invoice_id'=>$invoice['id'],'office_id'=>$office]);
        $pdo->commit();
        return $invoice['id'];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function deduct_sales_stock(PDO $pdo, int $office, int $product, float $quantity, string $sourceType, int $sourceId): void
{
    $stock=$pdo->prepare('UPDATE product_stock SET quantity=quantity-? WHERE product_id=? AND office_id=? AND quantity>=?');
    $stock->execute([$quantity,$product,$office,$quantity]);
    if ($stock->rowCount()!==1) { throw new DomainException('Stock changed during saving. Review the available quantities and try again.'); }
    record_stock_movement($pdo,$product,$office,0.0,$quantity,'sale',$sourceType,$sourceId,(int)user()['id']);
}

function post_sales_invoice(PDO $pdo, int $office, array $customer, string $date, array $items, array $totals,
                            string $remarks, ?string $requestKey=null, bool $issueStock=true): array
{
    $actor=(int)user()['id'];
    foreach ($items as $item) {
        if (!gst_rate_within_limit($item['rate'])) {
            throw new DomainException('The invoice GST rate must be between 0% and '.GST_RATE_MAX.'%. Check the product or quotation.');
        }
    }
    $invoiceNo='JCI-SI-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
    $dueOn=(new DateTimeImmutable($date))->modify('+'.(int)$customer['credit_days'].' days')->format('Y-m-d');
    $roundOff=round($totals['net']-$totals['grand'],2);
    $query=$pdo->prepare('INSERT INTO sales_invoices(invoice_number,request_key,office_id,customer_id,invoice_date,due_on,
        subtotal,total_cgst,total_sgst,total_igst,grand_total,round_off,net_payable,remarks,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $query->execute([$invoiceNo,$requestKey,$office,$customer['id'],$date,$dueOn,round($totals['subtotal'],2),round($totals['cgst'],2),
        round($totals['sgst'],2),round($totals['igst'],2),$totals['grand'],$roundOff,$totals['net'],$remarks ?: null,$actor]);

    $invoiceId=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO sales_invoice_items(invoice_id,product_id,quantity,unit_price,gst_rate,taxable_amount,
        gst_amount,cgst_amount,sgst_amount,igst_amount,total_amount) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($items as $item) {
        $insert->execute([$invoiceId,$item['id'],$item['qty'],$item['price'],$item['rate'],$item['taxable'],
            $item['gst'],$item['cgst'],$item['sgst'],$item['igst'],$item['total']]);
        if ($issueStock) {
            deduct_sales_stock($pdo,$office,(int)$item['id'],(float)$item['qty'],'sales_invoice_item',(int)$pdo->lastInsertId());
        }
    }
    audit($pdo,'sale_create','sales_invoice',$invoiceId,['invoice'=>$invoiceNo,'items'=>count($items),'net_payable'=>$totals['net']]);
    return ['id'=>$invoiceId,'number'=>$invoiceNo];
}
