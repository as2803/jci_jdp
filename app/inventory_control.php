<?php
declare(strict_types=1);

function inventory_office_visible(PDO $pdo,int $officeId): bool
{
    [$office,$region]=scope();$sql='SELECT id FROM offices WHERE id=? AND is_active=1';$args=[$officeId];
    if($office!==null){$sql.=' AND id=?';$args[]=$office;}
    elseif($region!==null){$sql.=' AND (id=? OR region_id=?)';$args[]=$region;$args[]=$region;}
    $q=$pdo->prepare($sql);$q->execute($args);return (bool)$q->fetchColumn();
}

function post_inventory_count_reconciliation(PDO $pdo,int $product,int $office,float $book,float $counted,int $verificationId,int $actor): void
{
    $pdo->prepare('INSERT INTO product_stock(product_id,office_id,quantity) VALUES(?,?,?)
        ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)')->execute([$product,$office,$counted]);
    $delta=round($counted-$book,3);
    if ($delta!==0.0) {
        record_stock_movement($pdo,$product,$office,max(0,$delta),max(0,-$delta),
            'adjustment','inventory_verification',$verificationId,$actor);
    }
}

function inventory_control_routes(PDO $pdo,string $path,string $method): void
{
    $pages=['inventory-adjustments','inventory-verifications','inventory-aging','inventory-reconciliation','inventory-accuracy'];
    if(!in_array($path,$pages,true))return;
    auth();require_access('inventory','view');
    if($method==='POST'){
        verify_csrf();$action=(string)($_POST['action']??'');$id=(int)($_POST['id']??0);$userId=(int)user()['id'];
        try{
            if($path==='inventory-adjustments'&&$action==='request'){
                require_access('inventory','create');$productId=(int)($_POST['product_id']??0);$officeId=(int)($_POST['office_id']??0);$raw=trim((string)($_POST['quantity_delta']??''));$reason=mb_substr(trim((string)($_POST['reason']??'')),0,500);
                $product=$pdo->prepare('SELECT id FROM products WHERE id=? AND active=1');$product->execute([$productId]);if(!$product->fetchColumn()||!inventory_office_visible($pdo,$officeId)||!is_numeric($raw)||(float)$raw==0||abs((float)$raw)>99999999999.999||$reason==='')throw new InvalidArgumentException('Choose an active product and in-scope office, enter a non-zero adjustment, and provide a reason.');
                $pdo->prepare("INSERT INTO inventory_adjustments(product_id,office_id,quantity_delta,reason,status,requested_by) VALUES(?,?,?,?,'pending',?)")->execute([$productId,$officeId,round((float)$raw,3),$reason,$userId]);$newId=(int)$pdo->lastInsertId();audit($pdo,'request','inventory_adjustment',$newId,['product_id'=>$productId,'office_id'=>$officeId,'quantity_delta'=>round((float)$raw,3),'reason'=>$reason]);flash('Adjustment request submitted; stock will change only after independent approval.');go('inventory-adjustments');
            }
            if($path==='inventory-adjustments'&&$action==='decide'){
                require_access('inventory','approve');workflow_check_approval_role($pdo,'stock_adjustment');$decision=(string)($_POST['decision']??'');$comment=mb_substr(trim((string)($_POST['comment']??'')),0,500);if(!in_array($decision,['approved','rejected'],true))throw new InvalidArgumentException('Choose approve or reject.');$pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM inventory_adjustments WHERE id=? FOR UPDATE');$q->execute([$id]);$r=$q->fetch();if(!$r||$r['status']!=='pending'||(int)$r['requested_by']===$userId||!inventory_office_visible($pdo,(int)($r['office_id']??0)))throw new RuntimeException('This adjustment is unavailable, outside your scope, or was requested by you.');
                if($decision==='approved'){
                    $stock=$pdo->prepare('SELECT quantity FROM product_stock WHERE product_id=? AND office_id=? FOR UPDATE');
                    $stock->execute([(int)$r['product_id'],(int)$r['office_id']]);
                    $current=(float)$stock->fetchColumn();
                    if(abs($current-(float)$r['system_quantity'])>0.0005)throw new RuntimeException('Stock changed after the count was submitted. Recount this product before approving.');
                    post_inventory_count_reconciliation($pdo,(int)$r['product_id'],(int)$r['office_id'],$current,(float)$r['counted_quantity'],$id,$userId);
                }
                $pdo->prepare('UPDATE inventory_verifications SET status=?,decided_by=?,decision_comment=?,decided_at=NOW() WHERE id=?')->execute([$decision,$userId,$comment?:null,$id]);audit($pdo,$decision,'inventory_verification',$id,['variance'=>$r['variance'],'comment'=>$comment]);$pdo->commit();flash('Physical verification '.$decision.'.');go('inventory-verifications');
            }
            throw new InvalidArgumentException('Unknown inventory action.');
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();flash($e instanceof InvalidArgumentException||$e instanceof RuntimeException||$e instanceof DomainException?$e->getMessage():'Inventory action failed. No stock was changed.','error');go($path);}
    }
    [$office,$region]=scope();
    if ($path === 'inventory-accuracy') {
        $from = $_GET['from'] ?? date('Y-m-01');
        $to = $_GET['to'] ?? date('Y-m-d');
        if (!is_string($from) || !is_string($to) || str_contains($from.$to, "\0")
            || !valid_iso_date($from) || !valid_iso_date($to) || $from > $to) {
            flash('Enter a valid approval date range.', 'error');
            go('inventory-accuracy');
        }

        $sql = "SELECT o.name AS office_name,
                       COUNT(*) AS count_lines,
                       SUM(v.counted_quantity = v.system_quantity) AS matched_lines
                FROM inventory_verifications v
                JOIN offices o ON o.id = v.office_id
                WHERE v.status = 'approved' AND v.decided_at BETWEEN ? AND ?";
        $args = [$from.' 00:00:00', $to.' 23:59:59'];
        if ($office !== null) {
            $sql .= ' AND o.id = ?';
            $args[] = $office;
        } elseif ($region !== null) {
            $sql .= ' AND (o.id = ? OR o.region_id = ?)';
            $args[] = $region;
            $args[] = $region;
        }
        $sql .= ' GROUP BY o.id, o.name ORDER BY o.name, o.id';
        $query = $pdo->prepare($sql);
        $query->execute($args);
        $rows = $query->fetchAll();
        $count = array_sum(array_column($rows, 'count_lines'));
        $matched = array_sum(array_column($rows, 'matched_lines'));
        $target = 99;

        layout('Inventory accuracy', function () use ($from, $to, $rows, $count, $matched, $target) {
            ?>
            <div class="procurement-shortcuts">
                <a href="<?=e(url('inventory-verifications'))?>">Physical verification</a>
                <a href="<?=e(url('inventory-reconciliation'))?>">Stock reconciliation</a>
            </div>
            <div class="card formcard reportform">
                <form method="get" action="<?=e(url('inventory-accuracy'))?>">
                    <label>Approved from<input type="date" name="from" value="<?=e($from)?>" required></label>
                    <label>Approved through<input type="date" name="to" value="<?=e($to)?>" required></label>
                    <div><button class="btn">Apply dates</button></div>
                </form>
            </div>
            <div class="card">
                <div class="section">
                    <div>
                        <h3>Physical count accuracy</h3>
                        <p>Percentage of approved count lines where physical quantity matched the recorded book quantity before adjustment. Target <?=e($target)?>% or higher.</p>
                    </div>
                </div>
                <?php if ($count === 0): ?>
                    <p class="notice">No approved physical counts in your office scope for this period.</p>
                <?php else: ?>
                    <p class="notice"><?= $matched * 100 >= $count * $target ? 'Accuracy target met' : 'Below accuracy target' ?> for this period.</p>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr><th scope="col">OFFICE</th><th scope="col">APPROVED LINES</th><th scope="col">MATCHED</th><th scope="col">WITH VARIANCE</th><th scope="col">ACCURACY</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $row): ?>
                                    <tr>
                                        <th scope="row"><?=e($row['office_name'])?></th>
                                        <td><?=e($row['count_lines'])?></td>
                                        <td><?=e($row['matched_lines'])?></td>
                                        <td><?=e($row['count_lines'] - $row['matched_lines'])?></td>
                                        <td><?=number_format(100 * $row['matched_lines'] / $row['count_lines'], 2)?>%</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th scope="row">Total</th>
                                    <td><?=e($count)?></td>
                                    <td><?=e($matched)?></td>
                                    <td><?=e($count - $matched)?></td>
                                    <td><?=number_format(100 * $matched / $count, 2)?>%</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
            <?php
        });
        exit;
    }
    $officeSql='SELECT id,name FROM offices WHERE is_active=1';$officeArgs=[];if($office!==null){$officeSql.=' AND id=?';$officeArgs[]=$office;}elseif($region!==null){$officeSql.=' AND (id=? OR region_id=?)';$officeArgs[]=$region;$officeArgs[]=$region;}$officeSql.=' ORDER BY name';$q=$pdo->prepare($officeSql);$q->execute($officeArgs);$offices=$q->fetchAll();$q=$pdo->query('SELECT id,sku,name,unit FROM products WHERE active=1 ORDER BY name');$products=$q->fetchAll();
    if($path==='inventory-reconciliation'){
        $sql = 'SELECT o.name office_name, p.sku, p.name product_name, p.unit,
                       totals.book_quantity, totals.batch_quantity,
                       totals.book_quantity - totals.batch_quantity AS variance
                FROM (
                    SELECT balances.office_id, balances.product_id,
                           SUM(balances.book_quantity) AS book_quantity,
                           SUM(balances.batch_quantity) AS batch_quantity
                    FROM (
                        SELECT office_id, product_id, quantity AS book_quantity, 0 AS batch_quantity
                        FROM product_stock
                        UNION ALL
                        SELECT office_id, product_id, 0, quantity_on_hand
                        FROM inventory_batches
                    ) balances
                    GROUP BY balances.office_id, balances.product_id
                ) totals
                JOIN offices o ON o.id = totals.office_id
                JOIN products p ON p.id = totals.product_id
                WHERE totals.book_quantity <> totals.batch_quantity';
        $args = [];
        if($office !== null){
            $sql .= ' AND o.id = ?';
            $args[] = $office;
        }elseif($region !== null){
            $sql .= ' AND (o.id = ? OR o.region_id = ?)';
            $args = [$region, $region];
        }
        $sql .= ' ORDER BY o.name, p.sku';
        $query = $pdo->prepare($sql);
        $query->execute($args);
        $variances = $query->fetchAll();

        layout('Inventory reconciliation', function() use ($variances) {
            ?>
            <div class="procurement-shortcuts">
                <a href="<?=e(url('inventory'))?>">← Inventory</a>
                <a href="<?=e(url('inventory-aging'))?>">Batch aging →</a>
                <a href="<?=e(url('inventory-finance-reconciliation'))?>">Finance reconciliation</a>
            </div>
            <div class="card">
                <div class="section">
                    <div>
                        <h3>Stock and batch variances</h3>
                        <p>Variance is the office stock balance minus the total quantity held in batches.</p>
                    </div>
                </div>
                <?php if (!$variances): ?>
                    <p class="notice">No stock and batch variances found in your office scope.</p>
                <?php else: ?>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr><th>OFFICE</th><th>PRODUCT</th><th>UNIT</th><th>STOCK BALANCE</th><th>BATCH TOTAL</th><th>VARIANCE</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($variances as $row): ?>
                                    <tr>
                                        <td><?=e($row['office_name'])?></td>
                                        <td><?=e($row['sku'].' · '.$row['product_name'])?></td>
                                        <td><?=e($row['unit'])?></td>
                                        <td><?=e($row['book_quantity'])?></td>
                                        <td><?=e($row['batch_quantity'])?></td>
                                        <td><?=e($row['variance'])?></td>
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
    if($path==='inventory-aging'){$sql='SELECT b.batch_number,b.received_on,b.quantity_on_hand,p.sku,p.name product_name,p.unit,o.name office_name FROM inventory_batches b JOIN products p ON p.id=b.product_id JOIN offices o ON o.id=b.office_id WHERE b.quantity_on_hand>0';$args=[];if($office!==null){$sql.=' AND b.office_id=?';$args[]=$office;}elseif($region!==null){$sql.=' AND (b.office_id=? OR o.region_id=?)';$args[]=$region;$args[]=$region;}$sql.=' ORDER BY b.received_on IS NULL,b.received_on,p.name,o.name,b.batch_number';$q=$pdo->prepare($sql);$q->execute($args);$lots=$q->fetchAll();$today=new DateTimeImmutable('today');$summary=['0–30 days'=>0.0,'31–90 days'=>0.0,'91–180 days'=>0.0,'181+ days'=>0.0,'Unaged legacy'=>0.0];foreach($lots as &$lot){if(!$lot['received_on']){$lot['age_days']=null;$lot['bucket']='Unaged legacy';}else{$lot['age_days']=(int)$today->diff(new DateTimeImmutable($lot['received_on']))->format('%r%a');$lot['bucket']=match(true){$lot['age_days']<=30=>'0–30 days',$lot['age_days']<=90=>'31–90 days',$lot['age_days']<=180=>'91–180 days',default=>'181+ days'};}$summary[$lot['bucket']]+=(float)$lot['quantity_on_hand'];}unset($lot);layout('Inventory batch aging',function()use($lots,$summary){?><div class="procurement-shortcuts"><a href="<?=e(url('inventory'))?>">← Inventory</a><a href="<?=e(url('goods-receipts'))?>">Goods receipts →</a></div><div class="procurement-shortcuts"><a href="<?=e(url('inventory-age-recovery'))?>">Recover receipt dates</a></div><div class="card"><div class="section"><div><h3>On-hand by age bucket</h3><p>FIFO lots use the accepted GRN date. Balances with no reliable lot history remain identified as unaged legacy stock.</p></div></div><div class="scroll"><table><thead><tr><th>AGE BUCKET</th><th>QUANTITY</th></tr></thead><tbody><?php foreach($summary as $bucket=>$quantity):?><tr><td><?=e($bucket)?></td><td><?=number_format($quantity,3)?></td></tr><?php endforeach;?></tbody></table></div></div><div class="card"><div class="section"><div><h3><?=count($lots)?> open batches</h3><p>Current stock by office, product, supplier batch and receipt date</p></div></div><div class="scroll"><table><thead><tr><th>OFFICE</th><th>PRODUCT</th><th>BATCH</th><th>RECEIVED</th><th>AGE DAYS</th><th>BUCKET</th><th>ON HAND</th></tr></thead><tbody><?php if(!$lots):?><tr><td colspan="7">No on-hand batch balances.</td></tr><?php endif;?><?php foreach($lots as $lot):?><tr><td><?=e($lot['office_name'])?></td><td><?=e($lot['sku'].' · '.$lot['product_name'])?></td><td><?=e($lot['batch_number'])?></td><td><?=e($lot['received_on']??'Unknown')?></td><td><?=e($lot['age_days']??'—')?></td><td><?=e($lot['bucket'])?></td><td><?=number_format((float)$lot['quantity_on_hand'],3).' '.e($lot['unit'])?></td></tr><?php endforeach;?></tbody></table></div></div><p class="notice">The SRS age bands overlap at day 180; this report assigns day 180 to 91–180 and starts the final band at day 181.</p><?php });exit;}
    if($path==='inventory-adjustments'){$sql='SELECT a.*,p.sku,p.name product_name,p.unit,o.name office_name,u.name requester,d.name decider FROM inventory_adjustments a JOIN products p ON p.id=a.product_id JOIN offices o ON o.id=a.office_id JOIN users u ON u.id=a.requested_by LEFT JOIN users d ON d.id=a.decided_by WHERE 1=1';$args=[];if($office!==null){$sql.=' AND a.office_id=?';$args[]=$office;}elseif($region!==null){$sql.=' AND (a.office_id=? OR o.region_id=?)';$args[]=$region;$args[]=$region;}$sql.=' ORDER BY a.created_at DESC LIMIT 300';$q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll();layout('Inventory adjustments',function()use($offices,$products,$rows){?><div class="procurement-shortcuts"><a href="<?=e(url('inventory'))?>">← Inventory</a><a href="<?=e(url('inventory-verifications'))?>">Stock verification →</a><a href="<?=e(url('inventory-transfers'))?>">Warehouse transfers →</a></div><div class="card formcard"><div class="section"><div><h3>Request stock adjustment</h3><p>Positive quantities add stock; negative quantities reduce it. Changes wait for a different inventory approver.</p></div></div><form method="post" class="compact-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="request"><label>Product<select name="product_id" required><option value="">Select product</option><?php foreach($products as $p):?><option value="<?=$p['id']?>"><?=e($p['sku'].' · '.$p['name'].' ('.$p['unit'].')')?></option><?php endforeach;?></select></label><label>Office<select name="office_id" required><option value="">Select office</option><?php foreach($offices as $o):?><option value="<?=$o['id']?>"><?=e($o['name'])?></option><?php endforeach;?></select></label><label>Quantity change<input name="quantity_delta" type="number" step="0.001" min="-99999999999.999" max="99999999999.999" required></label><label>Reason<input name="reason" maxlength="500" required></label><button class="btn">Submit for approval</button></form></div><div class="card"><div class="section"><div><h3>Adjustment register</h3><p><?=count($rows)?> scoped records</p></div></div><div class="scroll"><table><thead><tr><th>TIME</th><th>OFFICE</th><th>PRODUCT</th><th>CHANGE</th><th>REASON</th><th>REQUESTED BY</th><th>STATUS</th><th>DECISION</th><th>ACTION</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="9">No adjustment requests.</td></tr><?php endif;?><?php foreach($rows as $r):?><tr><td><?=e(date('d M Y H:i',strtotime($r['created_at'])))?></td><td><?=e($r['office_name'])?></td><td><?=e($r['sku'].' · '.$r['product_name'])?></td><td><?=e(number_format((float)$r['quantity_delta'],3).' '.$r['unit'])?></td><td><?=e($r['reason'])?><?=!empty($r['decision_comment'])?'<small>'.e($r['decision_comment']).'</small>':''?></td><td><?=e($r['requester'])?></td><td><?=e(strtoupper($r['status']))?></td><td><?=e($r['decider']?:'—')?></td><td><?php if($r['status']==='pending'&&can_access('inventory','approve')&&(int)$r['requested_by']!==(int)user()['id']):?><form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="<?=$r['id']?>"><input name="comment" maxlength="500" placeholder="Decision comment"><button class="btn" name="decision" value="approved">Approve</button><button class="btn btn-light" name="decision" value="rejected">Reject</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></tbody></table></div></div><?php });exit;}
    if($path==='inventory-verifications'){$sql='SELECT v.*,p.sku,p.name product_name,p.unit,o.name office_name,u.name requester,d.name decider FROM inventory_verifications v JOIN products p ON p.id=v.product_id JOIN offices o ON o.id=v.office_id JOIN users u ON u.id=v.requested_by LEFT JOIN users d ON d.id=v.decided_by WHERE 1=1';$args=[];if($office!==null){$sql.=' AND v.office_id=?';$args[]=$office;}elseif($region!==null){$sql.=' AND (v.office_id=? OR o.region_id=?)';$args[]=$region;$args[]=$region;}$sql.=' ORDER BY v.created_at DESC LIMIT 300';$q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll();layout('Stock verification',function()use($offices,$products,$rows){?><div class="procurement-shortcuts"><a href="<?=e(url('inventory'))?>">← Inventory</a><a href="<?=e(url('inventory-adjustments'))?>">Stock adjustments →</a><a href="<?=e(url('inventory-transfers'))?>">Warehouse transfers →</a></div><div class="card formcard"><div class="section"><div><h3>Record a physical count</h3><p>Approval reconciles the count to stock. If stock moves after submission, recount before approval.</p></div></div><form method="post" class="compact-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="request"><label>Product<select name="product_id" required><option value="">Select product</option><?php foreach($products as $p):?><option value="<?=$p['id']?>"><?=e($p['sku'].' · '.$p['name'].' ('.$p['unit'].')')?></option><?php endforeach;?></select></label><label>Office<select name="office_id" required><option value="">Select office</option><?php foreach($offices as $o):?><option value="<?=$o['id']?>"><?=e($o['name'])?></option><?php endforeach;?></select></label><label>Counted quantity<input name="counted_quantity" type="number" step="0.001" min="0" max="99999999999.999" required></label><label>Count sheet / reason<input name="reason" maxlength="500" required></label><button class="btn">Submit count for approval</button></form></div><div class="card"><div class="section"><div><h3>Verification register</h3><p>Counts and approved variances in your scope</p></div></div><div class="scroll"><table><thead><tr><th>TIME</th><th>OFFICE</th><th>PRODUCT</th><th>BOOK QTY</th><th>COUNTED</th><th>VARIANCE</th><th>REFERENCE</th><th>STATUS</th><th>ACTION</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="9">No physical counts submitted.</td></tr><?php endif;?><?php foreach($rows as $r):?><tr><td><?=e(date('d M Y H:i',strtotime($r['created_at'])))?></td><td><?=e($r['office_name'])?></td><td><?=e($r['sku'].' · '.$r['product_name'])?></td><td><?=e($r['system_quantity'])?></td><td><?=e($r['counted_quantity'])?></td><td><?=e($r['variance'])?></td><td><?=e($r['reason'])?></td><td><?=e(strtoupper($r['status']))?></td><td><?php if($r['status']==='pending'&&can_access('inventory','approve')&&(int)$r['requested_by']!==(int)user()['id']):?><form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="<?=$r['id']?>"><input name="comment" maxlength="500" placeholder="Decision comment"><button class="btn" name="decision" value="approved">Approve</button><button class="btn btn-light" name="decision" value="rejected">Reject</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></tbody></table></div></div><?php });exit;}
}
