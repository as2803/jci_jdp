<?php
declare(strict_types=1);

function create_inventory_location(PDO $pdo, string $type, int $parentId, string $code, string $name): int
{
    $code=strtoupper(trim($code));
    $name=trim($name);
    if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,29}\z/',$code) || $name==='' || mb_strlen($name)>120) {
        throw new InvalidArgumentException('Enter a name and a code of up to 30 letters, numbers, dots, underscores or hyphens. Start the code with a letter or number.');
    }

    if ($type==='warehouse') {
        if (!inventory_office_visible($pdo,$parentId)) {
            throw new InvalidArgumentException('Select an active office in your scope.');
        }
        $sql='INSERT INTO inventory_warehouses(office_id,code,name) VALUES(?,?,?)';
    } elseif ($type==='bin') {
        $query=$pdo->prepare('SELECT office_id FROM inventory_warehouses WHERE id=?');
        $query->execute([$parentId]);
        $officeId=$query->fetchColumn();
        if (!$officeId || !inventory_office_visible($pdo,(int)$officeId)) {
            throw new InvalidArgumentException('Select a warehouse in your scope.');
        }
        $sql='INSERT INTO inventory_bins(warehouse_id,code,name) VALUES(?,?,?)';
    } else {
        throw new InvalidArgumentException('Choose a warehouse or a bin.');
    }

    $pdo->prepare($sql)->execute([$parentId,$code,$name]);
    $id=(int)$pdo->lastInsertId();
    audit($pdo,'create','inventory_'.$type,$id,['parent_id'=>$parentId,'code'=>$code,'name'=>$name]);
    return $id;
}

function inventory_bins_for_office(PDO $pdo, int $officeId): array
{
    $query=$pdo->prepare('SELECT b.id,b.code,b.name,w.code warehouse_code,w.name warehouse_name
        FROM inventory_bins b JOIN inventory_warehouses w ON w.id=b.warehouse_id
        WHERE w.office_id=? ORDER BY w.code,b.code');
    $query->execute([$officeId]);
    return array_column($query->fetchAll(),null,'id');
}

function inventory_locations_page(PDO $pdo, string $method): never
{
    require_access('inventory','view');
    if ($method==='POST') {
        require_access('inventory','create');
        verify_csrf();
        $type=$_POST['location_type'] ?? '';
        $parentId=filter_var($_POST['parent_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $code=$_POST['code'] ?? null;
        $name=$_POST['name'] ?? null;

        try {
            if (!$parentId || !is_string($type) || !is_string($code) || !is_string($name)) {
                throw new InvalidArgumentException('Select a parent location and enter a code and name.');
            }
            $pdo->beginTransaction();
            create_inventory_location($pdo,$type,$parentId,$code,$name);
            $pdo->commit();
            flash($type==='bin' ? 'Bin added.' : 'Warehouse added.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof InvalidArgumentException) {
                $message=$error->getMessage();
            } elseif ($error instanceof PDOException && (int)($error->errorInfo[1] ?? 0)===1062) {
                $message='That location code is already in use under the selected office or warehouse.';
            } else {
                error_log($error->getMessage());
                $message='The location could not be saved.';
            }
            flash($message,'error');
        }
        go('inventory-locations');
    }

    [$office,$region]=scope();
    $where=' WHERE o.is_active=1';
    $args=[];
    if ($office!==null) {
        $where.=' AND o.id=?';
        $args=[$office];
    } elseif ($region!==null) {
        $where.=' AND (o.id=? OR o.region_id=?)';
        $args=[$region,$region];
    }
    $query=$pdo->prepare('SELECT o.id,o.name FROM offices o'.$where.' ORDER BY o.name');
    $query->execute($args);
    $offices=$query->fetchAll();

    $query=$pdo->prepare('SELECT w.id,w.code,w.name,o.name office_name
        FROM inventory_warehouses w JOIN offices o ON o.id=w.office_id'.$where.' ORDER BY o.name,w.code');
    $query->execute($args);
    $warehouses=$query->fetchAll();

    $query=$pdo->prepare('SELECT b.warehouse_id,b.code,b.name
        FROM inventory_bins b JOIN inventory_warehouses w ON w.id=b.warehouse_id
        JOIN offices o ON o.id=w.office_id'.$where.' ORDER BY b.code');
    $query->execute($args);
    $bins=[];
    foreach ($query->fetchAll() as $bin) {
        $bins[$bin['warehouse_id']][]=$bin;
    }

    $query=$pdo->prepare('SELECT o.name office_name,w.code warehouse_code,b.code bin_code,
            p.sku,p.name product_name,p.unit,lot.batch_number,s.quantity_on_hand,s.batch_id,s.bin_id
        FROM inventory_bin_balances s JOIN inventory_batches lot ON lot.id=s.batch_id
        JOIN products p ON p.id=lot.product_id JOIN inventory_bins b ON b.id=s.bin_id
        JOIN inventory_warehouses w ON w.id=b.warehouse_id
        JOIN offices o ON o.id=w.office_id'.$where.' AND s.quantity_on_hand>0
        ORDER BY o.name,w.code,b.code,p.sku,lot.batch_number');
    $query->execute($args);
    $balances=$query->fetchAll();

    layout('Warehouse locations',function () use ($offices,$warehouses,$bins,$balances) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('inventory'))?>">Inventory</a>
            <a href="<?=e(url('inventory-bin-transfers'))?>">Bin transfers</a>
            <a href="<?=e(url('inventory-putaway'))?>">Stock put-away</a>
        </div>
        <?php if (can_access('inventory','create') && $offices): ?>
            <div class="card formcard">
                <div class="section"><h3>Add warehouse</h3></div>
                <form method="post" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="location_type" value="warehouse">
                    <label>Office<select name="parent_id" required>
                        <option value="">Select office</option>
                        <?php foreach ($offices as $office): ?>
                            <option value="<?=(int)$office['id']?>"><?=e($office['name'])?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Warehouse code<input name="code" maxlength="30" required></label>
                    <label>Warehouse name<input name="name" maxlength="120" required></label>
                    <button class="btn">Add warehouse</button>
                </form>
            </div>
        <?php endif; ?>
        <?php if (can_access('inventory','create') && $warehouses): ?>
            <div class="card formcard">
                <div class="section"><h3>Add bin</h3></div>
                <form method="post" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="location_type" value="bin">
                    <label>Warehouse<select name="parent_id" required>
                        <option value="">Select warehouse</option>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?=(int)$warehouse['id']?>"><?=e($warehouse['office_name'].' / '.$warehouse['code'].' '.$warehouse['name'])?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Bin code<input name="code" maxlength="30" required></label>
                    <label>Bin name<input name="name" maxlength="120" required></label>
                    <button class="btn">Add bin</button>
                </form>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="section"><div><h3>Warehouse and bin register</h3><p>Use these locations when recording goods receipts.</p></div></div>
            <div class="scroll"><table>
                <thead><tr><th>Office</th><th>Warehouse</th><th>Bins</th></tr></thead>
                <tbody>
                <?php foreach ($warehouses as $warehouse): ?>
                    <tr>
                        <td><?=e($warehouse['office_name'])?></td>
                        <td><b><?=e($warehouse['code'])?></b><small><?=e($warehouse['name'])?></small></td>
                        <td><?php foreach ($bins[$warehouse['id']] ?? [] as $bin): ?>
                            <div><?=e($bin['code'].' '.$bin['name'])?></div>
                        <?php endforeach; ?><?php if (empty($bins[$warehouse['id']])): ?>No bins added<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$warehouses): ?><tr><td colspan="3">No warehouses in your scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <div class="card" id="bin-stock">
            <div class="section"><div><h3>Bin stock balances</h3><p>Accepted, assigned stock by product and supplier batch.</p></div></div>
            <div class="scroll"><table>
                <thead><tr><th>Office</th><th>Warehouse</th><th>Bin</th><th>Product</th><th>Batch</th><th>On hand</th><?php if (can_access('inventory','edit')): ?><th>Action</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($balances as $balance): ?>
                    <tr>
                        <td><?=e($balance['office_name'])?></td><td><?=e($balance['warehouse_code'])?></td>
                        <td><?=e($balance['bin_code'])?></td><td><?=e($balance['sku'].' '.$balance['product_name'])?></td>
                        <td><?=e($balance['batch_number'])?></td><td><?=e($balance['quantity_on_hand'].' '.$balance['unit'])?></td>
                        <?php if (can_access('inventory','edit')): ?>
                            <td><a href="<?=e(url('inventory-bin-transfers?'.http_build_query(['batch_id'=>$balance['batch_id'],'source_bin_id'=>$balance['bin_id']])))?>">Move stock</a></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$balances): ?><tr><td colspan="<?=can_access('inventory','edit') ? 7 : 6?>">No assigned bin stock in your scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
    exit;
}
