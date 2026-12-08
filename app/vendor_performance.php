<?php
declare(strict_types=1);

function vendor_performance_criteria(): array
{
    return ['price'=>'Price','delivery'=>'Delivery','quality'=>'Quality','response'=>'RFQ responses'];
}

function vendor_performance_weights(PDO $pdo): array
{
    $defaults=array_fill_keys(array_keys(vendor_performance_criteria()),25);
    $configured=json_decode(enterprise_setting($pdo,'vendor_performance_weights'),true);
    if (!is_array($configured) || array_keys($configured)!==array_keys($defaults)
        || array_filter($configured,static fn($value)=>!is_int($value) || $value<1 || $value>100)
        || array_sum($configured)!==100) {
        return $defaults;
    }
    return $configured;
}

function save_vendor_performance_weights(PDO $pdo,array $input): void
{
    $weights=[];
    foreach (vendor_performance_criteria() as $key=>$label) {
        $value=filter_var($input[$key] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
        if ($value===false) { throw new DomainException('Give each scoring criterion a whole-number weight greater than zero.'); }
        $weights[$key]=$value;
    }
    if (array_sum($weights)!==100) { throw new DomainException('Weights must total 100%.'); }
    $pdo->beginTransaction();
    try {
        $before=vendor_performance_weights($pdo);
        set_enterprise_setting($pdo,'vendor_performance_weights',json_encode($weights,JSON_THROW_ON_ERROR));
        audit($pdo,'vendor_score_weights_saved','vendor_performance',null,['old'=>$before,'new'=>$weights]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function vendor_performance_observations(string $type): string
{
    return match ($type) {
        'price'=>
            "SELECT q.vendor_id,f.office_id,a.created_at AS observed_on,
                    CAST(JSON_UNQUOTE(JSON_EXTRACT(a.details_json,'$.eligible_quote_count')) AS UNSIGNED) AS offer_count,
                    JSON_UNQUOTE(JSON_EXTRACT(a.details_json,'$.lowest_quote_id')) AS lowest_quote_id,
                    COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(a.details_json,'$.lowest_quote_total')) AS DECIMAL(20,2)),low_bid.amount) AS lowest_total,
                    COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(a.details_json,'$.selected_quote_total')) AS DECIMAL(20,2)),chosen_bid.amount) AS selected_total,
                    q.id AS quote_id
             FROM audit_logs a JOIN supplier_quotations q ON q.id=a.entity_id
             JOIN rfqs f ON f.id=q.rfq_id
             LEFT JOIN (
                 SELECT l.quotation_id,SUM(l.unit_price*r.quantity+ROUND(l.unit_price*r.quantity*l.gst_rate/100,2)) AS amount
                 FROM supplier_quotation_items l JOIN requisition_items r ON r.id=l.requisition_item_id GROUP BY l.quotation_id
             ) chosen_bid ON chosen_bid.quotation_id=q.id
             LEFT JOIN supplier_quotations baseline ON baseline.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(a.details_json,'$.lowest_quote_id')) AS UNSIGNED)
                                                       AND baseline.rfq_id=q.rfq_id
             LEFT JOIN (
                 SELECT l.quotation_id,SUM(l.unit_price*r.quantity+ROUND(l.unit_price*r.quantity*l.gst_rate/100,2)) AS amount
                 FROM supplier_quotation_items l JOIN requisition_items r ON r.id=l.requisition_item_id GROUP BY l.quotation_id
             ) low_bid ON low_bid.quotation_id=baseline.id
             WHERE a.entity_type='supplier_quotation' AND a.action='award' AND q.status='selected' AND f.status='awarded'
               AND a.id=(SELECT MIN(e.id) FROM audit_logs e WHERE e.entity_type='supplier_quotation' AND e.action='award' AND e.entity_id=q.id)",
        'delivery'=>
            "SELECT p.vendor_id,p.office_id,p.delivery_date AS observed_on,i.quantity,
                    COALESCE((
                        SELECT SUM(d.quantity_accepted) FROM goods_receipt_items d JOIN goods_receipts g ON g.id=d.goods_receipt_id
                        WHERE d.purchase_order_item_id=i.id AND g.received_on<=p.delivery_date AND g.created_at<=CONCAT(?,' 23:59:59')
                          AND NOT EXISTS (SELECT 1 FROM goods_receipt_inspections x
                                          WHERE x.goods_receipt_item_id=d.id AND x.decision='accepted' AND x.created_at>CONCAT(?,' 23:59:59'))
                    ),0) AS on_time_quantity
             FROM purchase_orders p JOIN purchase_order_items i ON i.purchase_order_id=p.id
             WHERE p.status='released' AND p.delivery_date<CURDATE() AND i.quantity>0",
        'quality'=>
            "SELECT p.vendor_id,p.office_id,q.inspected_on AS observed_on,q.decision
             FROM goods_receipt_inspections q JOIN goods_receipt_items i ON i.id=q.goods_receipt_item_id
             JOIN goods_receipts g ON g.id=i.goods_receipt_id JOIN purchase_orders p ON p.id=g.purchase_order_id
             WHERE q.decision IN ('accepted','rejected') AND q.created_at<=CONCAT(?,' 23:59:59')",
        'response'=>
            "SELECT i.vendor_id,f.office_id,f.response_due_date AS observed_on,
                    IF(q.created_at>=i.invited_at AND q.created_at<=CONCAT(f.response_due_date,' 23:59:59'),1,0) AS on_time,
                    CASE WHEN q.created_at>=i.invited_at AND q.created_at<=CONCAT(?,' 23:59:59')
                         THEN TIMESTAMPDIFF(MINUTE,i.invited_at,q.created_at)/60.0 ELSE NULL END AS hours
             FROM rfq_vendors i JOIN rfqs f ON f.id=i.rfq_id
             LEFT JOIN supplier_quotations q ON q.rfq_id=i.rfq_id AND q.vendor_id=i.vendor_id
             WHERE f.status<>'cancelled' AND f.response_due_date<CURDATE() AND DATE(i.invited_at)<=f.response_due_date",
    };
}

function vendor_performance_metrics(PDO $pdo,array $ids,string $from,string $to): array
{
    if (!$ids) { return []; }
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $metrics=[];
    foreach (vendor_performance_criteria() as $type=>$label) {
        $args=match ($type) {'delivery'=>[$to,$to],'quality','response'=>[$to],default=>[]};
        $expression=match($type) {
            'price'=>"AVG(CASE WHEN m.selected_total=0 THEN 100 ELSE LEAST(100,100*m.lowest_total/m.selected_total) END)",
            'delivery'=>'AVG(LEAST(100,100*m.on_time_quantity/m.quantity))',
            'quality'=>"AVG(IF(m.decision='accepted',100,0))",
            'response'=>'AVG(100*m.on_time)',
        };
        $extra=$type==='response' ? ',ROUND(AVG(m.hours),1) AS response_hours,COUNT(m.hours) AS timed_responses' : '';
        $sql='SELECT m.vendor_id,COUNT(*) AS sample_size,'.$expression.' AS score'.$extra.
            ' FROM ('.vendor_performance_observations($type).') m JOIN offices o ON o.id=m.office_id
              WHERE m.observed_on>=? AND m.observed_on<=CONCAT(?,\' 23:59:59\') AND m.vendor_id IN ('.$marks.')';
        array_push($args,$from,$to,...$ids);
        $sql.=workflow_scope_filter('m.office_id','o.region_id',$args);
        if ($type==='price') {
            $sql.=' AND m.selected_total>=0 AND m.lowest_total>=0
                   AND (m.offer_count>=2 OR (m.offer_count IS NULL AND m.lowest_quote_id<>m.quote_id))';
        }
        $query=$pdo->prepare($sql.' GROUP BY m.vendor_id');
        $query->execute($args);
        foreach ($query->fetchAll() as $result) {
            $metrics[(int)$result['vendor_id']][$type]=$result;
        }
    }
    return $metrics;
}

function vendor_performance_score(array $criteria,array $weights): array
{
    $rating=0.0;
    $measured=0;
    foreach ($weights as $key=>$weight) {
        if (isset($criteria[$key]['score'])) {
            $rating+=(float)$criteria[$key]['score']*$weight/100;
            $measured++;
        }
    }
    $overall=$measured===count($weights) ? round($rating,2) : null;
    return ['overall'=>$overall,'measured'=>$measured,'status'=>$overall===null
        ? ($measured ? 'Incomplete evidence' : 'No evidence')
        : ($overall>=70 ? 'Meets 70% threshold' : 'Below 70% threshold')];
}

function export_vendor_performance(array $vendors,array $metrics,array $weights): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="jci-vendor-performance.csv"');
    header('Cache-Control: private, no-store');
    $output=fopen('php://output','w');
    fputcsv($output,['Vendor code','Vendor','Price %','Price samples','Delivery %','Delivery lines','Quality %','Final inspections',
        'RFQ response %','Invitations','Average response hours','Timed responses','Overall %','Evidence','Rating status'],',','"','');
    foreach ($vendors as $vendor) {
        $criteria=$metrics[(int)$vendor['id']] ?? [];
        $score=vendor_performance_score($criteria,$weights);
        $row=[$vendor['vendor_code'],$vendor['name']];
        foreach (vendor_performance_criteria() as $type=>$label) {
            $row[]=isset($criteria[$type]['score']) ? round((float)$criteria[$type]['score'],2) : null;
            $row[]=$criteria[$type]['sample_size'] ?? 0;
        }
        $row[]=$criteria['response']['response_hours'] ?? null;
        $row[]=$criteria['response']['timed_responses'] ?? 0;
        $row[]=$score['overall'];
        $row[]=$score['measured'].'/4';
        $row[]=$score['status'];
        foreach ($row as &$value) {
            if (is_string($value) && preg_match('/\A(?:[\p{C}\s]*[=+\-@＝＋－＠]|[\r\n\t])/u',$value)) { $value="'".$value; }
        }
        unset($value);
        fputcsv($output,$row,',','"','');
    }
    fclose($output);
    exit;
}

function handle_vendor_performance(PDO $pdo,string $path,string $method): void
{
    if ($path!=='vendor-performance') { return; }
    require_access('vendors');
    require_access('procurement');
    if ($method==='POST') {
        role('ADMIN');
        verify_csrf();
        try { save_vendor_performance_weights($pdo,$_POST); flash('Scoring weights saved.'); }
        catch (DomainException $error) { flash($error->getMessage(),'error'); }
        go('vendor-performance');
    }
    if ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }

    $today=date('Y-m-d');
    $firstQuarterMonth=1+3*intdiv((int)date('n')-1,3);
    $from=$_GET['from'] ?? sprintf('%s-%02d-01',date('Y'),$firstQuarterMonth);
    $to=$_GET['to'] ?? $today;
    $search=$_GET['q'] ?? '';
    $vendorId=filter_var($_GET['vendor_id'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if (!is_string($from) || !is_string($to) || str_contains($from.$to,"\0") || !valid_iso_date($from)
        || !valid_iso_date($to) || $from>$to || $to>$today || !is_string($search)) {
        flash('Choose a valid evaluation period ending today or earlier.','error');
        go('vendor-performance');
    }
    $search=mb_substr(trim($search),0,120);
    $args=[];
    $base=' FROM vendors v LEFT JOIN offices o ON o.id=v.office_id WHERE 1=1';
    $scopeSql=workflow_scope_filter('v.office_id','o.region_id',$args);
    if ($scopeSql!=='') { $base.=' AND (v.office_id IS NULL OR '.substr($scopeSql,5).')'; }
    if ($vendorId) { $base.=' AND v.id=?'; $args[]=$vendorId; }
    if ($search!=='') {
        $base.=' AND (v.name LIKE ? OR v.vendor_code LIKE ?)';
        $like='%'.$search.'%';
        array_push($args,$like,$like);
    }
    $count=$pdo->prepare('SELECT COUNT(*)'.$base);
    $count->execute($args);
    $total=(int)$count->fetchColumn();
    if ($vendorId && !$total && $search==='') { http_response_code(404); exit('Vendor not found.'); }
    $export=($_GET['format'] ?? '')==='csv';
    $lastPage=max(1,(int)ceil($total/50));
    $page=min($lastPage,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT v.id,v.vendor_code,v.name'.$base.' ORDER BY v.name,v.id'.($export?'':' LIMIT 50 OFFSET '.(($page-1)*50)));
    $query->execute($args);
    $vendors=$query->fetchAll();
    $metrics=[];
    foreach (array_chunk(array_column($vendors,'id'),200) as $ids) {
        $metrics+=vendor_performance_metrics($pdo,$ids,$from,$to);
    }
    $weights=vendor_performance_weights($pdo);
    if ($export) { export_vendor_performance($vendors,$metrics,$weights); }
    $params=['from'=>$from,'to'=>$to,'q'=>$search];
    if ($vendorId) { $params['vendor_id']=$vendorId; }
    render_vendor_performance($vendors,$metrics,$weights,$params,$page,$lastPage,$today);
    exit;
}

function render_vendor_performance(array $vendors,array $metrics,array $weights,array $params,int $page,int $lastPage,string $today): void
{
    $labels=vendor_performance_criteria();
    layout('Vendor performance',function () use ($vendors,$metrics,$weights,$params,$page,$lastPage,$today,$labels) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('vendor-compliance'))?>">Compliance register</a>
            <a href="<?=e(url('party-onboarding?kind=vendors'))?>">Vendor onboarding</a>
            <?php if (!empty($params['vendor_id'])): ?><a href="<?=e(url('vendor-performance'))?>">All vendors</a><?php endif; ?>
        </div>
        <div class="card formcard reportform"><form method="get">
            <?php if (!empty($params['vendor_id'])): ?><input type="hidden" name="vendor_id" value="<?=e($params['vendor_id'])?>"><?php endif; ?>
            <label>Vendor or code<input name="q" maxlength="120" value="<?=e($params['q'])?>"></label>
            <label>From<input type="date" name="from" max="<?=e($today)?>" value="<?=e($params['from'])?>" required></label>
            <label>Through<input type="date" name="to" max="<?=e($today)?>" value="<?=e($params['to'])?>" required></label>
            <div><button class="btn">Apply filters</button></div>
        </form></div>
        <div class="card"><div class="section">
            <div><h3>Vendor performance report</h3><p>The SRS minimum is 70%. An overall rating requires evidence for all four criteria.</p></div>
            <a class="btn btn-light" href="<?=e(url('vendor-performance?'.http_build_query($params+['format'=>'csv'])))?>">Export CSV</a>
        </div>
        <div class="scroll"><table>
            <thead><tr><th>VENDOR</th><?php foreach ($labels as $key=>$label): ?><th><?=e($label)?> (<?=e($weights[$key])?>%)</th><?php endforeach; ?>
                <th>AVG. RESPONSE TIME</th><th>OVERALL</th><th>RATING</th>
            </tr></thead>
            <tbody><?php if (!$vendors): ?><tr><td colspan="8">No vendors match the filters.</td></tr><?php endif; ?>
            <?php foreach ($vendors as $vendor): $criteria=$metrics[(int)$vendor['id']] ?? []; $score=vendor_performance_score($criteria,$weights); ?>
                <tr>
                    <td><a href="<?=e(url('party-onboarding?kind=vendors&id='.$vendor['id']))?>"><?=e($vendor['vendor_code'].' · '.$vendor['name'])?></a></td>
                    <?php foreach ($labels as $key=>$label): ?>
                        <td><?=isset($criteria[$key]['score']) ? e(number_format((float)$criteria[$key]['score'],2).'%') : '—'?>
                            <br><small><?=e($criteria[$key]['sample_size'] ?? 0)?> observations</small></td>
                    <?php endforeach; ?>
                    <td><?=isset($criteria['response']['response_hours']) ? e($criteria['response']['response_hours'].' h') : '—'?></td>
                    <td><?=$score['overall']===null ? '—' : e(number_format($score['overall'],2).'%')?></td>
                    <td><?=e($score['status'])?><br><small><?=e($score['measured'])?> of 4 measured</small></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Vendor performance pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('vendor-performance?'.http_build_query($params+['page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
            <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url('vendor-performance?'.http_build_query($params+['page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?>
        </div>
        <div class="card"><div class="section"><h3>Scoring rules</h3></div>
            <ul>
                <li>Price compares the awarded total with the lowest eligible total on a comparable RFQ.</li>
                <li>Delivery averages the share of each due PO line accepted from deliveries received by its promised date. Due dates must have passed.</li>
                <li>Quality counts accepted final inspection decisions. Conditional holds are excluded.</li>
                <li>RFQ response score counts invitations answered by the deadline. Average response time uses recorded replies.</li>
            </ul>
        </div>
        <?php if (can('ADMIN')): ?><div class="card formcard"><div class="section"><div>
            <h3>Scoring weights</h3><p>Weights must total 100%. Changes recalculate the displayed scores across all date ranges.</p>
        </div></div><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <?php foreach ($labels as $key=>$label): ?>
                <label><?=e($label)?> weight (%)<input type="number" name="<?=e($key)?>" min="1" max="100" value="<?=e($weights[$key])?>" required></label>
            <?php endforeach; ?><div class="actions wide"><button class="btn">Save weights</button></div>
        </form></div><?php endif;
    });
}
