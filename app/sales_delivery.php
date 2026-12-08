<?php
declare(strict_types=1);

function sales_delivery_record(PDO $pdo,int $orderId): ?array
{
    $query=$pdo->prepare('SELECT d.delivered_on,d.received_by,d.reference,d.document_mime,d.recorded_at,u.name AS recorder
        FROM sales_order_deliveries d JOIN users u ON u.id=d.recorded_by WHERE d.order_id=?');
    $query->execute([$orderId]);
    return $query->fetch() ?: null;
}

function record_sales_delivery(PDO $pdo,int $orderId,array $input,?array $proof): void
{
    $date=$input['delivered_on'] ?? null;
    $recipient=is_string($input['received_by'] ?? null) ? trim($input['received_by']) : '';
    $reference=is_string($input['reference'] ?? null) ? trim($input['reference']) : '';
    if (!is_string($date) || str_contains($date,"\0") || !valid_iso_date($date) || $date>date('Y-m-d')
        || $recipient==='' || mb_strlen($recipient)>120 || $reference==='' || mb_strlen($reference)>150) {
        throw new DomainException('Enter the delivery date, recipient and proof reference.');
    }
    $attachment=$proof['contents'] ?? null;
    $mime=$proof['mime'] ?? null;
    $checksum=$attachment===null ? null : hash('sha256',$attachment);
    $pdo->beginTransaction();
    try {
        $args=[$orderId];
        $scope=sales_order_scope_sql($args);
        $query=$pdo->prepare('SELECT s.office_id,s.dispatched_on,s.status FROM sales_order_headers s
            JOIN offices o ON o.id=s.office_id WHERE s.id=?'.$scope.' FOR UPDATE');
        $query->execute($args);
        $order=$query->fetch();
        if (!$order || !in_array($order['status'],['dispatched','invoiced'],true) || !$order['dispatched_on']
            || $date<$order['dispatched_on']) {
            throw new DomainException('The delivery date must be on or after dispatch for an order in your scope.');
        }
        $query=$pdo->prepare('SELECT delivered_on,received_by,reference,document_hash FROM sales_order_deliveries WHERE order_id=?');
        $query->execute([$orderId]);
        if ($existing=$query->fetch()) {
            if (array_values($existing)!==[$date,$recipient,$reference,$checksum]) {
                throw new DomainException('Delivery is already recorded for this order.');
            }
            $pdo->commit();
            return;
        }
        $pdo->prepare('INSERT INTO sales_order_deliveries
            (order_id,delivered_on,received_by,reference,document_mime,document,document_hash,recorded_by)
            VALUES(?,?,?,?,?,?,?,?)')->execute([$orderId,$date,$recipient,$reference,$mime,$attachment,$checksum,(int)user()['id']]);
        audit($pdo,'sales_delivery_recorded','sales_order',$orderId,[
            'office_id'=>(int)$order['office_id'],'delivered_on'=>$date,'reference'=>$reference,'proof_attached'=>$proof!==null,
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

function download_sales_delivery_proof(PDO $pdo,int $orderId): never
{
    // The order detail route checks the caller's office scope before calling this.
    $query=$pdo->prepare('SELECT document_mime,document FROM sales_order_deliveries WHERE order_id=?');
    $query->execute([$orderId]);
    $proof=$query->fetch();
    $extensions=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
    $type=$proof['document_mime'] ?? '';
    if (!isset($extensions[$type]) || $proof['document']===null) {
        http_response_code(404);
        exit('Delivery attachment not found.');
    }
    header('Content-Type: '.$type);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="delivery-proof-'.$orderId.'.'.$extensions[$type].'"');
    header('Content-Length: '.strlen($proof['document']));
    echo $proof['document'];
    exit;
}

function render_sales_delivery(array $order,?array $delivery,bool $canRecord): void
{
    if (!$order['dispatched_on']) {
        return;
    }
    ?><div class="card formcard">
        <div class="section"><div><h3>Delivery confirmation</h3>
            <?php if ($delivery): ?>
                <p>Delivered on <?=e($delivery['delivered_on'])?> · Received by <?=e($delivery['received_by'])?></p>
                <p>Proof reference <?=e($delivery['reference'])?> · Recorded by <?=e($delivery['recorder'])?></p>
                <?php if ($delivery['document_mime']): ?><a href="<?=e(url('sales-order?id='.$order['id'].'&download=delivery-proof'))?>">Download proof of delivery</a><?php endif; ?>
            <?php elseif (!$canRecord): ?><p>Awaiting delivery confirmation.</p><?php endif; ?>
        </div></div>
        <?php if (!$delivery && $canRecord): ?>
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label>Delivered on<input type="date" name="delivered_on" min="<?=e($order['dispatched_on'])?>" max="<?=e(date('Y-m-d'))?>" required></label>
                <label>Received by<input name="received_by" maxlength="120" required></label>
                <label>Proof reference<input name="reference" maxlength="150" required></label>
                <label>Proof attachment (PDF, JPG or PNG)<input type="file" name="delivery_proof" accept=".pdf,.jpg,.jpeg,.png"></label>
                <div class="actions wide"><button class="btn" name="action" value="record_delivery">Record delivery</button></div>
            </form>
        <?php endif; ?>
    </div><?php
}
