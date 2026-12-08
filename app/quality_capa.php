<?php
declare(strict_types=1);

function open_recurring_capa(PDO $pdo, array $line, int $lineId, int $inspectionId, string $defect): void
{
    $key = mb_strtolower(trim($defect));
    $prior = $pdo->prepare(
        'SELECT 1 FROM goods_receipt_inspections q
         JOIN goods_receipt_items i ON i.id = q.goods_receipt_item_id
         JOIN goods_receipts g ON g.id = i.goods_receipt_id
         JOIN purchase_orders p ON p.id = g.purchase_order_id
         WHERE p.vendor_id = ? AND p.office_id = ? AND i.id <> ? AND q.id < ?
           AND LOWER(TRIM(q.defect_type)) = ?
         LIMIT 1'
    );
    $prior->execute([(int)$line['vendor_id'], (int)$line['office_id'], $lineId, $inspectionId, $key]);
    if (!$prior->fetchColumn()) {
        return;
    }
    $existing = $pdo->prepare('SELECT id FROM quality_capa WHERE receipt_line_id = ? AND defect_key = ?');
    $existing->execute([$lineId, $key]);
    if ($existing->fetchColumn()) {
        return;
    }

    $pdo->prepare('INSERT INTO quality_capa(receipt_line_id,inspection_id,defect_key) VALUES(?,?,?)')
        ->execute([$lineId, $inspectionId, $key]);
    audit($pdo, 'capa_opened', 'quality_capa', (int)$pdo->lastInsertId(), ['inspection_id'=>$inspectionId, 'defect'=>$defect]);
}

function quality_capa_scope(): array
{
    [$office, $region] = scope();
    if ($office !== null) {
        return [' AND p.office_id = ?', [$office]];
    }
    if ($region !== null) {
        return [' AND (p.office_id = ? OR o.region_id = ?)', [$region, $region]];
    }
    return ['', []];
}

function quality_capa_source(): string
{
    return ' FROM quality_capa c JOIN goods_receipt_inspections q ON q.id = c.inspection_id
             JOIN goods_receipt_items i ON i.id = c.receipt_line_id
             JOIN goods_receipts g ON g.id = i.goods_receipt_id
             JOIN purchase_orders p ON p.id = g.purchase_order_id
             JOIN offices o ON o.id = p.office_id JOIN vendors v ON v.id = p.vendor_id';
}

function update_quality_capa(PDO $pdo, int $id, string $action, array $input): void
{
    if (!in_array($action, ['plan', 'close'], true)) {
        throw new DomainException('Choose a valid corrective action.');
    }
    [$scopeSql, $scopeArgs] = quality_capa_scope();
    $userId = (int)user()['id'];
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare('SELECT c.*'.quality_capa_source().' WHERE c.id = ?'.$scopeSql.' FOR UPDATE');
        $query->execute([$id, ...$scopeArgs]);
        $case = $query->fetch();
        if (!$case || $case['closed_at'] !== null) {
            throw new DomainException('This case must be open and in your office scope.');
        }
        if ($action === 'plan') {
            $due = $input['due_on'] ?? '';
            $root = $input['root_cause'] ?? '';
            $corrective = $input['corrective_action'] ?? '';
            $preventive = $input['preventive_action'] ?? '';
            if (!is_string($due) || str_contains($due, "\0") || !valid_iso_date($due) || $due < substr($case['created_at'],0,10)) {
                throw new DomainException('The due date must be on or after the date the case was opened.');
            }
            foreach ([$root, $corrective, $preventive] as $text) {
                if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > 1000) {
                    throw new DomainException('Enter the root cause, corrective action, and preventive action. Each field allows up to 1,000 characters.');
                }
            }
            $pdo->prepare('UPDATE quality_capa SET due_on=?,root_cause=?,corrective_action=?,preventive_action=?,planned_by=?,planned_at=NOW() WHERE id=?')
                ->execute([$due, trim($root), trim($corrective), trim($preventive), $userId, $id]);
            audit($pdo, 'capa_plan_saved', 'quality_capa', $id, [
                'previous_due_on'=>$case['due_on'], 'due_on'=>$due, 'root_cause'=>trim($root),
                'corrective_action'=>trim($corrective), 'preventive_action'=>trim($preventive)
            ]);
        } else {
            $evidence = $input['closure_note'] ?? '';
            if (!$case['planned_at'] || !is_string($evidence) || trim($evidence) === '' || mb_strlen(trim($evidence)) > 1000) {
                throw new DomainException('Save the action plan first and provide closure evidence of up to 1,000 characters.');
            }
            $pdo->prepare('UPDATE quality_capa SET closed_by=?,closed_at=NOW(),closure_note=? WHERE id=?')
                ->execute([$userId, trim($evidence), $id]);
            audit($pdo, 'capa_closed', 'quality_capa', $id, ['closure_note'=>trim($evidence)]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function handle_quality_capa(PDO $pdo, string $path, string $method): void
{
    if ($path !== 'quality-capa') {
        return;
    }
    auth();
    if (!can_access('quality') && !can_access('procurement')) {
        http_response_code(403);
        exit('Quality or procurement viewing access is required.');
    }

    $today = date('Y-m-d');
    $canManage = can_access('quality') && can_access('quality', 'approve');
    if ($method === 'POST') {
        require_access('quality');
        require_access('quality', 'approve');
        verify_csrf();
        $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
        $action = $_POST['action'] ?? '';
        try {
            if (!is_string($action)) {
                throw new DomainException('Choose a valid corrective action.');
            }
            update_quality_capa($pdo, $id, $action, $_POST);
            flash($action === 'close' ? 'Corrective action case closed.' : 'Action plan saved.');
        } catch (DomainException $error) {
            flash($error->getMessage(), 'error');
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('The action could not be saved.', 'error');
        }
        go('quality-capa?id='.$id);
    }
    if ($method !== 'GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }

    [$scopeSql, $scopeArgs] = quality_capa_scope();
    $source = quality_capa_source();
    if (isset($_GET['id'])) {
        $id = filter_var($_GET['id'], FILTER_VALIDATE_INT) ?: 0;
        $query = $pdo->prepare(
            'SELECT c.*, q.defect_type, i.batch_number, g.id AS receipt_id, g.receipt_number, p.po_number, v.name AS vendor,
                    o.name AS office, planner.name AS planner_name, closer.name AS closer_name'.
             $source.' LEFT JOIN users planner ON planner.id = c.planned_by LEFT JOIN users closer ON closer.id = c.closed_by
                       WHERE c.id = ?'.$scopeSql
        );
        $query->execute([$id, ...$scopeArgs]);
        $case = $query->fetch();
        if (!$case) {
            http_response_code(404);
            exit('Corrective action case not found.');
        }
        show_quality_capa_case($case, $canManage);
        exit;
    }

    $from = $_GET['from'] ?? date('Y-m-01');
    $to = $_GET['to'] ?? $today;
    $status = $_GET['status'] ?? 'all';
    $statuses = ['all'=>'All cases', 'needs_plan'=>'Needs plan', 'open'=>'Open', 'overdue'=>'Overdue', 'closed'=>'Closed'];
    $receipt = filter_var($_GET['receipt_id'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
    if (!is_string($from) || !is_string($to) || str_contains($from.$to,"\0")
        || !valid_iso_date($from) || !valid_iso_date($to) || $from > $to || !is_string($status) || !isset($statuses[$status])) {
        flash('Choose a valid opened date range and case status.', 'error');
        go('quality-capa');
    }
    $where = ' WHERE c.created_at BETWEEN ? AND ?'.$scopeSql;
    $args = [$from.' 00:00:00', $to.' 23:59:59', ...$scopeArgs];
    if ($receipt) {
        $where .= ' AND g.id = ?';
        $args[] = $receipt;
    }
    $statusSql = "CASE WHEN c.closed_at IS NOT NULL THEN 'closed'
                       WHEN c.due_on IS NULL THEN 'needs_plan'
                       WHEN c.due_on < ? THEN 'overdue' ELSE 'open' END";
    $query = $pdo->prepare('SELECT '.$statusSql.' AS state, COUNT(*) AS total'.$source.$where.' GROUP BY state');
    $query->execute([$today, ...$args]);
    $counts = ['needs_plan'=>0, 'open'=>0, 'overdue'=>0, 'closed'=>0];
    foreach ($query->fetchAll() as $row) {
        $counts[$row['state']] = (int)$row['total'];
    }

    $sql = 'SELECT c.id, g.id AS receipt_id, DATE(c.created_at) AS opened_on, o.name AS office, v.name AS vendor,
                   g.receipt_number, i.batch_number, q.defect_type, c.due_on, '.$statusSql.' AS state,
                   DATE(c.closed_at) AS closed_on'.$source.$where;
    $rowArgs = [$today, ...$args];
    if ($status !== 'all') {
        $sql = 'SELECT * FROM ('.$sql.') cases WHERE cases.state = ?';
        $rowArgs[] = $status;
    }
    $sql .= ' ORDER BY opened_on DESC, id DESC';
    if (($_GET['format'] ?? '') === 'csv') {
        $query = $pdo->prepare($sql);
        $query->execute($rowArgs);
        download_quality_report($query, 'capa-monitoring',
            ['Case ID','Opened on','Office','Vendor','Goods receipt','Batch','Defect','Due date','Status','Closed on']);
    }
    $total = $status === 'all' ? array_sum($counts) : $counts[$status];
    $pageSize = 50;
    $lastPage = max(1, (int)ceil($total / $pageSize));
    $page = min($lastPage, max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
    $query = $pdo->prepare($sql.' LIMIT '.$pageSize.' OFFSET '.(($page - 1) * $pageSize));
    $query->execute($rowArgs);
    $filters = ['from'=>$from,'to'=>$to,'status'=>$status];
    if ($receipt) {
        $filters['receipt_id'] = $receipt;
    }
    show_quality_capa_report($query->fetchAll(), $counts, $statuses, $filters, $page, $lastPage, $total);
    exit;
}

function show_quality_capa_report(array $rows, array $counts, array $statuses, array $filters, int $page, int $lastPage, int $total): void
{
    $caseCount = array_sum($counts);
    $closureRate = $caseCount ? number_format(100 * $counts['closed'] / $caseCount, 1).'%' : '—';
    layout('Corrective actions', function () use ($rows, $counts, $statuses, $filters, $page, $lastPage, $total, $closureRate) {
        ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('quality-reports'))?>">Incoming inspection report</a>
            <?php if (isset($filters['receipt_id'])): ?>
                <a href="<?=e(url('goods-receipt?id='.$filters['receipt_id']))?>">Goods receipt</a>
                <a href="<?=e(url('quality-capa'))?>">All receipts</a>
            <?php endif; ?>
        </div>
        <div class="card formcard reportform">
            <form method="get" action="<?=e(url('quality-capa'))?>">
                <?php if (isset($filters['receipt_id'])): ?><input type="hidden" name="receipt_id" value="<?=e($filters['receipt_id'])?>"><?php endif; ?>
                <label>Opened from<input type="date" name="from" value="<?=e($filters['from'])?>" required></label>
                <label>Opened through<input type="date" name="to" value="<?=e($filters['to'])?>" required></label>
                <label>Status<select name="status">
                    <?php foreach ($statuses as $code=>$label): ?>
                        <option value="<?=e($code)?>" <?=$code === $filters['status'] ? 'selected' : ''?>><?=e($label)?></option>
                    <?php endforeach; ?>
                </select></label>
                <div><button class="btn">Apply filters</button></div>
            </form>
        </div>
        <div class="card">
            <div class="section">
                <div><h3>CAPA monitoring report</h3><p>Closure rate covers all cases opened in the selected dates, regardless of the status filter.</p></div>
                <a class="btn btn-light" href="<?=e(url('quality-capa?'.http_build_query($filters + ['format'=>'csv'])))?>">Export CSV</a>
            </div>
            <div class="scroll">
                <table>
                    <thead><tr><th>NEEDS PLAN</th><th>OPEN</th><th>OVERDUE</th><th>CLOSED</th><th>CLOSURE RATE</th></tr></thead>
                    <tbody><tr><td><?=e($counts['needs_plan'])?></td><td><?=e($counts['open'])?></td><td><?=e($counts['overdue'])?></td>
                        <td><?=e($counts['closed'])?></td><td><?=e($closureRate)?></td></tr></tbody>
                </table>
            </div>
        </div>
        <div class="card">
            <div class="section"><h3><?=e($total)?> matching cases</h3></div>
            <?php if (!$rows): ?><p class="notice">No corrective action cases match these filters.</p>
            <?php else: ?>
                <div class="scroll"><table>
                    <thead><tr><th>CASE</th><th>OPENED</th><th>OFFICE</th><th>VENDOR</th><th>RECEIPT / BATCH</th><th>DEFECT</th><th>DUE</th><th>STATUS</th></tr></thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?><tr>
                            <td><a href="<?=e(url('quality-capa?id='.$row['id']))?>">CAPA-<?=e($row['id'])?></a></td>
                            <td><?=e($row['opened_on'])?></td><td><?=e($row['office'])?></td><td><?=e($row['vendor'])?></td>
                            <td><a href="<?=e(url('goods-receipt?id='.$row['receipt_id']))?>"><?=e($row['receipt_number'])?></a><br><?=e($row['batch_number'])?></td>
                            <td><?=e($row['defect_type'])?></td><td><?=e($row['due_on'] ?? '—')?></td><td><?=e($statuses[$row['state']])?></td>
                        </tr><?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php if ($lastPage > 1): ?>
                    <nav class="report-pagination" aria-label="Corrective action case pages">
                        <?php if ($page > 1): ?><a class="btn btn-light" href="<?=e(url('quality-capa?'.http_build_query($filters + ['page'=>$page-1])))?>">Previous</a><?php endif; ?>
                        <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                        <?php if ($page < $lastPage): ?><a class="btn btn-light" href="<?=e(url('quality-capa?'.http_build_query($filters + ['page'=>$page+1])))?>">Next</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    });
}

function show_quality_capa_case(array $case, bool $canManage): void
{
    $fields = ['root_cause'=>'Root cause', 'corrective_action'=>'Corrective action', 'preventive_action'=>'Preventive action'];
    layout('Corrective action case', function () use ($case, $canManage, $fields) {
        ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('goods-receipt?id='.$case['receipt_id']))?>"><?=e($case['receipt_number'])?></a>
        </div>
        <div class="hero">
            <h2>CAPA-<?=e($case['id'])?> · <?=e($case['defect_type'])?></h2>
            <p><?=e($case['vendor'])?> · <?=e($case['office'])?> · Batch <?=e($case['batch_number'])?></p>
            <p>Opened <?=e($case['created_at'])?><?php if ($case['due_on']): ?> · Due <?=e($case['due_on'])?><?php endif; ?></p>
        </div>
        <?php if ($canManage && !$case['closed_at']): ?>
            <div class="card formcard">
                <div class="section"><h3>Action plan</h3></div>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=e($case['id'])?>">
                    <input type="hidden" name="action" value="plan">
                    <label>Due date<input type="date" name="due_on" min="<?=e(substr($case['created_at'],0,10))?>" value="<?=e($case['due_on'] ?? '')?>" required></label>
                    <?php foreach ($fields as $key=>$label): ?>
                        <label class="wide"><?=e($label)?><textarea name="<?=e($key)?>" maxlength="1000" required><?=e($case[$key] ?? '')?></textarea></label>
                    <?php endforeach; ?>
                    <div class="actions wide"><button class="btn">Save action plan</button></div>
                </form>
            </div>
            <?php if ($case['planned_at']): ?>
                <div class="card formcard">
                    <div class="section"><div><h3>Close case</h3><p>Record how the completed actions were verified.</p></div></div>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="id" value="<?=e($case['id'])?>">
                        <input type="hidden" name="action" value="close">
                        <label class="wide">Closure evidence<textarea name="closure_note" maxlength="1000" required></textarea></label>
                        <div class="actions wide"><button class="btn">Close case</button></div>
                    </form>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="card">
                <div class="section"><h3>Action plan</h3></div>
                <?php if (!$case['planned_at']): ?><p class="notice">This case is awaiting a plan.</p><?php endif; ?>
                <?php foreach ($fields as $key=>$label): ?><p><strong><?=e($label)?></strong><br><?=nl2br(e($case[$key] ?? '—'))?></p><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($case['planned_at']): ?><p class="notice">Plan saved by <?=e($case['planner_name'])?> on <?=e($case['planned_at'])?>.</p><?php endif; ?>
        <?php if ($case['closed_at']): ?>
            <div class="card">
                <div class="section"><h3>Closure evidence</h3></div>
                <p>Closed by <?=e($case['closer_name'])?> on <?=e($case['closed_at'])?>.</p>
                <p><?=nl2br(e($case['closure_note']))?></p>
            </div>
        <?php endif; ?>
        <?php
    }, ['quality-capa', 'Corrective actions']);
}
