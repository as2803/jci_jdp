<?php
declare(strict_types=1);

function record_inventory_putaway(PDO $pdo,int $batchId,string $action,array $input): int
{
    $reason=is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
    $requestKey=$input['request_key'] ?? null;
    if ($reason==='' || mb_strlen($reason)>500 || !is_string($requestKey) || !preg_match('/\A[a-f0-9]{64}\z/',$requestKey)) {
        throw new InvalidArgumentException('Enter a reference or reason of up to 500 characters and submit from the batch form.');
    }

    $bin=null;
    $quantity=null;
    $date=null;
    if ($action==='assign') {
        $bin=filter_var($input['bin_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $raw=$input['quantity'] ?? null;
        if (!$bin || !is_string($raw) || !preg_match('/\A(?:[0-9]{1,11}(?:\.[0-9]{1,3})?|\.[0-9]{1,3})\z/',trim($raw))
            || (float)$raw<=0) {
            throw new InvalidArgumentException('Choose a bin and enter a positive quantity with up to three decimal places.');
        }
        $quantity=number_format((float)$raw,3,'.','');
    } elseif ($action==='date') {
        $date=$input['received_on'] ?? null;
        if (!is_string($date) || str_contains($date,"\0") || !valid_iso_date($date) || $date>date('Y-m-d')) {
            throw new InvalidArgumentException('Enter a verified receipt date on or before today.');
        }
    } else {
        throw new InvalidArgumentException('Choose an inventory put-away action.');
    }

    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT office_id,quantity_on_hand,received_on FROM inventory_batches WHERE id=? FOR UPDATE');
    $query->execute([$batchId]);
    $batch=$query->fetch();
    if (!$batch || !inventory_office_visible($pdo,(int)$batch['office_id'])) {
        throw new DomainException('This batch is unavailable in your office scope.');
    }

    $query=$pdo->prepare('SELECT * FROM inventory_putaway_events WHERE request_key=?');
    $query->execute([$requestKey]);
    if ($previous=$query->fetch()) {
        if ((int)$previous['batch_id']!==$batchId || $previous['action']!==$action || (int)$previous['created_by']!==$actor
            || (int)$previous['bin_id']!==(int)$bin || $previous['quantity']!==$quantity
            || $previous['received_on']!==$date || $previous['reason']!==$reason) {
            throw new DomainException('This form has already been submitted. Open a new batch form.');
        }
        return (int)$previous['id'];
    }

    if ((float)$batch['quantity_on_hand']<=0) {
        throw new DomainException('This batch no longer has stock on hand.');
    }
    if ($action==='assign') {
        if (!isset(inventory_bins_for_office($pdo,(int)$batch['office_id'])[$bin])) {
            throw new DomainException('Choose a bin that belongs to the batch office.');
        }
        $query=$pdo->prepare('SELECT quantity_on_hand FROM inventory_bin_balances WHERE batch_id=? ORDER BY bin_id FOR UPDATE');
        $query->execute([$batchId]);
        $assigned=round(array_sum($query->fetchAll(PDO::FETCH_COLUMN)),3);
        $unassigned=round((float)$batch['quantity_on_hand']-$assigned,3);
        if ((float)$quantity>$unassigned) {
            throw new DomainException('The batch does not have that much unassigned stock. Check the current balance.');
        }
        $pdo->prepare('INSERT INTO inventory_bin_balances(batch_id,bin_id,quantity_on_hand) VALUES(?,?,?)
            ON DUPLICATE KEY UPDATE quantity_on_hand=quantity_on_hand+VALUES(quantity_on_hand)')
            ->execute([$batchId,$bin,$quantity]);
    } else {
        if ($batch['received_on']!==null) { throw new DomainException('This batch already has a receipt date.'); }
        $pdo->prepare('UPDATE inventory_batches SET received_on=? WHERE id=?')->execute([$date,$batchId]);
    }

    $pdo->prepare('INSERT INTO inventory_putaway_events(batch_id,action,bin_id,quantity,received_on,reason,created_by,request_key)
        VALUES(?,?,?,?,?,?,?,?)')->execute([$batchId,$action,$bin,$quantity,$date,$reason,$actor,$requestKey]);
    $id=(int)$pdo->lastInsertId();
    audit($pdo,$action,'inventory_putaway',$id,[
        'batch_id'=>$batchId,'office_id'=>(int)$batch['office_id'],'bin_id'=>$bin,
        'quantity'=>$quantity,'received_on'=>$date,'reason'=>$reason,
    ]);
    return $id;
}

function inventory_putaway_page(PDO $pdo,string $method): never
{
    require_access('inventory','view');
    $canEdit=can_access('inventory','edit');
    if ($method==='POST') {
        require_access('inventory','edit');
        verify_csrf();
        $batchId=filter_var($_POST['batch_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $action=$_POST['action'] ?? null;
        try {
            if (!$batchId || !is_string($action)) { throw new InvalidArgumentException('Select a batch and an action.'); }
            $pdo->beginTransaction();
            record_inventory_putaway($pdo,$batchId,$action,$_POST);
            $pdo->commit();
            flash($action==='assign' ? 'Stock assigned to the bin.' : 'Verified batch receipt date saved.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof InvalidArgumentException || $error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The changes could not be saved. Check the batch and try again.','error');
            }
        }
        go('inventory-putaway'.($batchId ? '?batch_id='.$batchId : ''));
    }

    $args=[];
    $scope=workflow_scope_filter('b.office_id','o.region_id',$args);
    $batchId=filter_var($_GET['batch_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $selected=null;
    $bins=[];
    $select='SELECT b.id,b.office_id,b.batch_number,b.received_on,b.quantity_on_hand,o.name office_name,p.sku,p.name product_name,p.unit,
        b.quantity_on_hand-COALESCE((SELECT SUM(s.quantity_on_hand) FROM inventory_bin_balances s WHERE s.batch_id=b.id),0) unassigned
        FROM inventory_batches b JOIN products p ON p.id=b.product_id JOIN offices o ON o.id=b.office_id WHERE o.is_active=1'.$scope;
    if ($batchId) {
        $query=$pdo->prepare($select.' AND b.id=?');
        $query->execute([...$args,$batchId]);
        $selected=$query->fetch();
        if (!$selected) {
            flash('This batch is unavailable in your office scope.','error');
            go('inventory-putaway');
        }
        $bins=inventory_bins_for_office($pdo,(int)$selected['office_id']);
    }
    $search=is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,120) : '';
    $page=filter_var($_GET['page'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>intdiv(PHP_INT_MAX,50)]]) ?: 1;
    $searchArgs=$args;
    if ($search!=='') {
        $select.=' AND (p.sku LIKE ? OR p.name LIKE ? OR b.batch_number LIKE ? OR o.name LIKE ?)';
        array_push($searchArgs,...array_fill(0,4,'%'.$search.'%'));
    }
    $offset=($page-1)*50;
    $query=$pdo->prepare($select.' AND b.quantity_on_hand>0 HAVING unassigned>0 OR b.received_on IS NULL
        ORDER BY o.name,p.name,b.batch_number,b.id LIMIT 51 OFFSET '.$offset);
    $query->execute($searchArgs);
    $stock=$query->fetchAll();
    $hasNext=count($stock)>50;
    if ($hasNext) { array_pop($stock); }

    $query=$pdo->prepare('SELECT t.*,b.batch_number,o.name office_name,p.sku,p.name product_name,p.unit,u.name operator_name,
            i.code bin_code,w.code warehouse_code
        FROM inventory_putaway_events t JOIN inventory_batches b ON b.id=t.batch_id
        JOIN products p ON p.id=b.product_id JOIN offices o ON o.id=b.office_id JOIN users u ON u.id=t.created_by
        LEFT JOIN inventory_bins i ON i.id=t.bin_id LEFT JOIN inventory_warehouses w ON w.id=i.warehouse_id
        WHERE o.is_active=1'.$scope.' ORDER BY t.id DESC LIMIT 100');
    $query->execute($args);
    show_inventory_putaway($stock,$selected,$bins,$query->fetchAll(),$canEdit,$search,$page,$hasNext);
    exit;
}

function show_inventory_putaway(array $stock,?array $selected,array $bins,array $events,bool $canEdit,string $search,int $page,bool $hasNext): void
{
    layout('Stock put-away',function () use ($stock,$selected,$bins,$events,$canEdit,$search,$page,$hasNext) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('inventory-locations'))?>">Warehouse locations</a>
            <a href="<?=e(url('inventory-aging'))?>">Batch aging</a>
        </div>
        <?php if ($selected): ?>
            <div class="card formcard">
                <div class="section"><div><h3><?=e($selected['sku'].' '.$selected['product_name'])?></h3>
                    <p><?=e($selected['office_name'].' / Batch '.$selected['batch_number'])?></p>
                    <p><?=e($selected['quantity_on_hand'].' '.$selected['unit'])?> on hand · <?=e($selected['unassigned'].' '.$selected['unit'])?> unassigned</p>
                    <p>Receipt date: <?=e($selected['received_on'] ?? 'Unknown')?></p>
                </div></div>
                <?php if ($canEdit && (float)$selected['quantity_on_hand']>0): ?>
                    <?php if ((float)$selected['unassigned']>0 && $bins): ?>
                        <form class="compact-form" method="post" action="<?=e(url('inventory-putaway'))?>">
                            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                            <input type="hidden" name="batch_id" value="<?=(int)$selected['id']?>">
                            <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                            <label>Destination bin<select name="bin_id" required>
                                <option value="">Select bin</option>
                                <?php foreach ($bins as $bin): ?>
                                    <option value="<?=(int)$bin['id']?>"><?=e($bin['warehouse_code'].' / '.$bin['code'].' '.$bin['name'])?></option>
                                <?php endforeach; ?>
                            </select></label>
                            <label>Quantity (<?=e($selected['unit'])?>)<input name="quantity" type="number" min="0.001"
                                max="<?=e($selected['unassigned'])?>" step="0.001" required></label>
                            <label>Stock reference or reason<input name="reason" maxlength="500" required></label>
                            <button class="btn" name="action" value="assign">Assign stock to bin</button>
                        </form>
                    <?php elseif ((float)$selected['unassigned']>0): ?>
                        <p>Add a bin for this office in Warehouse locations to assign stock.</p>
                    <?php endif; ?>
                    <?php if ($selected['received_on']===null): ?>
                        <p><a href="<?=e(url('inventory-age-recovery?batch_id='.(int)$selected['id']))?>">Recover dates for documented portions of this batch</a></p>
                        <form class="compact-form" method="post" action="<?=e(url('inventory-putaway'))?>">
                            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                            <input type="hidden" name="batch_id" value="<?=(int)$selected['id']?>">
                            <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                            <p class="wide">Enter a date only if the source record covers the entire batch. Leave mixed or unverified stock undated.</p>
                            <label>Verified receipt date<input name="received_on" type="date" max="<?=e(date('Y-m-d'))?>" required></label>
                            <label>Source document reference<input name="reason" maxlength="500" required></label>
                            <button class="btn" name="action" value="date">Save receipt date</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="section"><div><h3>Stock awaiting a bin or receipt date</h3>
                <p>Current stock with an unassigned quantity or unknown receipt date.</p></div></div>
            <form class="compact-form" method="get" action="<?=e(url('inventory-putaway'))?>">
                <label>Find stock<input type="search" name="q" value="<?=e($search)?>" maxlength="120" placeholder="Product, batch or office"></label>
                <button class="btn">Search</button>
                <?php if ($search!==''): ?><a href="<?=e(url('inventory-putaway'))?>">Clear</a><?php endif; ?>
            </form>
            <div class="scroll"><table>
                <thead><tr><th>Office</th><th>Product</th><th>Batch</th><th>Receipt date</th><th>On hand</th><th>Unassigned</th></tr></thead>
                <tbody>
                <?php foreach ($stock as $item): ?>
                    <tr><td><?=e($item['office_name'])?></td><td><?=e($item['sku'].' '.$item['product_name'])?></td>
                        <td><a href="<?=e(url('inventory-putaway?batch_id='.(int)$item['id']))?>"><?=e($item['batch_number'])?></a></td>
                        <td><?=e($item['received_on'] ?? 'Unknown')?></td>
                        <td><?=e($item['quantity_on_hand'].' '.$item['unit'])?></td><td><?=e($item['unassigned'].' '.$item['unit'])?></td></tr>
                <?php endforeach; ?>
                <?php if (!$stock): ?><tr><td colspan="6">No unassigned or undated stock in your scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
            <?php if ($page>1 || $hasNext): ?>
                <div class="procurement-shortcuts">
                    <?php if ($page>1): ?><a href="<?=e(url('inventory-putaway?'.http_build_query(['q'=>$search,'page'=>$page-1])))?>">Previous page</a><?php endif; ?>
                    <?php if ($hasNext): ?><a href="<?=e(url('inventory-putaway?'.http_build_query(['q'=>$search,'page'=>$page+1])))?>">Next page</a><?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="section"><div><h3>Recent put-away history</h3><p>Last 100 changes in your office scope.</p></div></div>
            <div class="scroll"><table>
                <thead><tr><th>Recorded</th><th>Office</th><th>Product and batch</th><th>Change</th><th>Reference</th></tr></thead>
                <tbody>
                <?php foreach ($events as $event): ?>
                    <tr>
                        <td><?=e($event['created_at'])?><small><?=e($event['operator_name'])?></small></td><td><?=e($event['office_name'])?></td>
                        <td><?=e($event['sku'].' '.$event['product_name'])?><small><?=e($event['batch_number'])?></small></td>
                        <td><?=e($event['action']==='assign'
                            ? $event['quantity'].' '.$event['unit'].' to '.$event['warehouse_code'].' / '.$event['bin_code']
                            : 'Receipt date '.$event['received_on'])?></td>
                        <td><?=e($event['reason'])?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$events): ?><tr><td colspan="5">No put-away changes in your scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
}
