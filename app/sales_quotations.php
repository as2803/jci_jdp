<?php
declare(strict_types=1);

function sales_quotation_scope(): array
{
    [$office, $region] = scope();
    if ($office !== null) {
        return [' AND q.office_id = ?', [$office]];
    }
    if ($region !== null) {
        return [' AND (q.office_id = ? OR o.region_id = ?)', [$region, $region]];
    }
    return ['', []];
}

function find_sales_quotation(PDO $pdo, int $id, bool $lock = false): ?array
{
    [$scopeSql, $scopeArgs] = sales_quotation_scope();
    $sql = 'SELECT q.*, o.name AS office_name, c.active AS customer_active, u.name AS creator
            FROM sales_quotations q JOIN offices o ON o.id = q.office_id
            JOIN customers c ON c.id = q.customer_id JOIN users u ON u.id = q.created_by
            WHERE q.id = ?'.$scopeSql;
    $query = $pdo->prepare($sql.($lock ? ' FOR UPDATE' : ''));
    $query->execute([$id, ...$scopeArgs]);
    return $query->fetch() ?: null;
}

function sales_quotation_items(PDO $pdo, int $id): array
{
    $query = $pdo->prepare('SELECT * FROM sales_quotation_items WHERE quotation_id = ? ORDER BY line_number');
    $query->execute([$id]);
    return $query->fetchAll();
}

function save_sales_quotation(PDO $pdo, int $id, array $input): int
{
    $customerId = filter_var($input['customer_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
    $validUntil = $input['valid_until'] ?? '';
    $notes = $input['notes'] ?? '';
    $key = $input['request_key'] ?? '';
    $productIds = $input['product_id'] ?? null;
    $quantities = $input['quantity'] ?? null;
    $prices = $input['unit_price'] ?? null;
    $today = date('Y-m-d');
    if (!$customerId || !is_string($validUntil) || str_contains($validUntil,"\0") || !valid_iso_date($validUntil)
        || $validUntil < $today || !is_string($notes) || mb_strlen(trim($notes)) > 500
        || (!$id && (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key)))
        || !is_array($productIds) || !is_array($quantities) || !is_array($prices)
        || count($productIds) < 1 || count($productIds) > 50
        || array_keys($productIds) !== array_keys($quantities) || array_keys($productIds) !== array_keys($prices)) {
        throw new DomainException('Select a customer, choose a valid expiry date, and enter between 1 and 50 complete product lines.');
    }

    $userId = (int)user()['id'];
    $officeId = (int)user()['office_id'];
    $pdo->beginTransaction();
    try {
        $office = $pdo->prepare('SELECT id FROM offices WHERE id = ? AND is_active = 1 FOR UPDATE');
        if (!$id) {
            $office->execute([$officeId]);
            if (!$office->fetchColumn()) {
                throw new DomainException('Your sales office must be active to record a quotation.');
            }
            $existing = $pdo->prepare('SELECT id FROM sales_quotations WHERE request_key = ? AND created_by = ? AND office_id = ?');
            $existing->execute([$key, $userId, $officeId]);
            if ($existingId = $existing->fetchColumn()) {
                $pdo->commit();
                return (int)$existingId;
            }
        } else {
            $existing = find_sales_quotation($pdo, $id, true);
            if (!$existing || (int)$existing['created_by'] !== $userId || !in_array($existing['status'], ['draft','returned'], true)) {
                throw new DomainException('Only the creator can change a draft or returned quotation.');
            }
        }

        $query = $pdo->prepare('SELECT id, customer_code, name, office_id, active FROM customers WHERE id = ? FOR UPDATE');
        $query->execute([$customerId]);
        $customer = $query->fetch();
        if (!$customer || !$customer['active'] || !sales_customer_in_scope($pdo, $customer)) {
            throw new DomainException('Select an active customer in your office scope.');
        }

        $productQuery = $pdo->prepare('SELECT id, sku, name, unit, gst_rate FROM products WHERE id = ? AND active = 1');
        $items = [];
        $subtotal = $tax = 0.0;
        $maximum = 999999999999.99;
        foreach ($productIds as $index=>$value) {
            $productId = filter_var($value, FILTER_VALIDATE_INT) ?: 0;
            $quantity = $quantities[$index];
            $price = $prices[$index];
            if ($productId <= 0 || isset($items[$productId]) || !is_string($quantity) || !is_string($price)
                || !preg_match('/\A\d{1,11}(?:\.\d{1,3})?\z/', $quantity)
                || !preg_match('/\A\d{1,12}(?:\.\d{1,2})?\z/', $price) || (float)$quantity <= 0) {
                throw new DomainException('Choose distinct products, enter positive quantities with up to three decimals, and enter prices with up to two decimals.');
            }
            $productQuery->execute([$productId]);
            $product = $productQuery->fetch();
            if (!$product) {
                throw new DomainException('Every quoted product must be active.');
            }
            if (!gst_rate_within_limit($product['gst_rate'])) {
                throw new DomainException('Check the GST rate for '.$product['sku'].'. Product rates must be between 0% and '.GST_RATE_MAX.'%.');
            }
            $base = round((float)$quantity * (float)$price, 2);
            $gst = round($base * (float)$product['gst_rate'] / 100, 2);
            $subtotal = round($subtotal + $base, 2);
            $tax = round($tax + $gst, 2);
            if ($subtotal + $tax > $maximum) {
                throw new DomainException('The quotation exceeds the supported amount.');
            }
            $items[$productId] = [$productId, $product['sku'], $product['name'], $product['unit'], $quantity, $price,
                $product['gst_rate'], $base, $gst, round($base + $gst, 2)];
        }
        $amounts = [$subtotal, $tax, round($subtotal + $tax,2)];
        $header = [$customerId, $customer['customer_code'], $customer['name'], $validUntil, trim($notes) ?: null, ...$amounts];
        $isNew = !$id;
        if ($isNew) {
            $pdo->prepare('INSERT INTO sales_quotations(quotation_number,request_key,office_id,created_by,quoted_on,customer_id,
                            customer_code,customer_name,valid_until,notes,subtotal,tax_amount,total_amount)
                            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(['TMP-'.bin2hex(random_bytes(8)), $key, $officeId, $userId, $today, ...$header]);
            $id = (int)$pdo->lastInsertId();
            $number = 'JDP-SQ-'.date('Ymd').'-'.str_pad((string)$id, 5, '0', STR_PAD_LEFT);
            $pdo->prepare('UPDATE sales_quotations SET quotation_number=? WHERE id=?')->execute([$number, $id]);
        } else {
            $pdo->prepare("UPDATE sales_quotations SET customer_id=?,customer_code=?,customer_name=?,valid_until=?,notes=?,
                           subtotal=?,tax_amount=?,total_amount=?,status='draft' WHERE id=?")->execute([...$header,$id]);
            $pdo->prepare('DELETE FROM sales_quotation_items WHERE quotation_id=?')->execute([$id]);
        }
        $insert = $pdo->prepare('INSERT INTO sales_quotation_items(quotation_id,line_number,product_id,sku,product_name,unit,
                                 quantity,unit_price,gst_rate,taxable_amount,tax_amount,total_amount) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $lineNumber = 0;
        foreach ($items as $item) {
            $insert->execute([$id, ++$lineNumber, ...$item]);
        }
        audit($pdo, $isNew ? 'quotation_created' : 'quotation_revised', 'sales_quotation', $id,
            ['customer_id'=>$customerId,'valid_until'=>$validUntil,'total_amount'=>$amounts[2]]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function change_sales_quotation_status(PDO $pdo, int $id, string $action, string $comment): void
{
    if (!in_array($action, ['submit','approve','return'], true) || mb_strlen(trim($comment)) > 500
        || ($action === 'return' && trim($comment) === '')) {
        throw new DomainException('Choose a valid action and provide a reason when returning a quotation.');
    }
    $pdo->beginTransaction();
    try {
        $quote = find_sales_quotation($pdo,$id,true);
        if (!$quote) {
            throw new DomainException('The quotation is outside your office scope.');
        }
        $creator = (int)$quote['created_by'] === (int)user()['id'];
        if ($action === 'submit') {
            if (!$creator || $quote['status'] !== 'draft') {
                throw new DomainException('Only the creator can submit a draft quotation.');
            }
        } elseif ($creator || $quote['status'] !== 'submitted') {
            throw new DomainException('A different user must review a submitted quotation.');
        }
        if ($action !== 'submit') {
            workflow_check_approval_role($pdo,'sales_quotation');
        }
        if ($action !== 'return') {
            if (!$quote['customer_active'] || $quote['valid_until'] < date('Y-m-d')) {
                throw new DomainException('The quotation must be current and the customer must be active.');
            }
            $inactive = $pdo->prepare('SELECT 1 FROM sales_quotation_items i JOIN products p ON p.id = i.product_id
                                       WHERE i.quotation_id = ? AND p.active = 0 LIMIT 1 FOR UPDATE');
            $inactive->execute([$id]);
            if ($inactive->fetchColumn()) {
                throw new DomainException('The quotation includes an inactive product.');
            }
        }
        $status = match ($action) { 'submit'=>'submitted', 'approve'=>'approved', 'return'=>'returned' };
        $pdo->prepare('UPDATE sales_quotations SET status=? WHERE id=?')->execute([$status,$id]);
        audit($pdo, 'quotation_'.$status, 'sales_quotation', $id, ['comment'=>trim($comment)]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function handle_sales_quotations(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['sales-quotations','sales-quotation-new','sales-quotation'],true)) {
        return;
    }
    require_access('sales');
    $id = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
    if ($method === 'POST' && $path !== 'sales-quotations') {
        verify_csrf();
        try {
            if ($path === 'sales-quotation-new') {
                require_access('sales','create');
                $savedId = save_sales_quotation($pdo,$id,$_POST);
                flash('Quotation draft saved.');
                go('sales-quotation?id='.$savedId);
            }
            $action = $_POST['action'] ?? '';
            $comment = $_POST['comment'] ?? '';
            if (!is_string($action) || !is_string($comment)) {
                throw new DomainException('Choose a valid quotation action.');
            }
            require_access('sales', $action === 'submit' ? 'create' : 'approve');
            change_sales_quotation_status($pdo,$id,$action,$comment);
            flash('Quotation status updated.');
        } catch (DomainException $error) {
            flash($error->getMessage(), 'error');
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('The quotation could not be saved. Try again.', 'error');
        }
        go($path.($id ? '?id='.$id : ''));
    }
    if ($method !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }

    $statuses = ['draft'=>'Draft','submitted'=>'Awaiting approval','approved'=>'Approved','returned'=>'Returned'];
    if ($path === 'sales-quotation-new') {
        require_access('sales','create');
        $quote = $id ? find_sales_quotation($pdo,$id) : null;
        if ($id && (!$quote || (int)$quote['created_by'] !== (int)user()['id'] || !in_array($quote['status'],['draft','returned'],true))) {
            http_response_code(404);
            exit('Editable quotation not found.');
        }
        [$office,$region] = scope();
        $sql = 'SELECT id, customer_code, name FROM customers WHERE active = 1';
        $args = [];
        if ($office !== null) {
            $sql .= ' AND (office_id IS NULL OR office_id = ?)';
            $args[] = $office;
        } elseif ($region !== null) {
            $sql .= ' AND (office_id IS NULL OR office_id = ? OR office_id IN (SELECT id FROM offices WHERE region_id = ?))';
            $args = [$region,$region];
        }
        $query = $pdo->prepare($sql.' ORDER BY name, customer_code');
        $query->execute($args);
        $products = $pdo->query('SELECT id, sku, name, unit_price FROM products WHERE active = 1 ORDER BY name, sku')->fetchAll();
        show_sales_quotation_form($quote, $query->fetchAll(), $products, $id ? sales_quotation_items($pdo,$id) : []);
        exit;
    }

    if ($path === 'sales-quotation') {
        $quote = find_sales_quotation($pdo,$id);
        if (!$quote) {
            http_response_code(404);
            exit('Sales quotation not found.');
        }
        $query = $pdo->prepare("SELECT a.action, a.details_json, a.created_at, u.name AS actor FROM audit_logs a
                                LEFT JOIN users u ON u.id = a.user_id
                                WHERE a.entity_type = 'sales_quotation' AND a.entity_id = ? ORDER BY a.id DESC");
        $query->execute([$id]);
        show_sales_quotation($quote,sales_quotation_items($pdo,$id),$query->fetchAll(),$statuses,sales_order_for_quotation($pdo,$id));
        exit;
    }

    [$scopeSql, $scopeArgs] = sales_quotation_scope();
    $status = $_GET['status'] ?? '';
    if (!is_string($status) || ($status !== '' && !isset($statuses[$status]))) {
        go('sales-quotations');
    }
    if ($status !== '') {
        $scopeSql .= ' AND q.status = ?';
        $scopeArgs[] = $status;
    }
    $source = ' FROM sales_quotations q JOIN offices o ON o.id = q.office_id WHERE 1=1'.$scopeSql;
    $query = $pdo->prepare('SELECT COUNT(*)'.$source);
    $query->execute($scopeArgs);
    $lastPage = max(1, (int)ceil((int)$query->fetchColumn() / 50));
    $page = min($lastPage, max(1, filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query = $pdo->prepare('SELECT q.*, o.name AS office_name'.$source.' ORDER BY q.id DESC LIMIT 50 OFFSET '.(($page - 1) * 50));
    $query->execute($scopeArgs);
    show_sales_quotation_register($query->fetchAll(),$statuses,$status,$page,$lastPage);
    exit;
}

function show_sales_quotation_register(array $rows, array $statuses, string $status, int $page, int $lastPage): void
{
    layout('Sales quotations', function () use ($rows,$statuses,$status,$page,$lastPage) {
        ?>
        <div class="card">
            <div class="section">
                <h3>Customer quotations</h3>
                <?php if (can_access('sales','create')): ?><a class="btn" href="<?=e(url('sales-quotation-new'))?>">New quotation</a><?php endif; ?>
            </div>
            <form class="procurement-shortcuts" method="get">
                <label>Status <select name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($statuses as $code=>$label): ?><option value="<?=e($code)?>" <?=$code === $status ? 'selected' : ''?>><?=e($label)?></option><?php endforeach; ?>
                </select></label>
                <button class="btn btn-light">Apply</button>
            </form>
            <div class="scroll"><table>
                <thead><tr><th>QUOTATION</th><th>CUSTOMER</th><th>OFFICE</th><th>DATE</th><th>VALID THROUGH</th><th>TOTAL</th><th>STATUS</th></tr></thead>
                <tbody>
                    <?php if (!$rows): ?><tr><td colspan="7">No sales quotations match this filter.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $row): ?><tr>
                        <td><a href="<?=e(url('sales-quotation?id='.$row['id']))?>"><?=e($row['quotation_number'])?></a></td>
                        <td><?=e($row['customer_name'])?></td><td><?=e($row['office_name'])?></td><td><?=e($row['quoted_on'])?></td>
                        <td><?=e($row['valid_until'])?></td><td>₹<?=number_format((float)$row['total_amount'],2)?></td>
                        <td><?=e($statuses[$row['status']])?><?=$row['valid_until'] < date('Y-m-d') ? ' · Expired' : ''?></td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($lastPage > 1): ?>
                <nav class="report-pagination" aria-label="Quotation pages">
                    <?php if ($page > 1): ?><a class="btn btn-light" href="<?=e(url('sales-quotations?'.http_build_query(['status'=>$status,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
                    <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                    <?php if ($page < $lastPage): ?><a class="btn btn-light" href="<?=e(url('sales-quotations?'.http_build_query(['status'=>$status,'page'=>$page+1])))?>">Next</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>
        <?php
    });
}

function show_sales_quotation_form(?array $quote, array $customers, array $products, array $lines): void
{
    layout($quote ? 'Revise quotation' : 'New sales quotation', function () use ($quote,$customers,$products,$lines) {
        ?>
        <div class="card formcard">
            <form method="post" id="quotation-form">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Customer<select name="customer_id" required>
                    <option value="">Select customer</option>
                    <?php foreach ($customers as $customer): ?>
                        <option value="<?=e($customer['id'])?>" <?=(int)($quote['customer_id'] ?? 0) === (int)$customer['id'] ? 'selected' : ''?>><?=e($customer['customer_code'].' · '.$customer['name'])?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>Valid through<input type="date" name="valid_until" min="<?=e(date('Y-m-d'))?>" value="<?=e($quote['valid_until'] ?? '')?>" required></label>
                <div class="scroll wide">
                    <table>
                        <thead><tr><th>PRODUCT</th><th>QUANTITY</th><th>UNIT PRICE (₹)</th><th>ACTION</th></tr></thead>
                        <tbody id="quotation-items"></tbody>
                    </table>
                </div>
                <div class="wide"><button type="button" class="btn btn-light" id="quotation-add">Add product</button></div>
                <label class="wide">Terms and notes<textarea name="notes" maxlength="500"><?=e($quote['notes'] ?? '')?></textarea></label>
                <div class="actions wide"><button class="btn">Save draft</button></div>
            </form>
        </div>
        <template id="quotation-line">
            <tr>
                <td><select name="product_id[]" aria-label="Product" required><option value="">Select product</option>
                    <?php foreach ($products as $product): ?>
                        <option value="<?=e($product['id'])?>" data-price="<?=e($product['unit_price'])?>"><?=e($product['sku'].' · '.$product['name'])?></option>
                    <?php endforeach; ?>
                </select></td>
                <td><input type="number" name="quantity[]" aria-label="Quantity" min="0.001" max="99999999999.999" step="0.001" required></td>
                <td><input type="number" name="unit_price[]" aria-label="Unit price" min="0" max="999999999999.99" step="0.01" required></td>
                <td><button class="btn btn-light" type="button">Remove</button></td>
            </tr>
        </template>
        <script>
        {
            const items = document.getElementById('quotation-items');
            const template = document.getElementById('quotation-line');
            const add = document.getElementById('quotation-add');
            const existing = <?=json_encode($lines, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE)?>;
            function updateButtons() {
                add.disabled = items.children.length >= 50;
                for (const row of items.children) row.querySelector('button').disabled = items.children.length <= 1;
            }
            function addLine(line = {}) {
                const row = template.content.firstElementChild.cloneNode(true);
                const product = row.querySelector('select');
                const quantity = row.querySelector('[name="quantity[]"]');
                const price = row.querySelector('[name="unit_price[]"]');
                product.value = line.product_id || '';
                quantity.value = line.quantity || '';
                price.value = line.unit_price ?? '';
                product.addEventListener('change', () => { price.value = product.selectedOptions[0]?.dataset.price ?? ''; });
                row.querySelector('button').addEventListener('click', () => { row.remove(); updateButtons(); });
                items.append(row);
                updateButtons();
            }
            add.addEventListener('click', () => addLine());
            for (const line of existing) addLine(line);
            if (!existing.length) addLine();
        }
        </script>
        <?php
    }, $quote ? ['sales-quotation?id='.(int)$quote['id'], 'Sales quotation'] : ['sales-quotations', 'Sales quotations']);
}

function show_sales_quotation(array $quote, array $items, array $events, array $statuses, ?int $orderId): void
{
    $isCreator = (int)$quote['created_by'] === (int)user()['id'];
    $canCreate = can_access('sales','create');
    $canReview = !$isCreator && can_access('sales','approve') && $quote['status'] === 'submitted';
    $expired = $quote['valid_until'] < date('Y-m-d');
    $eventNames = ['quotation_created'=>'Draft created','quotation_revised'=>'Revised','quotation_submitted'=>'Submitted',
        'quotation_approved'=>'Approved','quotation_returned'=>'Returned'];
    layout('Sales quotation', function () use ($quote,$items,$events,$statuses,$isCreator,$canCreate,$canReview,$expired,$eventNames,$orderId) {
        ?>
        <div class="procurement-shortcuts invoice-actions">
            <?php if ($isCreator && $canCreate && in_array($quote['status'],['draft','returned'],true)): ?>
                <a href="<?=e(url('sales-quotation-new?id='.$quote['id']))?>">Revise quotation</a>
            <?php endif; ?>
            <?php if ($quote['status'] === 'approved'): ?><button class="btn" type="button" onclick="window.print()">Print quotation</button><?php endif; ?>
        </div>
        <article class="invoice-paper">
            <div class="invoice-head">
                <div><h2>The Jute Corporation of India Limited</h2><p><?=e($quote['office_name'])?></p></div>
                <div class="invoice-meta"><h1>SALES QUOTATION</h1><b><?=e($quote['quotation_number'])?></b>
                    <p><?=e($statuses[$quote['status']])?><?=$expired ? ' · Expired' : ''?></p></div>
            </div>
            <div class="bill-to"><small>QUOTED TO</small><h3><?=e($quote['customer_name'])?></h3>
                <p><?=e($quote['customer_code'])?></p><p>Issued <?=e($quote['quoted_on'])?> · Valid through <?=e($quote['valid_until'])?></p></div>
            <div class="scroll"><table>
                <thead><tr><th>PRODUCT</th><th>QUANTITY</th><th>UNIT PRICE</th><th>GST</th><th>TOTAL</th></tr></thead>
                <tbody><?php foreach ($items as $item): ?><tr>
                    <td><?=e($item['sku'].' · '.$item['product_name'])?></td><td><?=e($item['quantity'].' '.$item['unit'])?></td>
                    <td>₹<?=number_format((float)$item['unit_price'],2)?></td>
                    <td><?=e($item['gst_rate'])?>% · ₹<?=number_format((float)$item['tax_amount'],2)?></td>
                    <td>₹<?=number_format((float)$item['total_amount'],2)?></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
            <p>Subtotal ₹<?=number_format((float)$quote['subtotal'],2)?> · GST ₹<?=number_format((float)$quote['tax_amount'],2)?></p>
            <p><strong>Quotation total ₹<?=number_format((float)$quote['total_amount'],2)?></strong></p>
            <?php if ($quote['notes']): ?><p><?=nl2br(e($quote['notes']))?></p><?php endif; ?>
        </article>
        <?php if ($orderId): ?>
            <div class="procurement-shortcuts"><a class="btn btn-light" href="<?=e(url('sales-order?id='.$orderId))?>">View sales order</a></div>
        <?php elseif ($quote['status']==='approved' && !$expired && $quote['customer_active'] && $canCreate): ?>
            <div class="card formcard"><form method="post" action="<?=e(url('sales-orders'))?>">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="quotation_id" value="<?=$quote['id']?>">
                <label>Delivery date<input type="date" name="delivery_on" min="<?=e(date('Y-m-d'))?>" required></label>
                <div><button class="btn" name="action" value="prepare">Create sales order</button></div>
            </form></div>
        <?php endif; ?>
        <?php if (($isCreator && $canCreate && $quote['status'] === 'draft' && !$expired) || $canReview): ?>
            <div class="card formcard">
                <div class="section"><h3><?=$canReview ? 'Review quotation' : 'Submit for approval'?></h3></div>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <?php if ($canReview): ?><label class="wide">Comments<textarea name="comment" maxlength="500"></textarea></label><?php endif; ?>
                    <div class="actions wide">
                        <?php if ($canReview): ?>
                            <?php if (!$expired): ?><button class="btn" name="action" value="approve">Approve quotation</button><?php endif; ?>
                            <button class="btn btn-light" name="action" value="return">Return for revision</button>
                        <?php else: ?><button class="btn" name="action" value="submit">Submit quotation</button><?php endif; ?>
                    </div>
                </form>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="section"><h3>Quotation history</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>DATE</th><th>ACTION</th><th>USER</th><th>COMMENTS</th></tr></thead>
                <tbody><?php foreach ($events as $event): $eventData = json_decode($event['details_json'] ?? '{}',true); ?><tr>
                    <td><?=e($event['created_at'])?></td><td><?=e($eventNames[$event['action']] ?? $event['action'])?></td>
                    <td><?=e($event['actor'] ?? '—')?></td><td><?=e($eventData['comment'] ?? '')?></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
        </div>
        <?php
    }, ['sales-quotations', 'Sales quotations']);
}
