<?php
declare(strict_types=1);

function handle_quality_report(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path, ['quality-reports','quality-defects','quality-vendors'], true)) {
        return;
    }
    auth();
    if (!can_access('quality') && !can_access('procurement')) {
        http_response_code(403);
        exit('Quality or procurement viewing access is required.');
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit('Use GET to view the report.');
    }

    $from = $_GET['from'] ?? date('Y-m-01');
    $to = $_GET['to'] ?? date('Y-m-d');
    $decision = $_GET['decision'] ?? 'all';
    $decisions = ['all'=>'All decisions', 'accepted'=>'Accepted', 'rejected'=>'Rejected', 'conditional'=>'Conditional hold'];
    if (!is_string($from) || !is_string($to) || str_contains($from.$to, "\0")
        || !valid_iso_date($from) || !valid_iso_date($to) || $from > $to
        || !is_string($decision) || !isset($decisions[$decision])) {
        flash('Choose a valid inspection date range and decision filter.', 'error');
        go($path);
    }

    $source = ' FROM goods_receipt_inspections q
                JOIN goods_receipt_items i ON i.id = q.goods_receipt_item_id
                JOIN goods_receipts g ON g.id = i.goods_receipt_id
                JOIN purchase_orders p ON p.id = g.purchase_order_id
                JOIN offices o ON o.id = p.office_id';
    $filters = ' WHERE q.inspected_on BETWEEN ? AND ?';
    $args = [$from, $to];
    [$office, $region] = scope();
    if ($office !== null) {
        $filters .= ' AND p.office_id = ?';
        $args[] = $office;
    } elseif ($region !== null) {
        $filters .= ' AND (p.office_id = ? OR o.region_id = ?)';
        array_push($args, $region, $region);
    }

    if ($path !== 'quality-reports') {
        show_quality_analytics($pdo, $path, $source, $filters, $args, ['from'=>$from, 'to'=>$to]);
    }

    $query = $pdo->prepare('SELECT q.decision, COUNT(*) AS decision_count'.$source.$filters.' GROUP BY q.decision');
    $query->execute($args);
    $counts = ['accepted'=>0, 'rejected'=>0, 'conditional'=>0];
    foreach ($query->fetchAll() as $row) {
        $counts[$row['decision']] = (int)$row['decision_count'];
    }

    if ($decision !== 'all') {
        $filters .= ' AND q.decision = ?';
        $args[] = $decision;
    }
    $sql = 'SELECT q.inspected_on, o.name AS office, v.name AS vendor, p.po_number, g.id AS receipt_id,
                   g.receipt_number, pr.sku, pr.name AS product, i.batch_number, q.quantity, pr.unit,
                   q.decision, q.defect_type, q.severity, q.comments, u.name AS inspector'.
           $source.
           ' JOIN vendors v ON v.id = p.vendor_id
             JOIN purchase_order_items oi ON oi.id = i.purchase_order_item_id
             JOIN products pr ON pr.id = oi.product_id
             JOIN users u ON u.id = q.inspected_by'.
           $filters.' ORDER BY q.inspected_on DESC, q.id DESC';
    if (($_GET['format'] ?? '') === 'csv') {
        $query = $pdo->prepare($sql);
        $query->execute($args);
        download_quality_report($query, $decision === 'rejected' ? 'qc-rejections' : 'incoming-inspections',
            ['Inspection date','Office','Vendor','Purchase order','Goods receipt','SKU','Product','Batch',
                'Quantity','Unit','Decision','Defect','Severity','Comments','Inspector']);
    }

    $total = $decision === 'all' ? array_sum($counts) : $counts[$decision];
    $pageSize = 50;
    $lastPage = max(1, (int)ceil($total / $pageSize));
    $page = min($lastPage, max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
    $offset = ($page - 1) * $pageSize;
    $query = $pdo->prepare($sql.' LIMIT '.$pageSize.' OFFSET '.$offset);
    $query->execute($args);
    show_quality_report($query->fetchAll(), $counts, $decisions, ['from'=>$from, 'to'=>$to, 'decision'=>$decision], $page, $lastPage, $total);
    exit;
}

function show_quality_analytics(PDO $pdo, string $path, string $source, string $filters, array $args, array $dates): never
{
    if ($path === 'quality-defects') {
        $title = 'Defect trends';
        $columns = ['inspection_month'=>'Month', 'defect'=>'Defect type', 'severity'=>'Severity at first record',
            'affected_lines'=>'Affected receipt lines'];
        $note = 'Each defect type counts once per receipt line, in the month it was first documented.';
        $sql = "SELECT DATE_FORMAT(q.inspected_on, '%Y-%m') AS inspection_month, MIN(TRIM(q.defect_type)) AS defect,
                       COALESCE(q.severity, 'unspecified') AS severity, COUNT(*) AS affected_lines".
               $source.$filters.
               " AND TRIM(q.defect_type) <> ''
                 AND NOT EXISTS (
                     SELECT 1 FROM goods_receipt_inspections earlier
                     WHERE earlier.goods_receipt_item_id = q.goods_receipt_item_id
                       AND LOWER(TRIM(earlier.defect_type)) = LOWER(TRIM(q.defect_type))
                       AND (earlier.inspected_on < q.inspected_on OR (earlier.inspected_on = q.inspected_on AND earlier.id < q.id))
                 )
                 GROUP BY inspection_month, LOWER(TRIM(q.defect_type)), q.severity
                 ORDER BY inspection_month DESC, affected_lines DESC, defect, severity";
    } else {
        $title = 'Vendor quality';
        $columns = ['vendor_code'=>'Vendor code', 'vendor'=>'Vendor', 'finalized_lines'=>'Final decisions', 'accepted_lines'=>'Accepted',
            'rejected_lines'=>'Rejected', 'acceptance_pct'=>'Accepted (%)', 'defective_lines'=>'With defects',
            'defect_pct'=>'With defects (%)', 'average_days'=>'Avg. days to final decision'];
        $note = 'Rates use final decisions in the selected period. Defect counts include defects on earlier holds. Turnaround runs from receipt date to final inspection date.';
        $sql = "SELECT results.vendor_code, results.vendor, results.finalized_lines, results.accepted_lines,
                       results.rejected_lines, ROUND(100 * results.accepted_lines / results.finalized_lines, 1) AS acceptance_pct,
                       results.defective_lines, ROUND(100 * results.defective_lines / results.finalized_lines, 1) AS defect_pct,
                       results.average_days
                FROM (
                    SELECT v.vendor_code, v.name AS vendor, COUNT(*) AS finalized_lines,
                           SUM(q.decision = 'accepted') AS accepted_lines, SUM(q.decision = 'rejected') AS rejected_lines,
                           SUM(EXISTS (
                               SELECT 1 FROM goods_receipt_inspections recorded
                               WHERE recorded.goods_receipt_item_id = q.goods_receipt_item_id
                                 AND recorded.id <= q.id AND TRIM(recorded.defect_type) <> ''
                           )) AS defective_lines,
                           ROUND(AVG(DATEDIFF(q.inspected_on, g.received_on)), 1) AS average_days".
                   $source.' JOIN vendors v ON v.id = p.vendor_id'.$filters.
                   " AND q.decision IN ('accepted', 'rejected')
                     GROUP BY v.id, v.vendor_code, v.name
                ) results ORDER BY results.vendor, results.vendor_code";
    }

    $query = $pdo->prepare($sql);
    $query->execute($args);
    if (($_GET['format'] ?? '') === 'csv') {
        download_quality_report($query, $path, array_values($columns));
    }

    $rows = $query->fetchAll();
    $dateQuery = http_build_query($dates);
    layout($title, function () use ($title, $rows, $columns, $note, $dates, $dateQuery, $path) {
        ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('quality-reports?'.$dateQuery))?>">Incoming inspection report</a>
            <?php if ($path === 'quality-defects'): ?>
                <a href="<?=e(url('quality-vendors?'.$dateQuery))?>">Vendor quality</a>
            <?php else: ?>
                <a href="<?=e(url('quality-defects?'.$dateQuery))?>">Defect trends</a>
            <?php endif; ?>
        </div>
        <div class="card formcard reportform">
            <form method="get" action="<?=e(url($path))?>">
                <label>Inspection from<input type="date" name="from" value="<?=e($dates['from'])?>" required></label>
                <label>Inspection through<input type="date" name="to" value="<?=e($dates['to'])?>" required></label>
                <div><button class="btn">Apply dates</button></div>
            </form>
        </div>
        <div class="card">
            <div class="section">
                <div><h3><?=e($title)?></h3><p><?=e($note)?></p></div>
                <a class="btn btn-light" href="<?=e(url($path.'?'.$dateQuery.'&format=csv'))?>">Export CSV</a>
            </div>
            <?php if (!$rows): ?>
                <p class="notice">No results for these dates in your office scope.</p>
            <?php else: ?>
                <div class="scroll">
                    <table>
                        <thead><tr>
                            <?php foreach ($columns as $label): ?><th scope="col"><?=e($label)?></th><?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <?php foreach (array_keys($columns) as $key): ?><td><?=e($row[$key] ?? '—')?></td><?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php
    });
    exit;
}

function download_quality_report(PDOStatement $query, string $filename, array $headers): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="jci-'.$filename.'.csv"');
    header('Cache-Control: private, no-store');
    $output = fopen('php://output', 'w');
    fputcsv($output, $headers, ',', '"', '');
    while ($row = $query->fetch()) {
        unset($row['receipt_id']);
        foreach ($row as &$value) {
            if (is_string($value) && preg_match('/\A(?:[\p{C}\s]*[=+\-@＝＋－＠]|[\r\n\t])/u', $value)) {
                $value = "'".$value;
            }
        }
        unset($value);
        fputcsv($output, $row, ',', '"', '');
    }
    fclose($output);
    exit;
}

function show_quality_report(array $rows, array $counts, array $decisions, array $filters, int $page, int $lastPage, int $total): void
{
    $finalDecisions = $counts['accepted'] + $counts['rejected'];
    $acceptanceRate = $finalDecisions ? number_format(100 * $counts['accepted'] / $finalDecisions, 1).'%' : '—';
    $rejectionRate = $finalDecisions ? number_format(100 * $counts['rejected'] / $finalDecisions, 1).'%' : '—';
    $dateQuery = http_build_query(['from'=>$filters['from'], 'to'=>$filters['to']]);
    layout('Incoming quality reports', function () use ($rows, $counts, $decisions, $filters, $page, $lastPage, $total, $acceptanceRate, $rejectionRate, $dateQuery) {
        ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('goods-receipts'))?>">Goods receipts</a>
            <a href="<?=e(url('quality-reports?'.http_build_query(array_replace($filters, ['decision'=>'rejected']))))?>">QC rejection report</a>
            <a href="<?=e(url('quality-defects?'.$dateQuery))?>">Defect trends</a>
            <a href="<?=e(url('quality-vendors?'.$dateQuery))?>">Vendor quality</a>
            <a href="<?=e(url('quality-capa'))?>">Corrective actions</a>
        </div>
        <div class="card formcard reportform">
            <form method="get" action="<?=e(url('quality-reports'))?>">
                <label>Inspection from<input type="date" name="from" value="<?=e($filters['from'])?>" required></label>
                <label>Inspection through<input type="date" name="to" value="<?=e($filters['to'])?>" required></label>
                <label>Decision<select name="decision">
                    <?php foreach ($decisions as $code=>$label): ?>
                        <option value="<?=e($code)?>" <?=$filters['decision'] === $code ? 'selected' : ''?>><?=e($label)?></option>
                    <?php endforeach; ?>
                </select></label>
                <div><button class="btn">Apply filters</button></div>
            </form>
        </div>
        <div class="card">
            <div class="section">
                <div>
                    <h3>Inspection outcomes for the selected dates</h3>
                    <p>Rates use final decisions only. Conditional holds appear separately.</p>
                </div>
            </div>
            <div class="scroll">
                <table>
                    <thead><tr><th>ACCEPTED</th><th>REJECTED</th><th>CONDITIONAL HOLD DECISIONS</th><th>ACCEPTANCE RATE</th><th>REJECTION RATE</th></tr></thead>
                    <tbody><tr>
                        <td><?=e($counts['accepted'])?></td>
                        <td><?=e($counts['rejected'])?></td>
                        <td><?=e($counts['conditional'])?></td>
                        <td><?=e($acceptanceRate)?></td>
                        <td><?=e($rejectionRate)?></td>
                    </tr></tbody>
                </table>
            </div>
        </div>
        <div class="card">
            <div class="section">
                <div>
                    <h3><?=$filters['decision'] === 'rejected' ? 'QC rejection report' : 'Incoming inspection report'?></h3>
                    <p><?=e($total)?> matching inspection decisions</p>
                </div>
                <a class="btn btn-light" href="<?=e(url('quality-reports?'.http_build_query($filters + ['format'=>'csv'])))?>">Export CSV</a>
            </div>
            <?php if (!$rows): ?>
                <p class="notice">No inspection decisions match these filters in your office scope.</p>
            <?php else: ?>
                <div class="scroll">
                    <table>
                        <thead><tr><th>DATE</th><th>OFFICE</th><th>SUPPLIER</th><th>RECEIPT / PO</th><th>PRODUCT / BATCH</th><th>QUANTITY</th><th>DECISION</th><th>DEFECT / SEVERITY</th><th>COMMENTS</th><th>INSPECTOR</th></tr></thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?=e($row['inspected_on'])?></td>
                                    <td><?=e($row['office'])?></td>
                                    <td><?=e($row['vendor'])?></td>
                                    <td><a href="<?=e(url('goods-receipt?id='.$row['receipt_id']))?>"><?=e($row['receipt_number'])?></a><br><?=e($row['po_number'])?></td>
                                    <td><?=e($row['sku'].' · '.$row['product'])?><br><?=e($row['batch_number'])?></td>
                                    <td><?=e($row['quantity'].' '.$row['unit'])?></td>
                                    <td><?=e($decisions[$row['decision']])?></td>
                                    <td><?=e($row['defect_type'] ?: '—')?><?php if ($row['severity']): ?><br><?=e(ucfirst($row['severity']))?><?php endif; ?></td>
                                    <td><?=e($row['comments'] ?: '—')?></td>
                                    <td><?=e($row['inspector'])?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($lastPage > 1): ?>
                    <nav class="report-pagination" aria-label="Inspection report pages">
                        <?php if ($page > 1): ?><a class="btn btn-light" href="<?=e(url('quality-reports?'.http_build_query($filters + ['page'=>$page-1])))?>">Previous</a><?php endif; ?>
                        <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                        <?php if ($page < $lastPage): ?><a class="btn btn-light" href="<?=e(url('quality-reports?'.http_build_query($filters + ['page'=>$page+1])))?>">Next</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    });
}
