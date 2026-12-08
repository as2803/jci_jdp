<?php
declare(strict_types=1);

function record_inventory_bin_transfer(
    PDO $pdo,
    int $batchId,
    int $sourceBinId,
    int $destinationBinId,
    string $quantity,
    string $reason,
    string $requestKey
): int {
    $quantity=trim($quantity);
    $reason=trim($reason);
    if (!preg_match('/\A(?:[0-9]{1,11}(?:\.[0-9]{1,3})?|\.[0-9]{1,3})\z/',$quantity) || (float)$quantity<=0) {
        throw new DomainException('Enter a positive quantity with up to three decimal places.');
    }
    if ($sourceBinId===$destinationBinId) {
        throw new DomainException('Select a bin different from the source bin.');
    }
    if ($reason==='' || mb_strlen($reason)>500 || !preg_match('/\A[a-f0-9]{64}\z/',$requestKey)) {
        throw new DomainException('Enter a reason of up to 500 characters and submit from the transfer form.');
    }

    $quantity=number_format((float)$quantity,3,'.','');
    $userId=(int)user()['id'];
    $pdo->beginTransaction();
    try {
        // Stock issues also lock the batch before updating its bin balances.
        $query=$pdo->prepare('SELECT office_id FROM inventory_batches WHERE id=? FOR UPDATE');
        $query->execute([$batchId]);
        $officeId=$query->fetchColumn();
        if (!$officeId || !inventory_office_visible($pdo,(int)$officeId)) {
            throw new DomainException('Select a batch in an active office in your scope.');
        }
        $bins=inventory_bins_for_office($pdo,(int)$officeId);
        if (!isset($bins[$sourceBinId],$bins[$destinationBinId])) {
            throw new DomainException('Both bins must belong to the batch office. Use Warehouse transfers for a move between offices.');
        }

        $query=$pdo->prepare('SELECT id,batch_id,source_bin_id,destination_bin_id,quantity,reason,created_by
            FROM inventory_bin_transfers WHERE request_key=?');
        $query->execute([$requestKey]);
        $previous=$query->fetch();
        if ($previous) {
            if ((int)$previous['batch_id']!==$batchId || (int)$previous['source_bin_id']!==$sourceBinId
                || (int)$previous['destination_bin_id']!==$destinationBinId || $previous['quantity']!==$quantity
                || $previous['reason']!==$reason || (int)$previous['created_by']!==$userId) {
                throw new DomainException('That form has already been used. Open a new transfer form.');
            }
            $pdo->commit();
            return (int)$previous['id'];
        }

        $debit=$pdo->prepare('UPDATE inventory_bin_balances SET quantity_on_hand=quantity_on_hand-?
            WHERE batch_id=? AND bin_id=? AND quantity_on_hand>=?');
        $debit->execute([$quantity,$batchId,$sourceBinId,$quantity]);
        if ($debit->rowCount()!==1) {
            throw new DomainException('The source bin does not have enough of this batch. Check the current balance.');
        }
        $pdo->prepare('INSERT INTO inventory_bin_balances(batch_id,bin_id,quantity_on_hand) VALUES(?,?,?)
            ON DUPLICATE KEY UPDATE quantity_on_hand=quantity_on_hand+VALUES(quantity_on_hand)')
            ->execute([$batchId,$destinationBinId,$quantity]);

        $pdo->prepare('INSERT INTO inventory_bin_transfers(batch_id,source_bin_id,destination_bin_id,quantity,reason,created_by,request_key)
            VALUES(?,?,?,?,?,?,?)')->execute([$batchId,$sourceBinId,$destinationBinId,$quantity,$reason,$userId,$requestKey]);
        $id=(int)$pdo->lastInsertId();
        audit($pdo,'transfer','inventory_bin_transfer',$id,[
            'office_id'=>(int)$officeId,'batch_id'=>$batchId,'source_bin_id'=>$sourceBinId,
            'destination_bin_id'=>$destinationBinId,'quantity'=>$quantity,'reason'=>$reason,
        ]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function inventory_bin_transfers_page(PDO $pdo,string $method): never
{
    require_access('inventory','view');
    $canTransfer=can_access('inventory','edit');
    if ($method==='POST') {
        require_access('inventory','edit');
        verify_csrf();
        $batchId=filter_var($_POST['batch_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $sourceBinId=filter_var($_POST['source_bin_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $destinationBinId=filter_var($_POST['destination_bin_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $quantity=$_POST['quantity'] ?? null;
        $reason=$_POST['reason'] ?? null;
        $requestKey=$_POST['request_key'] ?? null;

        try {
            if (!$batchId || !$sourceBinId || !$destinationBinId
                || !is_string($quantity) || !is_string($reason) || !is_string($requestKey)) {
                throw new DomainException('Select a source batch and destination bin, then enter the quantity and reason.');
            }
            $id=record_inventory_bin_transfer($pdo,$batchId,$sourceBinId,$destinationBinId,$quantity,$reason,$requestKey);
            flash('Bin transfer #'.$id.' recorded.');
            go('inventory-bin-transfers');
        } catch (DomainException $error) {
            flash($error->getMessage(),'error');
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('The transfer could not be saved. Check the current bin balance and try again.','error');
        }
        go('inventory-bin-transfers'.($batchId && $sourceBinId ? '?batch_id='.$batchId.'&source_bin_id='.$sourceBinId : ''));
    }

    $where=' WHERE o.is_active=1';
    $args=[];
    [$office,$region]=scope();
    if ($office!==null) {
        $where.=' AND o.id=?';
        $args=[$office];
    } elseif ($region!==null) {
        $where.=' AND (o.id=? OR o.region_id=?)';
        $args=[$region,$region];
    }

    $source=null;
    $destinations=[];
    $batchId=filter_var($_GET['batch_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $sourceBinId=filter_var($_GET['source_bin_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($canTransfer && $batchId && $sourceBinId) {
        $query=$pdo->prepare('SELECT s.batch_id,s.bin_id,s.quantity_on_hand,lot.batch_number,lot.office_id,
                w.code warehouse_code,b.code bin_code,o.name office_name,p.sku,p.name product_name,p.unit
            FROM inventory_bin_balances s JOIN inventory_batches lot ON lot.id=s.batch_id
            JOIN products p ON p.id=lot.product_id JOIN inventory_bins b ON b.id=s.bin_id
            JOIN inventory_warehouses w ON w.id=b.warehouse_id
            JOIN offices o ON o.id=lot.office_id AND o.id=w.office_id'.$where.'
            AND s.batch_id=? AND s.bin_id=? AND s.quantity_on_hand>0');
        $query->execute([...$args,$batchId,$sourceBinId]);
        $source=$query->fetch();
        if ($source) {
            $destinations=inventory_bins_for_office($pdo,(int)$source['office_id']);
            unset($destinations[$source['bin_id']]);
        }
    }

    $query=$pdo->prepare('SELECT t.id,t.quantity,t.reason,t.created_at,lot.batch_number,
            o.name office_name,p.sku,p.name product_name,p.unit,u.name moved_by,
            sw.code source_warehouse,sb.code source_bin,dw.code destination_warehouse,db.code destination_bin
        FROM inventory_bin_transfers t JOIN inventory_batches lot ON lot.id=t.batch_id
        JOIN offices o ON o.id=lot.office_id JOIN products p ON p.id=lot.product_id
        JOIN inventory_bins sb ON sb.id=t.source_bin_id JOIN inventory_warehouses sw ON sw.id=sb.warehouse_id
        JOIN inventory_bins db ON db.id=t.destination_bin_id JOIN inventory_warehouses dw ON dw.id=db.warehouse_id
        JOIN users u ON u.id=t.created_by'.$where.' ORDER BY t.id DESC LIMIT 100');
    $query->execute($args);
    $transfers=$query->fetchAll();

    layout('Bin transfers',function () use ($source,$destinations,$transfers,$canTransfer) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('inventory-locations'))?>">Warehouse locations</a>
            <a href="<?=e(url('inventory-transfers'))?>">Transfers between offices</a>
        </div>
        <?php if ($canTransfer): ?>
            <div class="card formcard">
                <div class="section"><div><h3>Move stock within an office</h3>
                <?php if ($source): ?>
                    <p><?=e($source['office_name'].' / '.$source['warehouse_code'].' / '.$source['bin_code'])?></p>
                    <p><?=e($source['sku'].' '.$source['product_name'].' / Batch '.$source['batch_number'].' / '.$source['quantity_on_hand'].' '.$source['unit'].' available')?></p>
                <?php else: ?>
                    <p>Choose a stocked bin and batch from <a href="<?=e(url('inventory-locations').'#bin-stock')?>">Bin stock balances</a>.</p>
                <?php endif; ?>
                </div></div>
                <?php if ($source && !$destinations): ?>
                    <p>Add another bin in this office before moving stock.</p>
                <?php elseif ($source): ?>
                    <form method="post" action="<?=e(url('inventory-bin-transfers'))?>" class="compact-form">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                        <input type="hidden" name="batch_id" value="<?=(int)$source['batch_id']?>">
                        <input type="hidden" name="source_bin_id" value="<?=(int)$source['bin_id']?>">
                        <label>Destination bin<select name="destination_bin_id" required>
                            <option value="">Select bin</option>
                            <?php foreach ($destinations as $bin): ?>
                                <option value="<?=(int)$bin['id']?>"><?=e($bin['warehouse_code'].' / '.$bin['code'].' '.$bin['name'])?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <label>Quantity (<?=e($source['unit'])?>)<input name="quantity" type="number" min="0.001"
                            max="<?=e($source['quantity_on_hand'])?>" step="0.001" required></label>
                        <label>Reason<input name="reason" maxlength="500" required></label>
                        <button class="btn">Record transfer</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="section"><div><h3>Recent bin transfers</h3><p>Last 100 moves in your office scope.</p></div></div>
            <div class="scroll"><table>
                <thead><tr><th>Transfer</th><th>Office</th><th>Product and batch</th><th>Source</th><th>Destination</th><th>Quantity</th><th>Reason</th></tr></thead>
                <tbody>
                <?php foreach ($transfers as $transfer): ?>
                    <tr>
                        <td><b>#<?=(int)$transfer['id']?></b><small><?=e($transfer['created_at'])?></small><small><?=e($transfer['moved_by'])?></small></td>
                        <td><?=e($transfer['office_name'])?></td>
                        <td><?=e($transfer['sku'].' '.$transfer['product_name'])?><small><?=e($transfer['batch_number'])?></small></td>
                        <td><?=e($transfer['source_warehouse'].' / '.$transfer['source_bin'])?></td>
                        <td><?=e($transfer['destination_warehouse'].' / '.$transfer['destination_bin'])?></td>
                        <td><?=e($transfer['quantity'].' '.$transfer['unit'])?></td>
                        <td><?=e($transfer['reason'])?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$transfers): ?><tr><td colspan="7">No bin transfers in your scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
    exit;
}
