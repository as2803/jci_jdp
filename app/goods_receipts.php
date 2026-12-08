<?php
declare(strict_types=1);

function goods_receipt_order_items(PDO $pdo, int $poId): array
{
    $query = $pdo->prepare(
        'SELECT i.id, i.quantity, p.name, p.sku, p.unit,
                COALESCE(SUM(r.quantity_accepted), 0) AS accepted,
                COALESCE(SUM(r.quantity_pending), 0) AS pending
         FROM purchase_order_items i
         JOIN products p ON p.id = i.product_id
         LEFT JOIN goods_receipt_items r ON r.purchase_order_item_id = i.id
         WHERE i.purchase_order_id = ?
         GROUP BY i.id, i.quantity, p.name, p.sku, p.unit, i.line_number
         ORDER BY i.line_number'
    );
    $query->execute([$poId]);
    return $query->fetchAll();
}

function record_goods_receipt(PDO $pdo, array $po, string $date, string $note, array $quantities, array $batches, string $requestKey, array $selectedBins = []): int
{
    $poId = (int)$po['id'];
    $userId = (int)user()['id'];
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT office_id FROM purchase_orders WHERE id = ? AND status = 'released' FOR UPDATE");
        $lock->execute([$poId]);
        $officeId = $lock->fetchColumn();
        if (!$officeId || !inventory_office_visible($pdo,(int)$officeId)) {
            throw new DomainException('The purchase order is no longer open for receipt.');
        }
        $existing = $pdo->prepare('SELECT id FROM goods_receipts WHERE request_key = ? AND purchase_order_id = ? AND created_by = ?');
        $existing->execute([$requestKey, $poId, $userId]);
        if ($receiptId = $existing->fetchColumn()) {
            $pdo->commit();
            return (int)$receiptId;
        }
        $bins = inventory_bins_for_office($pdo,(int)$officeId);
        $lines = [];
        foreach (goods_receipt_order_items($pdo, $poId) as $item) {
            $id = (int)$item['id'];
            $raw = $quantities[$id] ?? '0';
            if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 99999999999.999) {
                throw new DomainException('Receipt quantities must be non-negative numbers.');
            }
            $quantity = round((float)$raw, 3);
            if ($quantity === 0.0) {
                continue;
            }
            $remaining = round((float)$item['quantity'] - (float)$item['accepted'] - (float)$item['pending'], 3);
            if ($quantity > $remaining) {
                throw new DomainException('A receipt cannot exceed the ordered quantity remaining after accepted and held stock.');
            }
            $batch = $batches[$id] ?? '';
            if (!is_string($batch) || !preg_match('~\A[A-Za-z0-9][A-Za-z0-9._/-]{0,79}\z~', trim($batch))) {
                throw new DomainException('Enter a valid supplier batch number for each received line.');
            }
            $selected = $selectedBins[$id] ?? '';
            $binId = $selected === '' ? null : filter_var($selected,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (($bins && $binId===null) || ($binId!==null && (!$binId || !isset($bins[$binId])))) {
                throw new DomainException('Select a destination bin in the purchase order office for each received line.');
            }
            $lines[] = [$id, $quantity, trim($batch), $binId];
        }
        if (!$lines) {
            throw new DomainException('Enter a received quantity for at least one purchase order line.');
        }

        $pdo->prepare('INSERT INTO goods_receipts(receipt_number,purchase_order_id,received_on,delivery_note,created_by,request_key) VALUES(?,?,?,?,?,?)')
            ->execute(['TMP-'.bin2hex(random_bytes(8)), $poId, $date, $note ?: null, $userId, $requestKey]);
        $receiptId = (int)$pdo->lastInsertId();
        $receiptNo = 'JDP-GRN-'.date('Ymd').'-'.str_pad((string)$receiptId, 5, '0', STR_PAD_LEFT);
        $pdo->prepare('UPDATE goods_receipts SET receipt_number = ? WHERE id = ?')->execute([$receiptNo, $receiptId]);
        $insert = $pdo->prepare('INSERT INTO goods_receipt_items(goods_receipt_id,purchase_order_item_id,quantity_pending,batch_number,inventory_bin_id) VALUES(?,?,?,?,?)');
        foreach ($lines as [$id, $quantity, $batch, $binId]) {
            $insert->execute([$receiptId, $id, $quantity, $batch, $binId]);
        }
        $pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment) VALUES(?,?,'goods_received',?)")
            ->execute([$poId, $userId, 'GRN '.$receiptNo.' recorded for quality inspection']);
        audit($pdo, 'goods_receipt', 'goods_receipt', $receiptId, ['receipt_number'=>$receiptNo, 'purchase_order_id'=>$poId]);
        $pdo->commit();
        return $receiptId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function read_inspection_photos(?array $upload): array
{
    if ($upload === null) {
        return [];
    }
    $errors = $upload['error'] ?? null;
    $paths = $upload['tmp_name'] ?? null;
    if (!is_array($errors) || !is_array($paths) || count($errors) > 3) {
        throw new DomainException('Attach up to three inspection photos.');
    }

    $photos = [];
    $maxBytes = 4 * 1024 * 1024;
    $detector = new finfo(FILEINFO_MIME_TYPE);
    foreach ($errors as $index => $error) {
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $path = $paths[$index] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new DomainException('An inspection photo could not be uploaded. Choose a JPG or PNG file up to 4 MB.');
        }
        $contents = file_get_contents($path, false, null, 0, $maxBytes + 1);
        if ($contents === false || strlen($contents) > $maxBytes) {
            throw new DomainException('Each inspection photo must be 4 MB or smaller.');
        }
        $mime = $detector->buffer($contents);
        $dimensions = @getimagesizefromstring($contents);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true) || !$dimensions || $dimensions['mime'] !== $mime
            || $dimensions[0] <= 0 || $dimensions[1] <= 0 || $dimensions[0] * $dimensions[1] > 25000000) {
            throw new DomainException('Choose a JPG or PNG photo with up to 25 megapixels.');
        }
        $photos[] = ['mime'=>$mime, 'contents'=>$contents];
    }
    return $photos;
}

function serve_inspection_photo(PDO $pdo, int $receiptId, int $photoId): never
{
    $query = $pdo->prepare(
        'SELECT f.mime_type, f.contents FROM goods_receipt_inspection_photos f
         JOIN goods_receipt_inspections q ON q.id = f.inspection_id
         JOIN goods_receipt_items i ON i.id = q.goods_receipt_item_id
         WHERE f.id = ? AND i.goods_receipt_id = ?'
    );
    $query->execute([$photoId, $receiptId]);
    $photo = $query->fetch();
    if (!$photo) {
        http_response_code(404);
        exit('Inspection photo not found.');
    }

    $extension = $photo['mime_type'] === 'image/jpeg' ? 'jpg' : 'png';
    header('Content-Type: '.$photo['mime_type']);
    header('Content-Disposition: inline; filename="inspection-photo-'.$photoId.'.'.$extension.'"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store');
    header('Content-Length: '.strlen($photo['contents']));
    echo $photo['contents'];
    exit;
}

function inspect_goods_receipt_line(PDO $pdo, int $receiptId, int $lineId, array $inspection, array $photos = []): void
{
    $userId = (int)user()['id'];
    [$office, $region] = scope();
    $pdo->beginTransaction();
    try {
        $sql = "SELECT i.quantity_pending, i.batch_number, i.inventory_bin_id, g.created_by, g.received_on, p.office_id, p.vendor_id, oi.product_id
                FROM goods_receipt_items i
                JOIN goods_receipts g ON g.id = i.goods_receipt_id
                JOIN purchase_order_items oi ON oi.id = i.purchase_order_item_id
                JOIN purchase_orders p ON p.id = g.purchase_order_id
                JOIN offices o ON o.id = p.office_id
                WHERE g.id = ? AND i.id = ? AND p.status = 'released'";
        $args = [$receiptId, $lineId];
        if ($office !== null) {
            $sql .= ' AND p.office_id = ?';
            $args[] = $office;
        } elseif ($region !== null) {
            $sql .= ' AND (p.office_id = ? OR o.region_id = ?)';
            array_push($args, $region, $region);
        }
        $query = $pdo->prepare($sql.' FOR UPDATE');
        $query->execute($args);
        $line = $query->fetch();
        if (!$line || (float)$line['quantity_pending'] <= 0 || (int)$line['created_by'] === $userId) {
            throw new DomainException('This batch must be awaiting inspection in your office scope and recorded by another user.');
        }
        if ($inspection['date'] < $line['received_on']) {
            throw new DomainException('The inspection date cannot precede the receipt date.');
        }

        if ($inspection['defect_type'] !== '') {
            // Serialize repeat-defect checks for this vendor before the first consistent read.
            $vendor = $pdo->prepare('SELECT id FROM vendors WHERE id = ? FOR UPDATE');
            $vendor->execute([(int)$line['vendor_id']]);
        }
        $history = $pdo->prepare('SELECT decision, inspected_on FROM goods_receipt_inspections WHERE goods_receipt_item_id = ? ORDER BY id DESC LIMIT 1');
        $history->execute([$lineId]);
        $previous = $history->fetch();
        $decision = $inspection['decision'];
        if ($previous && ($decision === 'conditional' || $inspection['date'] < $previous['inspected_on'])) {
            throw new DomainException('This batch is already held. Record a final decision dated on or after the conditional inspection.');
        }

        $quantity = (float)$line['quantity_pending'];
        if ($decision === 'accepted') {
            $pdo->prepare('INSERT INTO product_stock(product_id,office_id,quantity) VALUES(?,?,?) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)')
                ->execute([(int)$line['product_id'], (int)$line['office_id'], $quantity]);
            record_stock_movement($pdo, (int)$line['product_id'], (int)$line['office_id'], $quantity, 0,
                'receipt', 'goods_receipt_line', $lineId, $userId, $line['batch_number'], $line['received_on'],
                $line['inventory_bin_id'] === null ? null : (int)$line['inventory_bin_id']);
        }
        if ($decision !== 'conditional') {
            $pdo->prepare('UPDATE goods_receipt_items SET quantity_pending=0, quantity_accepted=?, quantity_rejected=?, rejection_reason=? WHERE id=?')
                ->execute([$decision === 'accepted' ? $quantity : 0, $decision === 'rejected' ? $quantity : 0,
                    $decision === 'rejected' ? $inspection['comments'] : null, $lineId]);
        }
        $pdo->prepare('INSERT INTO goods_receipt_inspections(goods_receipt_item_id, inspected_on, inspected_by, decision, quantity, defect_type, severity, comments) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$lineId, $inspection['date'], $userId, $decision, $quantity,
                $inspection['defect_type'] ?: null, $inspection['severity'] ?: null, $inspection['comments'] ?: null]);
        $inspectionId = (int)$pdo->lastInsertId();
        if ($photos) {
            $insert = $pdo->prepare('INSERT INTO goods_receipt_inspection_photos(inspection_id,mime_type,contents) VALUES(?,?,?)');
            $insert->bindValue(1, $inspectionId, PDO::PARAM_INT);
            foreach ($photos as $photo) {
                $insert->bindValue(2, $photo['mime']);
                $insert->bindValue(3, $photo['contents'], PDO::PARAM_LOB);
                $insert->execute();
            }
        }
        if ($inspection['defect_type'] !== '') {
            open_recurring_capa($pdo, $line, $lineId, $inspectionId, $inspection['defect_type']);
        }
        audit($pdo, 'quality_inspection', 'goods_receipt', $receiptId, [
            'line_id'=>$lineId, 'inspection_id'=>$inspectionId, 'decision'=>$decision, 'quantity'=>$quantity, 'photo_count'=>count($photos)
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function handle_goods_receipt_routes(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path, ['goods-receipts','goods-receipt'], true)) {
        return;
    }
    auth();
    $canReceive = can_access('procurement') && can_access('procurement', 'create');
    $canInspect = can_access('quality') && can_access('quality', 'approve');
    if (!can_access('procurement') && !can_access('quality')) {
        http_response_code(403);
        exit('Goods receipt access is required.');
    }

    $receiptId = (int)($_GET['id'] ?? 0);
    if ($method === 'POST') {
        verify_csrf();
        if ($path === 'goods-receipt') {
            require_access('quality', 'approve');
            require_access('quality');
            $receiptId = (int)($_POST['receipt_id'] ?? 0);
            $lineId = (int)($_POST['line_id'] ?? 0);
            $date = (string)($_POST['inspected_on'] ?? '');
            $decision = (string)($_POST['decision'] ?? '');
            $defect = trim((string)($_POST['defect_type'] ?? ''));
            $severity = (string)($_POST['severity'] ?? '');
            $comments = trim((string)($_POST['comments'] ?? ''));
            $target = 'goods-receipt?id='.$receiptId;
            if (!in_array($decision, ['accepted','rejected','conditional'], true)
                || str_contains($date, "\0") || !valid_iso_date($date) || $date > date('Y-m-d')
                || mb_strlen($defect) > 100 || mb_strlen($comments) > 500
                || !in_array($severity, ['', 'minor', 'major', 'critical'], true)
                || (($decision !== 'accepted' || $defect !== '' || $severity !== '') && ($defect === '' || $severity === '' || $comments === ''))) {
                flash('Enter a valid inspection date and decision. Defects, rejections and holds require a defect type, severity and comments.', 'error');
                go($target);
            }
            try {
                workflow_check_approval_role($pdo,'quality_inspection');
                $photos = read_inspection_photos($_FILES['defect_photos'] ?? null);
                inspect_goods_receipt_line($pdo, $receiptId, $lineId, [
                    'date'=>$date, 'decision'=>$decision, 'defect_type'=>$defect, 'severity'=>$severity, 'comments'=>$comments
                ], $photos);
                flash(match ($decision) {
                    'accepted'=>'Batch accepted and released to stock.',
                    'rejected'=>'Batch rejected and excluded from stock.',
                    'conditional'=>'Conditional acceptance recorded. The batch remains on hold pending a final decision.'
                });
            } catch (DomainException $error) {
                flash($error->getMessage(), 'error');
            } catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The inspection could not be saved. No stock was changed.', 'error');
            }
            go($target);
        }

        require_access('procurement', 'create');
        require_access('procurement');
        $poId = (int)($_POST['po_id'] ?? 0);
        $po = procurement_visible_po($pdo, $poId);
        $date = (string)($_POST['received_on'] ?? '');
        $note = trim((string)($_POST['delivery_note'] ?? ''));
        $quantities = $_POST['received'] ?? [];
        $batches = $_POST['batch_number'] ?? [];
        $bins = $_POST['inventory_bin_id'] ?? [];
        $requestKey = $_POST['request_key'] ?? '';
        if (!$po || $po['status'] !== 'released' || str_contains($date, "\0") || !valid_iso_date($date) || $date > date('Y-m-d')
            || mb_strlen($note) > 100 || !is_array($quantities) || !is_array($batches) || !is_array($bins)
            || !is_string($requestKey) || !preg_match('/\A[a-f0-9]{64}\z/', $requestKey)) {
            flash('Choose a released purchase order and enter a valid receipt date and delivery note.', 'error');
            go('goods-receipt?po_id='.$poId);
        }
        try {
            $receiptId = record_goods_receipt($pdo, $po, $date, $note, $quantities, $batches, $requestKey, $bins);
            flash('Goods receipt saved. Received batches are on hold for quality inspection.');
            go('goods-receipt?id='.$receiptId);
        } catch (DomainException $error) {
            flash($error->getMessage(), 'error');
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('Goods receipt could not be saved.', 'error');
        }
        go('goods-receipt?po_id='.$poId);
    }

    [$office, $region] = scope();
    $scopeSql = '';
    $scopeArgs = [];
    if ($office !== null) {
        $scopeSql = ' AND p.office_id = ?';
        $scopeArgs[] = $office;
    } elseif ($region !== null) {
        $scopeSql = ' AND (p.office_id = ? OR o.region_id = ?)';
        $scopeArgs = [$region, $region];
    }

    if ($path === 'goods-receipt' && isset($_GET['id'])) {
        $query = $pdo->prepare(
            'SELECT g.*, p.po_number, v.name AS vendor_name, o.name AS office_name, u.name AS receiver
             FROM goods_receipts g JOIN purchase_orders p ON p.id = g.purchase_order_id
             JOIN vendors v ON v.id = p.vendor_id JOIN offices o ON o.id = p.office_id
             JOIN users u ON u.id = g.created_by WHERE g.id = ?'.$scopeSql
        );
        $query->execute([$receiptId, ...$scopeArgs]);
        $receipt = $query->fetch();
        if (isset($_GET['photo'])) {
            $photoId = filter_var($_GET['photo'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$receipt || !$photoId) {
                http_response_code(404);
                exit('Inspection photo not found.');
            }
            serve_inspection_photo($pdo, $receiptId, $photoId);
        }
        if (!$receipt) {
            flash('Goods receipt was not found in your office scope.', 'error');
            go('goods-receipts');
        }
        $query = $pdo->prepare(
            'SELECT i.*, oi.quantity AS ordered, pr.sku, pr.name, pr.unit, b.code AS bin_code, w.code AS warehouse_code FROM goods_receipt_items i
             JOIN purchase_order_items oi ON oi.id = i.purchase_order_item_id
             JOIN products pr ON pr.id = oi.product_id
             LEFT JOIN inventory_bins b ON b.id = i.inventory_bin_id
             LEFT JOIN inventory_warehouses w ON w.id = b.warehouse_id
             WHERE i.goods_receipt_id = ? ORDER BY oi.line_number'
        );
        $query->execute([$receiptId]);
        $lines = $query->fetchAll();
        $query = $pdo->prepare(
            'SELECT q.*, i.batch_number, pr.sku, u.name AS inspector FROM goods_receipt_inspections q
             JOIN goods_receipt_items i ON i.id = q.goods_receipt_item_id
             JOIN purchase_order_items oi ON oi.id = i.purchase_order_item_id
             JOIN products pr ON pr.id = oi.product_id JOIN users u ON u.id = q.inspected_by
             WHERE i.goods_receipt_id = ? ORDER BY q.id'
        );
        $query->execute([$receiptId]);
        $history = $query->fetchAll();
        $query = $pdo->prepare(
            'SELECT f.id, f.inspection_id FROM goods_receipt_inspection_photos f
             JOIN goods_receipt_inspections q ON q.id = f.inspection_id
             JOIN goods_receipt_items i ON i.id = q.goods_receipt_item_id
             WHERE i.goods_receipt_id = ? ORDER BY f.id'
        );
        $query->execute([$receiptId]);
        $photosByInspection = [];
        foreach ($query->fetchAll() as $photo) {
            $photosByInspection[(int)$photo['inspection_id']][] = (int)$photo['id'];
        }
        $canInspect = $canInspect && (int)$receipt['created_by'] !== (int)user()['id'];
        show_goods_receipt($receipt, $lines, $history, $photosByInspection, $canInspect);
        exit;
    }

    if ($path === 'goods-receipt') {
        require_access('procurement', 'create');
        require_access('procurement');
        $po = procurement_visible_po($pdo, (int)($_GET['po_id'] ?? 0));
        if (!$po || $po['status'] !== 'released') {
            flash('Goods receipts can only be entered against a released purchase order.', 'error');
            go('goods-receipts');
        }
        show_goods_receipt_form($po, goods_receipt_order_items($pdo, (int)$po['id']), inventory_bins_for_office($pdo,(int)$po['office_id']));
        exit;
    }

    $openOrders = [];
    if ($canReceive) {
        $query = $pdo->prepare(
            "SELECT p.id, p.po_number, p.order_date, v.name AS vendor_name, o.name AS office_name
             FROM purchase_orders p JOIN vendors v ON v.id = p.vendor_id JOIN offices o ON o.id = p.office_id
             WHERE p.status = 'released'".$scopeSql.
            ' AND EXISTS (SELECT 1 FROM purchase_order_items oi WHERE oi.purchase_order_id = p.id
                          AND (SELECT COALESCE(SUM(i.quantity_accepted + i.quantity_pending), 0)
                               FROM goods_receipt_items i WHERE i.purchase_order_item_id = oi.id) < oi.quantity)
              ORDER BY p.order_date DESC, p.id DESC LIMIT 200'
        );
        $query->execute($scopeArgs);
        $openOrders = $query->fetchAll();
    }
    $query = $pdo->prepare(
        'SELECT g.id, g.receipt_number, g.received_on, p.po_number, v.name AS vendor_name, o.name AS office_name, u.name AS receiver,
                COALESCE(SUM(i.quantity_pending), 0) AS held, COALESCE(SUM(i.quantity_accepted), 0) AS accepted,
                COALESCE(SUM(i.quantity_rejected), 0) AS rejected
         FROM goods_receipts g JOIN purchase_orders p ON p.id = g.purchase_order_id
         JOIN vendors v ON v.id = p.vendor_id JOIN offices o ON o.id = p.office_id
         JOIN users u ON u.id = g.created_by
         LEFT JOIN goods_receipt_items i ON i.goods_receipt_id = g.id WHERE 1=1'.$scopeSql.
        ' GROUP BY g.id, g.receipt_number, g.received_on, p.po_number, v.name, o.name, u.name
          ORDER BY (SUM(i.quantity_pending) > 0) DESC, g.id DESC LIMIT 200'
    );
    $query->execute($scopeArgs);
    show_goods_receipts($openOrders, $query->fetchAll(), $canReceive);
    exit;
}

function show_goods_receipts(array $openOrders, array $receipts, bool $canReceive): void
{
    layout('Goods receipts', function () use ($openOrders, $receipts, $canReceive) {
        ?>
        <div class="procurement-shortcuts"><a href="<?=e(url('inventory-quality'))?>">Direct receipt and outgoing inspections</a></div>
        <div class="procurement-shortcuts"><a href="<?=e(url('quality-reports'))?>">Incoming quality reports</a></div>
        <?php if ($canReceive): ?>
            <div class="procurement-shortcuts">
                <a href="<?=e(url('purchase-orders'))?>">Purchase orders</a>
                <?php if (can_access('inventory')): ?><a href="<?=e(url('inventory'))?>">Inventory</a><?php endif; ?>
            </div>
            <div class="card">
                <div class="section"><h3>Released purchase orders with quantities due</h3></div>
                <?php if (!$openOrders): ?>
                    <p class="notice">No orders are available for receipt in your office scope.</p>
                <?php else: ?>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>PO</th><th>SUPPLIER</th><th>OFFICE</th><th>ORDER DATE</th><th>ACTION</th></tr></thead>
                            <tbody>
                                <?php foreach ($openOrders as $order): ?>
                                    <tr>
                                        <td><?=e($order['po_number'])?></td><td><?=e($order['vendor_name'])?></td>
                                        <td><?=e($order['office_name'])?></td><td><?=e($order['order_date'])?></td>
                                        <td><a class="btn btn-light" href="<?=e(url('goods-receipt?po_id='.$order['id']))?>">Record receipt</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="section"><div><h3>Goods receipt register</h3><p>Receipts with stock on hold appear first.</p></div></div>
            <div class="scroll">
                <table>
                    <thead><tr><th>GRN</th><th>PO</th><th>SUPPLIER</th><th>OFFICE</th><th>DATE</th><th>ON HOLD</th><th>ACCEPTED</th><th>REJECTED</th><th>RECORDED BY</th></tr></thead>
                    <tbody>
                        <?php if (!$receipts): ?><tr><td colspan="9">No goods receipts recorded yet.</td></tr><?php endif; ?>
                        <?php foreach ($receipts as $receipt): ?>
                            <tr>
                                <td><a href="<?=e(url('goods-receipt?id='.$receipt['id']))?>"><?=e($receipt['receipt_number'])?></a></td>
                                <td><?=e($receipt['po_number'])?></td><td><?=e($receipt['vendor_name'])?></td>
                                <td><?=e($receipt['office_name'])?></td><td><?=e($receipt['received_on'])?></td>
                                <td><?=e($receipt['held'])?></td><td><?=e($receipt['accepted'])?></td><td><?=e($receipt['rejected'])?></td><td><?=e($receipt['receiver'])?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    });
}

function show_goods_receipt_form(array $po, array $items, array $bins = []): void
{
    layout('Record goods receipt', function () use ($po, $items, $bins) {
        ?>
        <div class="hero"><h2><?=e($po['po_number'])?></h2><p><?=e($po['vendor_name'])?> · <?=e($po['office_name'])?></p></div>
        <div class="card formcard">
            <form method="post" action="<?=e(url('goods-receipts'))?>">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="po_id" value="<?=e($po['id'])?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Receipt date<input type="date" name="received_on" max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
                <label>Delivery note<input name="delivery_note" maxlength="100"></label>
                <div class="scroll wide">
                    <table>
                        <thead><tr><th>ITEM</th><th>ORDERED</th><th>ACCEPTED</th><th>ON HOLD</th><th>REMAINING</th><th>RECEIVED NOW</th><th>BATCH NUMBER</th><?php if ($bins): ?><th>DESTINATION BIN</th><?php endif; ?></tr></thead>
                        <tbody>
                            <?php foreach ($items as $item):
                                $remaining = max(0, (float)$item['quantity'] - (float)$item['accepted'] - (float)$item['pending']);
                                $maximum = number_format($remaining, 3, '.', '');
                                ?>
                                <tr>
                                    <td><?=e($item['sku'].' · '.$item['name'].' ('.$item['unit'].')')?></td>
                                    <td><?=e($item['quantity'])?></td><td><?=e($item['accepted'])?></td><td><?=e($item['pending'])?></td><td><?=e($maximum)?></td>
                                    <td><input type="number" name="received[<?=e($item['id'])?>]" min="0" max="<?=e($maximum)?>" step="0.001" value="0" aria-label="<?=e('Received quantity for '.$item['sku'])?>"></td>
                                    <td><input name="batch_number[<?=e($item['id'])?>]" maxlength="80" aria-label="<?=e('Batch number for '.$item['sku'])?>"></td>
                                    <?php if ($bins): ?><td><select name="inventory_bin_id[<?=e($item['id'])?>]" aria-label="<?=e('Destination bin for '.$item['sku'])?>">
                                        <option value="">Select bin</option>
                                        <?php foreach ($bins as $bin): ?>
                                            <option value="<?=(int)$bin['id']?>"><?=e($bin['warehouse_code'].' / '.$bin['code'].' '.$bin['name'])?></option>
                                        <?php endforeach; ?>
                                    </select></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="notice wide">Received quantities remain on hold until quality inspection. Record separate receipts when an item arrives in multiple supplier batches.</p>
                <div class="actions wide"><button class="btn">Save receipt for inspection</button></div>
            </form>
        </div>
        <?php
    }, ['goods-receipts', 'Goods receipts']);
}

function show_goods_receipt(array $receipt, array $lines, array $history, array $photosByInspection, bool $canInspect): void
{
    $conditional = [];
    foreach ($history as $entry) {
        if ($entry['decision'] === 'conditional') {
            $conditional[(int)$entry['goods_receipt_item_id']] = $entry['inspected_on'];
        }
    }
    layout('Goods receipt detail', function () use ($receipt, $lines, $history, $photosByInspection, $canInspect, $conditional) {
        ?>
        <div class="procurement-shortcuts">
            <?php if (can_access('finance') && can_access('finance','create')): ?>
                <a href="<?=e(url('supplier-invoice-matching?po_id='.$receipt['purchase_order_id']))?>">Match supplier invoice</a>
            <?php endif; ?>
            <?php if (can_access('procurement')): ?><a href="<?=e(url('purchase-order?id='.$receipt['purchase_order_id']))?>"><?=e($receipt['po_number'])?></a><?php endif; ?>
        </div>
        <div class="hero">
            <h2><?=e($receipt['receipt_number'])?></h2>
            <p><?=e($receipt['vendor_name'])?> · <?=e($receipt['office_name'])?> · <?=e($receipt['received_on'])?></p>
            <p>Purchase order <?=e($receipt['po_number'])?> · Delivery note <?=e($receipt['delivery_note'] ?: '—')?></p>
            <p>Recorded by <?=e($receipt['receiver'])?> · <?=e($receipt['created_at'])?></p>
        </div>
        <div class="card">
            <div class="scroll">
                <table>
                    <thead><tr><th>ITEM</th><th>BATCH</th><th>DESTINATION BIN</th><th>ORDERED</th><th>ON HOLD</th><th>ACCEPTED</th><th>REJECTED</th><th>STATUS</th><th>REJECTION REASON</th></tr></thead>
                    <tbody>
                        <?php foreach ($lines as $line): ?>
                            <tr>
                                <td><?=e($line['sku'].' · '.$line['name'].' ('.$line['unit'].')')?></td><td><?=e($line['batch_number'] ?: '—')?></td>
                                <td><?=e($line['bin_code'] ? $line['warehouse_code'].' / '.$line['bin_code'] : 'Unassigned')?></td>
                                <td><?=e($line['ordered'])?></td><td><?=e($line['quantity_pending'])?></td><td><?=e($line['quantity_accepted'])?></td><td><?=e($line['quantity_rejected'])?></td>
                                <td><?= (float)$line['quantity_pending'] <= 0 ? 'Closed' : (isset($conditional[$line['id']]) ? 'Conditional hold' : 'Awaiting inspection') ?></td>
                                <td><?=e($line['rejection_reason'] ?: '—')?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if ($canInspect): ?>
            <?php foreach ($lines as $line): ?>
                <?php if ((float)$line['quantity_pending'] <= 0) continue; ?>
                <div class="card formcard">
                    <div class="section"><h3>Inspect <?=e($line['sku'].' · '.$line['batch_number'])?></h3></div>
                    <form method="post" enctype="multipart/form-data" action="<?=e(url('goods-receipt?id='.$receipt['id']))?>">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="receipt_id" value="<?=e($receipt['id'])?>">
                        <input type="hidden" name="line_id" value="<?=e($line['id'])?>">
                        <label>Inspection date<input type="date" name="inspected_on" min="<?=e($conditional[$line['id']] ?? $receipt['received_on'])?>" max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
                        <label>Decision<select name="decision" required>
                            <option value="">Select decision</option>
                            <option value="accepted">Accept and release</option>
                            <option value="rejected">Reject</option>
                            <?php if (!isset($conditional[$line['id']])): ?><option value="conditional">Conditional acceptance, keep on hold</option><?php endif; ?>
                        </select></label>
                        <label>Defect type<input name="defect_type" maxlength="100"></label>
                        <label>Severity<select name="severity"><option value="">Select severity</option><option value="minor">Minor</option><option value="major">Major</option><option value="critical">Critical</option></select></label>
                        <label class="wide">Inspection photos
                            <input type="file" name="defect_photos[]" accept="image/jpeg,image/png" multiple aria-describedby="inspection-photos-<?=e($line['id'])?>">
                            <small id="inspection-photos-<?=e($line['id'])?>">Optional. Up to 3 JPG or PNG files, 4 MB each.</small>
                        </label>
                        <label class="wide">Comments<textarea name="comments" maxlength="500"></textarea></label>
                        <p class="notice wide">Complete defect type, severity and comments for any defect, rejection or conditional hold.</p>
                        <div class="actions wide"><button class="btn">Record inspection</button></div>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($history): ?>
            <div class="card">
                <div class="section">
                    <h3>Inspection history</h3>
                    <a class="btn btn-light" href="<?=e(url('quality-capa?'.http_build_query(['receipt_id'=>$receipt['id'],'from'=>substr($receipt['created_at'],0,10)])))?>">Corrective actions</a>
                </div>
                <div class="scroll">
                    <table>
                        <thead><tr><th>ITEM / BATCH</th><th>INSPECTED ON</th><th>INSPECTOR</th><th>DECISION</th><th>QUANTITY</th><th>DEFECT</th><th>SEVERITY</th><th>COMMENTS</th><th>PHOTOS</th></tr></thead>
                        <tbody>
                            <?php foreach ($history as $entry): ?>
                                <tr>
                                    <td><?=e($entry['sku'].' · '.$entry['batch_number'])?></td><td><?=e($entry['inspected_on'])?></td>
                                    <td><?=e($entry['inspector'])?></td><td><?=e(ucfirst($entry['decision']))?></td><td><?=e($entry['quantity'])?></td>
                                    <td><?=e($entry['defect_type'] ?: '—')?></td><td><?=e($entry['severity'] ?: '—')?></td><td><?=e($entry['comments'] ?: '—')?></td>
                                    <td>
                                        <?php $photoIds = $photosByInspection[(int)$entry['id']] ?? []; ?>
                                        <?php if (!$photoIds): ?>—<?php endif; ?>
                                        <?php foreach ($photoIds as $index => $photoId): ?>
                                            <a href="<?=e(url('goods-receipt?id='.$receipt['id'].'&photo='.$photoId))?>" target="_blank" rel="noopener">Photo <?=e($index + 1)?></a><br>
                                        <?php endforeach; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
        <?php
    }, ['goods-receipts', 'Goods receipts']);
}
