<?php
declare(strict_types=1);

function enterprise_datasets(): array
{
    return [
        'revenue'=>['Revenue by office and month','sales',['Month','Office code','Office','Invoices','Taxable sales','GST','Invoice total']],
        'product-sales'=>['Sales by product and month','sales',['Month','Office code','Office','SKU','Product','Unit','Quantity','Taxable sales','GST','Line total']],
        'stock'=>['Stock balances and aging by office','inventory',['Office code','Office','SKU','Product','Unit','On hand','Aged over 90 days','Aged over 180 days','Unaged','Indicative stock value']],
        'movement'=>['Inventory movements','inventory',['Date','Office code','Office','SKU','Product','Unit','Movement','Quantity in','Quantity out','Balance']],
        'workflow-sla'=>['Completed approval SLA performance','workflow',['Month','Office code','Office','Workflow code','Workflow','SLA hours','Completed','Within SLA','Breached','Average hours']],
        'quotations'=>['Quotation outcomes by office and month','sales',['Month','Office code','Office','Quotations','Approved','Returned','Open valid quotations','Quoted total','Approved total']],
        'procurement'=>['Released procurement spend','procurement',['Month','Office code','Office','Purchase orders','Subtotal','Tax','Released amount']],
    ];
}

function workflow_sla_report_query(string $from, string $to, bool $scoped): array
{
    // Use the recorded beginning of each stage. A reopened approval starts a new cycle.
    $sources = [
        'pr_dpc'=>"SELECT r.office_id,
                    COALESCE((SELECT MAX(s.created_at) FROM requisition_events s WHERE s.requisition_id=r.id
                              AND s.event='reassigned' AND s.id<e.id),r.created_at) AS entered_at,e.created_at AS completed_at
                   FROM requisition_events e JOIN requisitions r ON r.id=e.requisition_id
                   WHERE e.event IN ('approved_level_3','rejected_level_3')",
        'pr_region'=>"SELECT r.office_id,
                    COALESCE((SELECT MAX(s.created_at) FROM requisition_events s WHERE s.requisition_id=r.id
                              AND s.event IN ('approved_level_3','reassigned') AND s.id<e.id),r.created_at) AS entered_at,e.created_at AS completed_at
                   FROM requisition_events e JOIN requisitions r ON r.id=e.requisition_id
                   WHERE e.event IN ('approved_level_2','rejected_level_2')",
        'pr_head'=>"SELECT r.office_id,
                    COALESCE((SELECT MAX(s.created_at) FROM requisition_events s WHERE s.requisition_id=r.id
                              AND s.event IN ('approved_level_2','reassigned') AND s.id<e.id),r.created_at) AS entered_at,e.created_at AS completed_at
                   FROM requisition_events e JOIN requisitions r ON r.id=e.requisition_id
                   WHERE e.event IN ('approved_level_1','rejected_level_1')",
        'purchase_order'=>"SELECT p.office_id,
                            (SELECT MAX(s.created_at) FROM purchase_order_events s WHERE s.purchase_order_id=p.id
                             AND s.event='submitted' AND s.id<e.id) AS entered_at,e.created_at AS completed_at
                           FROM purchase_order_events e JOIN purchase_orders p ON p.id=e.purchase_order_id
                           WHERE e.event IN ('approved','rejected')",
        'delegation'=>"SELECT u.office_id,d.created_at AS entered_at,d.decided_at AS completed_at
                      FROM procurement_delegations d JOIN users u ON u.id=d.delegator_id WHERE d.decided_at IS NOT NULL",
        'sales_quotation'=>"SELECT q.office_id,
                            (SELECT MAX(s.created_at) FROM audit_logs s WHERE s.entity_type='sales_quotation'
                             AND s.entity_id=q.id AND s.action='quotation_submitted' AND s.id<a.id) AS entered_at,
                            a.created_at AS completed_at
                           FROM audit_logs a JOIN sales_quotations q ON q.id=a.entity_id
                           WHERE a.entity_type='sales_quotation' AND a.action IN ('quotation_approved','quotation_returned')",
        'quality_inspection'=>"SELECT p.office_id,
                                COALESCE((SELECT MAX(s.created_at) FROM goods_receipt_inspections s
                                          WHERE s.goods_receipt_item_id=i.id AND s.decision='conditional' AND s.id<q.id),g.created_at) AS entered_at,
                                q.created_at AS completed_at
                               FROM goods_receipt_inspections q JOIN goods_receipt_items i ON i.id=q.goods_receipt_item_id
                               JOIN goods_receipts g ON g.id=i.goods_receipt_id JOIN purchase_orders p ON p.id=g.purchase_order_id",
        'stock_adjustment'=>"SELECT office_id,created_at AS entered_at,decided_at AS completed_at
                             FROM inventory_adjustments WHERE decided_at IS NOT NULL",
        'stock_verification'=>"SELECT office_id,created_at AS entered_at,decided_at AS completed_at
                               FROM inventory_verifications WHERE decided_at IS NOT NULL",
        'stock_transfer'=>"SELECT source_office_id AS office_id,created_at AS entered_at,approved_at AS completed_at
                           FROM inventory_transfers WHERE approved_at IS NOT NULL",
    ];
    foreach (['customer'=>'customers','vendor'=>'vendors'] as $prefix=>$partyKind) {
        foreach (['verification'=>['submitted','verified'],'approval'=>['verified','approved']] as $stage=>[$entry,$decision]) {
            $sources[$prefix.'_'.$stage]="SELECT h.office_id,
                  (SELECT MAX(e.created_at) FROM party_history e WHERE e.kind=h.kind AND e.record_id=h.record_id
                   AND e.action='$entry' AND e.id<h.id) AS entered_at,h.created_at AS completed_at
                  FROM party_history h WHERE h.kind='$partyKind'
                  AND (h.action='$decision' OR (h.action='rejected' AND JSON_UNQUOTE(JSON_EXTRACT(h.changes_json,'$.onboarding_status.old'))='$entry'))";
        }
    }
    $parts = [];
    $args = [];
    foreach (workflow_sources() as $kind=>[$label,$module]) {
        if (!isset($sources[$kind]) || ($scoped && !can_access($module))) { continue; }
        $parts[] = "SELECT ? AS kind,? AS workflow,d.office_id,d.entered_at,d.completed_at
                    FROM (".$sources[$kind].") d
                    WHERE d.completed_at>=? AND d.completed_at<=CONCAT(?,' 23:59:59') AND d.completed_at>=d.entered_at";
        array_push($args,$kind,$label,$from,$to);
    }
    if (!$parts) {
        $parts[] = 'SELECT NULL AS kind,NULL AS workflow,NULL AS office_id,NULL AS entered_at,NULL AS completed_at WHERE 1=0';
    }
    $slaSql = workflow_stage_sla_sql('d.kind','d.entered_at','w.sla_hours');
    $sql = 'SELECT DATE_FORMAT(c.completed_at,\'%Y-%m\') AS period,o.code AS office_code,o.name AS office,c.kind,c.workflow,
                   c.sla_hours,COUNT(*) AS completed,
                   SUM(TIMESTAMPDIFF(MINUTE,c.entered_at,c.completed_at)<c.sla_hours*60) AS within_sla,
                   SUM(TIMESTAMPDIFF(MINUTE,c.entered_at,c.completed_at)>=c.sla_hours*60) AS breached,
                   ROUND(AVG(TIMESTAMPDIFF(SECOND,c.entered_at,c.completed_at))/3600,2) AS average_hours
            FROM (SELECT d.*,'.$slaSql.' AS sla_hours FROM ('.implode(' UNION ALL ',$parts).') d
                  LEFT JOIN workflow_rules w ON w.kind COLLATE utf8mb4_unicode_ci=d.kind) c JOIN offices o ON o.id=c.office_id WHERE 1=1';
    if ($scoped) {
        $sql .= workflow_scope_filter('o.id','o.region_id',$args);
    }
    $sql .= ' GROUP BY period,o.id,o.code,o.name,c.kind,c.workflow,c.sla_hours ORDER BY period DESC,o.code,c.kind,c.sla_hours';
    return [$sql,$args];
}

function can_view_enterprise_dataset(string $module): bool
{
    return $module==='workflow' ? can_view_workflow() : can_access($module);
}

function enterprise_report_query(string $dataset, string $from, string $to, bool $scoped): array
{
    if ($dataset==='workflow-sla') { return workflow_sla_report_query($from,$to,$scoped); }
    $args = $dataset === 'stock' ? [] : [$from,$to];
    $scopeSql = $scoped ? workflow_scope_filter('o.id','o.region_id',$args) : '';
    $sql = match ($dataset) {
        'revenue'=>
            "SELECT DATE_FORMAT(i.invoice_date,'%Y-%m') AS period,o.code AS office_code,o.name AS office,
                    COUNT(*) AS invoices,SUM(i.subtotal) AS taxable_sales,
                    SUM(i.total_cgst+i.total_sgst+i.total_igst) AS gst,SUM(i.net_payable) AS total
             FROM sales_invoices i JOIN offices o ON o.id=i.office_id
             WHERE i.invoice_date BETWEEN ? AND ?".$scopeSql.
            ' GROUP BY period,o.id,o.code,o.name ORDER BY period DESC,o.code',
        'product-sales'=>
            "SELECT DATE_FORMAT(i.invoice_date,'%Y-%m') AS period,o.code AS office_code,o.name AS office,
                    p.sku,p.name AS product,p.unit,SUM(l.quantity) AS quantity,SUM(l.taxable_amount) AS taxable_sales,
                    SUM(l.gst_amount) AS gst,SUM(l.total_amount) AS total
             FROM sales_invoices i JOIN offices o ON o.id=i.office_id JOIN sales_invoice_items l ON l.invoice_id=i.id
             JOIN products p ON p.id=l.product_id WHERE i.invoice_date BETWEEN ? AND ?".$scopeSql.
            ' GROUP BY period,o.id,o.code,o.name,p.id,p.sku,p.name,p.unit ORDER BY period DESC,o.code,p.sku',
        'stock'=>
            "SELECT o.code AS office_code,o.name AS office,p.sku,p.name AS product,p.unit,s.quantity AS on_hand,
                    COALESCE(b.aged_90,0) AS aged_90,COALESCE(b.aged_180,0) AS aged_180,COALESCE(b.unaged,0) AS unaged,
                    ROUND(s.quantity*p.unit_price,2) AS catalogue_value
             FROM product_stock s JOIN offices o ON o.id=s.office_id JOIN products p ON p.id=s.product_id
             LEFT JOIN (
                 SELECT office_id,product_id,
                        SUM(CASE WHEN received_on<CURDATE()-INTERVAL 90 DAY THEN quantity_on_hand ELSE 0 END) AS aged_90,
                        SUM(CASE WHEN received_on<CURDATE()-INTERVAL 180 DAY THEN quantity_on_hand ELSE 0 END) AS aged_180,
                        SUM(CASE WHEN received_on IS NULL THEN quantity_on_hand ELSE 0 END) AS unaged
                 FROM inventory_batches WHERE quantity_on_hand>0 GROUP BY office_id,product_id
             ) b ON b.office_id=s.office_id AND b.product_id=s.product_id WHERE 1=1".$scopeSql.
            ' ORDER BY o.code,p.sku',
        'movement'=>
            "SELECT DATE(m.created_at) AS movement_date,o.code AS office_code,o.name AS office,p.sku,p.name AS product,p.unit,
                    m.movement_type,m.quantity_in,m.quantity_out,m.balance_after
             FROM stock_movements m JOIN offices o ON o.id=m.office_id JOIN products p ON p.id=m.product_id
             WHERE m.created_at>=? AND m.created_at<=CONCAT(?,' 23:59:59')".$scopeSql.' ORDER BY m.created_at DESC,m.id DESC',
        'quotations'=>
            "SELECT DATE_FORMAT(q.quoted_on,'%Y-%m') AS period,o.code AS office_code,o.name AS office,
                    COUNT(*) AS quotations,SUM(q.status='approved') AS approved,SUM(q.status='returned') AS returned,
                    SUM(q.status IN ('draft','submitted') AND q.valid_until>=CURDATE()) AS open_valid,
                    SUM(q.total_amount) AS quoted_total,SUM(IF(q.status='approved',q.total_amount,0)) AS approved_total
             FROM sales_quotations q JOIN offices o ON o.id=q.office_id WHERE q.quoted_on BETWEEN ? AND ?".$scopeSql.
            ' GROUP BY period,o.id,o.code,o.name ORDER BY period DESC,o.code',
        'procurement'=>
            "SELECT DATE_FORMAT(p.released_at,'%Y-%m') AS period,o.code AS office_code,o.name AS office,
                    COUNT(*) AS purchase_orders,SUM(p.subtotal) AS subtotal,SUM(p.tax_amount) AS tax,SUM(p.total_amount) AS total
             FROM purchase_orders p JOIN offices o ON o.id=p.office_id WHERE p.status='released'
               AND p.released_at>=? AND p.released_at<=CONCAT(?,' 23:59:59')".$scopeSql.
            ' GROUP BY period,o.id,o.code,o.name ORDER BY period DESC,o.code',
    };
    return [$sql,$args];
}

function enterprise_dates(): array
{
    $from = $_GET['from'] ?? date('Y-m-01');
    $to = $_GET['to'] ?? date('Y-m-d');
    if (!is_string($from) || !is_string($to) || str_contains($from.$to,"\0")
        || !valid_iso_date($from) || !valid_iso_date($to) || $from > $to) {
        throw new DomainException('Enter a valid reporting date range.');
    }
    return [$from,$to];
}

function enterprise_kpis(PDO $pdo, string $from, string $to): array
{
    $cards = [];
    if (can_access('sales')) {
        $salesSql = 'SELECT COALESCE(SUM(i.net_payable),0) FROM sales_invoices i JOIN offices o ON o.id=i.office_id
                     WHERE i.invoice_date BETWEEN ? AND ?';
        $args = [$from,$to];
        $salesSql .= workflow_scope_filter('o.id','o.region_id',$args);
        $query = $pdo->prepare($salesSql);
        $query->execute($args);
        $revenue = (float)$query->fetchColumn();
        $start = new DateTimeImmutable($from);
        $days = $start->diff(new DateTimeImmutable($to))->days + 1;
        $args[0] = $start->modify('-'.$days.' days')->format('Y-m-d');
        $args[1] = $start->modify('-1 day')->format('Y-m-d');
        $query->execute($args);
        $previous = (float)$query->fetchColumn();
        $cards[] = ['Invoiced sales','₹'.number_format($revenue,2),'revenue'];
        $cards[] = ['Sales growth vs previous equal period',$previous>0 ? number_format(100*($revenue-$previous)/$previous,1).'%' : '—','revenue'];
    }
    if (can_access('procurement')) {
        $args = [$from,$to];
        $sql = "SELECT COALESCE(SUM(p.total_amount),0) FROM purchase_orders p JOIN offices o ON o.id=p.office_id
                WHERE p.status='released' AND p.released_at>=? AND p.released_at<=CONCAT(?,' 23:59:59')";
        $sql .= workflow_scope_filter('o.id','o.region_id',$args);
        $query = $pdo->prepare($sql);
        $query->execute($args);
        $cards[] = ['Released purchase orders','₹'.number_format((float)$query->fetchColumn(),2),'procurement'];
    }
    if (can_access('inventory')) {
        $args = [];
        $sql = 'SELECT COALESCE(SUM(s.quantity*p.unit_price),0) FROM product_stock s JOIN products p ON p.id=s.product_id
                JOIN offices o ON o.id=s.office_id WHERE 1=1';
        $sql .= workflow_scope_filter('o.id','o.region_id',$args);
        $query = $pdo->prepare($sql);
        $query->execute($args);
        $cards[] = ['Current stock at catalogue price','₹'.number_format((float)$query->fetchColumn(),2),'stock'];
    }
    if (can_access('finance')) {
        [$ledger,$args]=receivable_ledger_sql($to);
        $receivables=$pdo->prepare('SELECT COALESCE(SUM(outstanding),0) FROM ('.$ledger.') balances WHERE outstanding>0');
        $receivables->execute($args);
        $cards[]=['Recorded outstanding receivables','₹'.number_format((float)$receivables->fetchColumn(),2),'receivables'];
    }
    $pending = workflow_pending($pdo);
    if (can_view_workflow()) {
        $cards[] = ['Current pending approvals',count($pending),null];
        $cards[] = ['Current overdue approvals',count(array_filter($pending,static fn($row)=>$row['overdue'])),null];
    }
    return $cards;
}

function handle_bi_credentials(PDO $pdo, string $path, string $method): void
{
    if ($path!=='bi-access') { return; }
    role('ADMIN');
    $loopback = in_array($_SERVER['REMOTE_ADDR'] ?? '',['127.0.0.1','::1','::ffff:127.0.0.1'],true);
    if (!$loopback && ($_SERVER['HTTPS'] ?? '')!=='on') {
        http_response_code(403);
        exit('HTTPS required to manage Power BI access.');
    }
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? '';
        if (!in_array($action,['rotate','disable'],true)) {
            http_response_code(400);
            exit('Unsupported credential action.');
        }
        $token=$action==='rotate' ? bin2hex(random_bytes(32)) : '';
        $pdo->beginTransaction();
        try {
            set_enterprise_setting($pdo,'power_bi_password_hash',$token==='' ? '' : password_hash($token,PASSWORD_DEFAULT));
            set_enterprise_setting($pdo,'power_bi_auth_mode',$action==='rotate' ? 'managed' : 'disabled');
            audit($pdo,$action==='rotate' ? 'bi_credential_rotated' : 'bi_access_disabled','reporting_security',null);
            $pdo->commit();
            unset($_SESSION['new_bi_token']);
            if ($token!=='') { $_SESSION['new_bi_token']=$token; }
            go('bi-access');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $error;
        }
    }
    if ($method!=='GET') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    header('Cache-Control: private, no-store');
    $token=$_SESSION['new_bi_token'] ?? null;
    unset($_SESSION['new_bi_token']);
    $mode=enterprise_setting($pdo,'power_bi_auth_mode','config');
    if ($token && ($mode!=='managed' || !password_verify($token,enterprise_setting($pdo,'power_bi_password_hash')))) { $token=null; }
    layout('Power BI access',function () use ($token,$mode) {
        ?><div class="procurement-shortcuts"><a href="<?=e(url('enterprise-reports'))?>">Executive reporting</a></div>
        <div class="card formcard"><div class="section"><div><h3>Reporting feed credentials</h3>
            <p>Power BI uses Basic authentication with username <strong>powerbi</strong>. This credential grants access to reporting data for all offices.</p>
            <p>Credential mode <?=e(match ($mode) {'managed'=>'Managed in JCI JDP','disabled'=>'Disabled',default=>'Local configuration'})?>.</p>
        </div></div>
        <?php if ($token): ?><label class="wide">New Power BI password<input type="text" value="<?=e($token)?>" readonly></label>
            <p class="notice">Copy this password into the Power BI credential prompt. It appears here once.</p><?php endif; ?>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <div class="actions wide">
                <button class="btn" name="action" value="rotate">Generate new password</button>
                <button class="btn btn-light" name="action" value="disable">Disable data feed</button>
            </div>
        </form>
        </div><?php
    });
    exit;
}

function handle_enterprise_reporting(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['enterprise-reports','bi-feed'],true)) { return; }
    $bi = $path === 'bi-feed';
    if ($bi) {
        global $config;
        $mode=enterprise_setting($pdo,'power_bi_auth_mode','config');
        $secret=(string)($config['power_bi_key'] ?? '');
        $managedHash=$mode==='managed' ? enterprise_setting($pdo,'power_bi_password_hash') : '';
        if (!in_array($mode,['managed','config'],true) || ($mode==='managed' && $managedHash==='') || ($mode==='config' && strlen($secret)<32)) {
            http_response_code(404);
            exit;
        }
        $loopback = in_array($_SERVER['REMOTE_ADDR'] ?? '',['127.0.0.1','::1','::ffff:127.0.0.1'],true);
        if (!$loopback && ($_SERVER['HTTPS'] ?? '')!=='on') {
            http_response_code(403);
            exit('HTTPS required.');
        }
        $password=(string)($_SERVER['PHP_AUTH_PW'] ?? '');
        $valid=$mode==='managed' ? password_verify($password,$managedHash) : hash_equals($secret,$password);
        if (($_SERVER['PHP_AUTH_USER'] ?? '')!=='powerbi' || !$valid) {
            header('WWW-Authenticate: Basic realm="JCI Power BI"');
            http_response_code(401);
            exit;
        }
    } else {
        require_access('reports');
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit;
    }

    $datasets = enterprise_datasets();
    if ($bi && !isset($_GET['dataset'])) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode(['datasets'=>array_keys($datasets)],JSON_THROW_ON_ERROR);
        exit;
    }
    $dataset = $_GET['dataset'] ?? ($bi ? '' : 'executive');
    try {
        [$from,$to] = enterprise_dates();
        if (!is_string($dataset) || (!isset($datasets[$dataset]) && ($bi || $dataset !== 'executive'))) {
            throw new DomainException('Choose a valid dataset.');
        }
    } catch (DomainException $error) {
        if ($bi) {
            http_response_code(400);
            exit($error->getMessage());
        }
        flash($error->getMessage(),'error');
        go('enterprise-reports');
    }
    if (!$bi && isset($datasets[$dataset])) {
        if (!can_view_enterprise_dataset($datasets[$dataset][1])) { http_response_code(403); exit('Dataset access is required.'); }
    }

    $params = ['dataset'=>$dataset,'from'=>$from,'to'=>$to];
    $cards = $rows = [];
    $lastPage = 1;
    $page = max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1);
    if ($dataset==='executive') {
        $cards = enterprise_kpis($pdo,$from,$to);
    } else {
        [$sql,$args] = enterprise_report_query($dataset,$from,$to,!$bi);
        if (!$bi && ($_GET['format'] ?? '')==='csv') {
            $query = $pdo->prepare($sql);
            $query->execute($args);
            download_quality_report($query,$dataset,$datasets[$dataset][2]);
        }
        $limit = $bi ? 1000 : 50;
        $countQuery = $pdo->prepare('SELECT COUNT(*) FROM ('.$sql.') dataset_rows');
        $countQuery->execute($args);
        $lastPage = max(1,(int)ceil((int)$countQuery->fetchColumn()/$limit));
        $page = $bi ? min($page,$lastPage+1) : min($page,$lastPage);
        $query = $pdo->prepare($sql.' LIMIT '.$limit.' OFFSET '.(($page-1)*$limit));
        $query->execute($args);
        $rows = $query->fetchAll();
        if ($bi) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            $columns = [];
            for ($column=0; $column<$query->columnCount(); $column++) {
                $columns[] = $query->getColumnMeta($column)['name'];
            }
            echo json_encode(['dataset'=>$dataset,'from'=>$from,'to'=>$to,'page'=>$page,
                'next_page'=>$page<$lastPage ? $page+1 : null,'columns'=>$columns,'data'=>$rows],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
    }
    render_enterprise_reporting($datasets,$params,$cards,$rows,$page,$lastPage);
    exit;
}

function render_enterprise_reporting(array $datasets, array $params, array $cards, array $rows, int $page, int $lastPage): void
{
    $current = $params['dataset'];
    layout($current==='executive' ? 'Executive dashboard' : $datasets[$current][0],function () use ($datasets,$params,$cards,$rows,$page,$lastPage,$current) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('reports'))?>">Operational reports</a>
            <?php if (can('ADMIN')): ?>
                <a href="<?=e(url('bi-access'))?>">Power BI access</a>
                <a href="<?=e(url('operations-status'))?>">Operations status</a>
            <?php endif; ?>
            <?php if (can_access('inventory')): ?><a href="<?=e(url('inventory-accuracy'))?>">Inventory accuracy</a><?php endif; ?>
            <?php if (can_access('quality') || can_access('procurement')): ?><a href="<?=e(url('quality-reports'))?>">Quality reports</a><?php endif; ?>
        </div>
        <div class="card formcard reportform">
            <form method="get">
                <label>Report<select name="dataset">
                    <option value="executive">Executive dashboard</option>
                    <?php foreach ($datasets as $key=>[$title,$module]): if (!can_view_enterprise_dataset($module)) continue; ?>
                        <option value="<?=e($key)?>" <?=$current===$key ? 'selected' : ''?>><?=e($title)?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>From<input type="date" name="from" value="<?=e($params['from'])?>" required></label>
                <label>Through<input type="date" name="to" value="<?=e($params['to'])?>" required></label>
                <div><button class="btn">Apply filters</button></div>
            </form>
        </div>
        <div class="card">
            <?php if ($current==='executive'): ?>
                <div class="section"><div><h3>Executive KPIs</h3><p>Stock and approval counts reflect current balances. Revenue and released purchasing use the selected dates.</p></div></div>
                <div class="scroll"><table><thead><tr><th>METRIC</th><th>VALUE</th></tr></thead><tbody>
                    <?php if (!$cards): ?><tr><td colspan="2">No KPI datasets are available to your role.</td></tr><?php endif; ?>
                    <?php foreach ($cards as [$label,$value,$dataset]): ?><tr>
                        <td><a href="<?=e(url(match ($dataset) {
                            null=>'workflow-monitor',
                            'receivables'=>'receivables?'.http_build_query(['as_of'=>$params['to']]),
                            default=>'enterprise-reports?'.http_build_query(array_replace($params,['dataset'=>$dataset]))
                        }))?>"><?=e($label)?></a></td>
                        <td><?=e($value)?></td>
                    </tr><?php endforeach; ?>
                </tbody></table></div>
            <?php else: ?>
                <div class="section"><div><h3><?=e($datasets[$current][0])?></h3>
                    <?php if ($current==='workflow-sla'): ?><p>Completed decisions are grouped by completion month. Timeliness uses the SLA governing each stage at its start. The original configured SLA is the baseline for records created before policy tracking. Stages without a recorded start are excluded.</p><?php endif; ?>
                    <?php if ($current==='quotations'): ?><p>Quotations are grouped by original quotation date and show their current outcome.</p><?php endif; ?>
                    <?php if ($current==='stock'): ?><p>Stock is a current snapshot. The value uses catalogue prices. The over-90-day column includes the over-180-day quantity.</p><?php endif; ?>
                    </div><a class="btn btn-light" href="<?=e(url('enterprise-reports?'.http_build_query($params+['format'=>'csv'])))?>">Export CSV</a>
                </div>
                <?php if (!$rows): ?><p class="notice">No records match this report in your office scope.</p><?php else: ?>
                    <div class="scroll"><table><thead><tr>
                        <?php foreach ($datasets[$current][2] as $header): ?><th scope="col"><?=e($header)?></th><?php endforeach; ?>
                    </tr></thead><tbody>
                        <?php foreach ($rows as $row): ?><tr><?php foreach ($row as $value): ?><td><?=e($value)?></td><?php endforeach; ?></tr><?php endforeach; ?>
                    </tbody></table></div>
                    <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Report pages">
                        <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('enterprise-reports?'.http_build_query($params+['page'=>$page-1])))?>">Previous</a><?php endif; ?>
                        <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                        <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url('enterprise-reports?'.http_build_query($params+['page'=>$page+1])))?>">Next</a><?php endif; ?>
                    </nav><?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div><?php
    });
}
