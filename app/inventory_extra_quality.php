<?php
declare(strict_types=1);

function queue_direct_receipt_quality(PDO $pdo,int $office,string $date,array $lines,array $batches,array $selectedBins): void
{
    $bins=inventory_bins_for_office($pdo,$office);
    $insert=$pdo->prepare("INSERT INTO extra_quality_checks
        (kind,office_id,product_id,requisition_item_id,quantity,batch_number,bin_id,source_on,prepared_by)
        VALUES('direct_receipt',?,?,?,?,?,?,?,?)");
    foreach ($lines as $line) {
        if ((float)$line['quantity']<=0) { continue; }
        $lineId=(int)$line['line_id'];
        $batch=$batches[$lineId] ?? '';
        if (!is_string($batch) || !preg_match('~\A[A-Za-z0-9][A-Za-z0-9._/-]{0,79}\z~',trim($batch))) {
            throw new DomainException('Enter a supplier batch number for every received line.');
        }
        $raw=$selectedBins[$lineId] ?? '';
        $bin=$raw==='' ? null : filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (($bins && $bin===null) || ($bin!==null && (!$bin || !isset($bins[$bin])))) {
            throw new DomainException('Select a destination bin in the requisition office for every received line.');
        }
        $insert->execute([$office,$line['product_id'],$lineId,$line['quantity'],trim($batch),$bin,$date,(int)user()['id']]);
    }
}

function request_sales_dispatch_quality(PDO $pdo,array $order,array $lines,$reason): void
{
    if (!$lines) { throw new DomainException('This sales order has no product lines.'); }
    $query=$pdo->prepare("SELECT COUNT(*) FROM extra_quality_checks WHERE sales_order_id=? AND status='rejected'");
    $query->execute([$order['id']]);
    $rejected=(int)$query->fetchColumn();
    $reason=is_string($reason) ? trim($reason) : '';
    if (mb_strlen($reason)>500 || ($rejected && $reason==='')) {
        throw new DomainException('Describe the corrective action before requesting reinspection of rejected lines.');
    }

    $insert=$pdo->prepare("INSERT INTO extra_quality_checks
        (kind,office_id,product_id,sales_order_id,quotation_item_id,quantity,source_on,prepared_by)
        VALUES('sales_dispatch',?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id");
    $created=0;
    foreach ($lines as $line) {
        $insert->execute([$order['office_id'],$line['product_id'],$order['id'],$line['id'],$line['quantity'],$order['confirmed_on'],(int)user()['id']]);
        $created+=$insert->rowCount();
    }
    if ($rejected) {
        $pdo->prepare("UPDATE extra_quality_checks SET status='pending',prepared_by=?,queued_at=NOW(6)
            WHERE sales_order_id=? AND status='rejected'")->execute([(int)user()['id'],$order['id']]);
    }
    if ($created || $rejected) {
        audit($pdo,'request_dispatch_quality','sales_order',$order['id'],['lines_requested'=>$created,'lines_requeued'=>$rejected,'correction'=>$reason]);
    }
}

function require_sales_dispatch_quality(PDO $pdo,int $orderId,array $items,string $date): void
{
    $query=$pdo->prepare("SELECT quotation_item_id,quantity,product_id,status,last_inspected_on FROM extra_quality_checks
        WHERE sales_order_id=? FOR UPDATE");
    $query->execute([$orderId]);
    $checks=array_column($query->fetchAll(),null,'quotation_item_id');
    if (!$items || count($checks)!==count($items)) {
        throw new DomainException('Request outgoing quality inspection before dispatching this order.');
    }
    foreach ($items as $item) {
        $check=$checks[$item['id']] ?? null;
        if (!$check || $check['status']!=='accepted' || !$check['last_inspected_on'] || $check['last_inspected_on']>$date
            || (int)$check['product_id']!==(int)$item['product_id'] || (float)$check['quantity']!==(float)$item['quantity']) {
            throw new DomainException('Every order line must pass outgoing quality inspection on or before the dispatch date.');
        }
    }
}

function inspect_extra_inventory_quality(PDO $pdo,int $id,array $input,array $photos=[]): void
{
    $decision=$input['decision'] ?? null;
    $date=$input['inspected_on'] ?? null;
    $defect=is_string($input['defect_type'] ?? null) ? trim($input['defect_type']) : '';
    $severity=$input['severity'] ?? '';
    $comment=is_string($input['comments'] ?? null) ? trim($input['comments']) : '';
    if (!in_array($decision,['accepted','rejected','conditional'],true) || !is_string($date) || str_contains($date,"\0")
        || !valid_iso_date($date) || $date>date('Y-m-d') || mb_strlen($defect)>100 || mb_strlen($comment)>500
        || !in_array($severity,['','minor','major','critical'],true)
        || (($decision!=='accepted' || $defect!=='' || $severity!=='') && ($defect==='' || $severity==='' || $comment===''))) {
        throw new DomainException('Enter a valid inspection date and decision. Defects, rejections and holds require defect type, severity and comments.');
    }

    // The sales-order lock comes first so a dispatch, cancellation or inspection cannot overtake another.
    $query=$pdo->prepare('SELECT sales_order_id FROM extra_quality_checks WHERE id=?');
    $query->execute([$id]);
    $orderId=$query->fetchColumn();
    if ($orderId) {
        $query=$pdo->prepare('SELECT status FROM sales_order_headers WHERE id=? FOR UPDATE');
        $query->execute([$orderId]);
        if ($query->fetchColumn()!=='confirmed') { throw new DomainException('The order must still be confirmed and awaiting dispatch.'); }
    }

    $query=$pdo->prepare('SELECT * FROM extra_quality_checks WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $check=$query->fetch();
    $actor=(int)user()['id'];
    if (!$check || !inventory_office_visible($pdo,(int)$check['office_id'])
        || (int)$check['prepared_by']===$actor || !in_array($check['status'],['pending','conditional'],true)) {
        throw new DomainException('An independent inspector in this office must review a pending or held line.');
    }
    if ($date<$check['source_on'] || ($check['last_inspected_on']!==null && $date<$check['last_inspected_on'])
        || ($check['status']==='conditional' && $decision==='conditional')) {
        throw new DomainException('Use an inspection date on or after the source and previous inspection dates. For a held line, record a final decision.');
    }

    if ($decision==='accepted' && $check['kind']==='direct_receipt') {
        $product=(int)$check['product_id'];
        $office=(int)$check['office_id'];
        $quantity=(float)$check['quantity'];
        $pdo->prepare('INSERT INTO product_stock(product_id,office_id,quantity) VALUES(?,?,?)
            ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)')->execute([$product,$office,$quantity]);
        record_stock_movement($pdo,$product,$office,$quantity,0,'receipt','direct_qc_receipt',$id,$actor,
            $check['batch_number'],$check['source_on'],$check['bin_id']===null ? null : (int)$check['bin_id']);
    }

    $pdo->prepare('INSERT INTO extra_quality_decisions(check_id,decision,inspected_on,inspected_by,defect_type,severity,comments)
        VALUES(?,?,?,?,?,?,?)')->execute([$id,$decision,$date,$actor,$defect!=='' ? $defect : null,$severity ?: null,$comment!=='' ? $comment : null]);
    $decisionId=(int)$pdo->lastInsertId();
    if ($photos) {
        $insert=$pdo->prepare('INSERT INTO extra_quality_photos(decision_id,mime_type,contents) VALUES(?,?,?)');
        foreach ($photos as $photo) {
            $insert->bindValue(1,$decisionId,PDO::PARAM_INT);
            $insert->bindValue(2,$photo['mime']);
            $insert->bindValue(3,$photo['contents'],PDO::PARAM_LOB);
            $insert->execute();
        }
    }
    $pdo->prepare('UPDATE extra_quality_checks SET status=?,last_inspected_on=?,queued_at=NOW(6) WHERE id=?')
        ->execute([$decision,$date,$id]);
    audit($pdo,'inspect','extra_quality_check',$id,[
        'kind'=>$check['kind'],'office_id'=>(int)$check['office_id'],'decision'=>$decision,
        'decision_id'=>$decisionId,'quantity'=>$check['quantity'],'photo_count'=>count($photos),
    ]);
}

function sales_dispatch_quality_status(PDO $pdo,int $orderId,array $items): array
{
    $query=$pdo->prepare("SELECT status,COUNT(*) total FROM extra_quality_checks WHERE sales_order_id=? GROUP BY status");
    $query->execute([$orderId]);
    $counts=$query->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'accepted'=>(int)($counts['accepted'] ?? 0),
        'rejected'=>(int)($counts['rejected'] ?? 0),
        'requested'=>(bool)$counts,
        'cleared'=>(bool)$items && (int)($counts['accepted'] ?? 0)===count($items),
    ];
}

function extra_quality_scope(): array
{
    $args=[];
    $scope=workflow_scope_filter('c.office_id','o.region_id',$args);
    if (!can_access('quality')) {
        $kinds=[];
        if (can_access('procurement')) { $kinds[]='direct_receipt'; }
        if (can_access('sales') || can_access('sales_orders')) { $kinds[]='sales_dispatch'; }
        if (!$kinds) { http_response_code(403); exit('Quality register access is required.'); }
        $scope.=' AND c.kind IN ('.implode(',',array_fill(0,count($kinds),'?')).')';
        array_push($args,...$kinds);
    }
    return [$scope,$args];
}

function extra_quality_page(PDO $pdo,string $method): never
{
    auth();
    [$scope,$args]=extra_quality_scope();
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if (!$id) {
        $order=filter_var($_GET['order_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $requisition=filter_var($_GET['requisition_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($order) { $scope.=' AND c.sales_order_id=?'; $args[]=$order; }
        if ($requisition) { $scope.=' AND ri.requisition_id=?'; $args[]=$requisition; }
    }
    $query=$pdo->prepare('SELECT c.*,o.name office_name,p.name product_name,p.sku,p.unit,u.name preparer,
            ri.requisition_id,s.order_number,s.status order_status,b.code bin_code,w.code warehouse_code
        FROM extra_quality_checks c JOIN offices o ON o.id=c.office_id JOIN products p ON p.id=c.product_id
        JOIN users u ON u.id=c.prepared_by
        LEFT JOIN requisition_items ri ON ri.id=c.requisition_item_id LEFT JOIN sales_order_headers s ON s.id=c.sales_order_id
        LEFT JOIN inventory_bins b ON b.id=c.bin_id LEFT JOIN inventory_warehouses w ON w.id=b.warehouse_id
        WHERE o.is_active=1'.$scope.($id ? ' AND c.id=?' : ' ORDER BY c.queued_at DESC,c.id DESC LIMIT 300'));
    $query->execute($id ? [...$args,$id] : $args);
    $rows=$query->fetchAll();
    if ($id && !$rows) { http_response_code(404); exit('Inspection not found in your office scope.'); }

    if ($method==='POST') {
        require_access('quality','view');
        require_access('quality','approve');
        verify_csrf();
        if (!$id) { http_response_code(404); exit('Select a quality inspection line.'); }
        try {
            $kind=$rows[0]['kind']==='direct_receipt' ? 'quality_direct_receipt' : 'quality_sales_dispatch';
            workflow_check_approval_role($pdo,$kind);
            $photos=read_inspection_photos($_FILES['defect_photos'] ?? null);
            $pdo->beginTransaction();
            inspect_extra_inventory_quality($pdo,$id,$_POST,$photos);
            $pdo->commit();
            flash('Inspection decision saved.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The inspection could not be saved. No stock was changed.','error');
            }
        }
        go('inventory-quality?id='.$id);
    }

    if ($id && isset($_GET['photo'])) {
        $photo=filter_var($_GET['photo'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $query=$pdo->prepare('SELECT p.mime_type,p.contents FROM extra_quality_photos p
            JOIN extra_quality_decisions d ON d.id=p.decision_id WHERE d.check_id=? AND p.id=?');
        $query->execute([$id,$photo ?: 0]);
        $image=$query->fetch();
        if (!$image || !in_array($image['mime_type'],['image/jpeg','image/png'],true)) {
            http_response_code(404);
            exit('Inspection photo not found.');
        }
        header('Content-Type: '.$image['mime_type']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $image['contents'];
        exit;
    }

    $history=[];
    $photos=[];
    if ($id) {
        $query=$pdo->prepare('SELECT d.*,u.name inspector FROM extra_quality_decisions d
            JOIN users u ON u.id=d.inspected_by WHERE d.check_id=? ORDER BY d.id DESC');
        $query->execute([$id]);
        $history=$query->fetchAll();
        $query=$pdo->prepare('SELECT p.id,p.decision_id FROM extra_quality_photos p
            JOIN extra_quality_decisions d ON d.id=p.decision_id WHERE d.check_id=? ORDER BY p.id');
        $query->execute([$id]);
        foreach ($query as $row) { $photos[$row['decision_id']][]=$row['id']; }
    }

    layout('Direct and outgoing quality',function () use ($rows,$history,$photos,$id) { ?>
        <div class="procurement-shortcuts">
                        <?php if (can_access('procurement') || can_access('quality')): ?><a href="<?=e(url('goods-receipts'))?>">Purchase order receipts</a><?php endif; ?>
            <?php if (can_access('sales') || can_access('sales_orders')): ?><a href="<?=e(url('sales-orders'))?>">Sales orders</a><?php endif; ?>
        </div>
        <?php if (!$id): ?>
            <div class="card"><div class="section"><h3>Inspection register</h3></div>
                <div class="scroll"><table>
                    <thead><tr><th>Inspection</th><th>Office</th><th>Source</th><th>Product</th><th>Quantity</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr><td><a href="<?=e(url('inventory-quality?id='.$row['id']))?>">#<?=e($row['id'])?> <?=e($row['kind']==='direct_receipt' ? 'Direct receipt' : 'Outgoing')?></a></td>
                            <td><?=e($row['office_name'])?></td><td><?=e($row['order_number'] ?? 'Requisition #'.$row['requisition_id'])?></td>
                            <td><?=e($row['sku'].' '.$row['product_name'])?></td><td><?=e($row['quantity'].' '.$row['unit'])?></td>
                            <td><?=e($row['order_status']==='cancelled' ? 'Order cancelled' : ucfirst($row['status']))?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?><tr><td colspan="6">No direct receipt or outgoing inspections in your scope.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            </div>
        <?php else: $row=$rows[0]; $direct=$row['kind']==='direct_receipt'; ?>
            <div class="card formcard">
                <div class="section"><div>
                    <h3><?=e($direct ? 'Direct receipt inspection' : 'Outgoing inspection')?> #<?=e($id)?></h3>
                    <p><?=e($row['office_name'].' / '.$row['sku'].' '.$row['product_name'].' / '.$row['quantity'].' '.$row['unit'])?></p>
                    <p><?=e($row['order_number'] ?? 'Requisition #'.$row['requisition_id'])?> · <?=e($row['source_on'])?> · <?=e($row['order_status']==='cancelled' ? 'Order cancelled' : ucfirst($row['status']))?></p>
                    <p>Prepared by <?=e($row['preparer'])?></p>
                    <?php if ($direct): ?><p>Batch <?=e($row['batch_number'])?> · <?=e($row['bin_code'] ? $row['warehouse_code'].' / '.$row['bin_code'] : 'Office stock')?></p><?php endif; ?>
                </div></div>
                <?php if (can_access('quality') && can_access('quality','approve') && (int)$row['prepared_by']!==(int)user()['id']
                    && in_array($row['status'],['pending','conditional'],true) && ($direct || $row['order_status']==='confirmed')): ?>
                    <form method="post" enctype="multipart/form-data">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <label>Inspection date<input name="inspected_on" type="date" min="<?=e(max($row['source_on'],$row['last_inspected_on'] ?? ''))?>"
                            max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
                        <label>Decision<select name="decision" required>
                            <option value="">Select decision</option>
                            <option value="accepted">Accept</option>
                            <option value="rejected">Reject</option>
                            <?php if ($row['status']==='pending'): ?><option value="conditional">Hold for final decision</option><?php endif; ?>
                        </select></label>
                        <label>Defect type<input name="defect_type" maxlength="100"></label>
                        <label>Severity<select name="severity"><option value="">Select if a defect is found</option>
                            <option value="minor">Minor</option><option value="major">Major</option><option value="critical">Critical</option>
                        </select></label>
                        <label class="wide">Comments<textarea name="comments" maxlength="500"></textarea></label>
                        <label class="wide">Defect photos (up to 3)<input name="defect_photos[]" type="file" accept="image/jpeg,image/png" multiple></label>
                        <div class="actions wide"><button class="btn">Save inspection</button></div>
                    </form>
                <?php endif; ?>
            </div>
            <div class="card"><div class="section"><h3>Inspection history</h3></div>
                <div class="scroll"><table>
                    <thead><tr><th>Inspected on</th><th>Inspector</th><th>Decision</th><th>Defect</th><th>Comments</th><th>Evidence</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $entry): ?>
                        <tr><td><?=e($entry['inspected_on'])?></td><td><?=e($entry['inspector'])?></td><td><?=e(ucfirst($entry['decision']))?></td>
                            <td><?=e($entry['defect_type'] ?? '—')?><?php if ($entry['severity']): ?><small><?=e($entry['severity'])?></small><?php endif; ?></td>
                            <td><?=e($entry['comments'] ?? '—')?></td><td>
                                <?php foreach ($photos[$entry['id']] ?? [] as $index=>$photo): ?>
                                    <a href="<?=e(url('inventory-quality?id='.$id.'&photo='.$photo))?>">Photo <?=$index+1?></a>
                                <?php endforeach; ?>
                            </td></tr>
                    <?php endforeach; ?>
                    <?php if (!$history): ?><tr><td colspan="6">Awaiting inspection.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            </div>
        <?php endif; ?>
    <?php }, $id ? ['inventory-quality', 'Quality register'] : null);
    exit;
}
