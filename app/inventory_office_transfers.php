<?php
declare(strict_types=1);

function warehouse_transfer_quantity($raw,bool $allowZero): float
{
    if (!is_string($raw) || !preg_match('/\A(?:[0-9]{1,11}(?:\.[0-9]{1,3})?|\.[0-9]{1,3})\z/',trim($raw))
        || (!$allowZero && (float)$raw===0.0)) {
        throw new InvalidArgumentException('Enter a valid quantity with up to three decimal places.');
    }
    return (float)$raw;
}

function warehouse_transfer_bin(array $bins,$raw,bool $required): ?int
{
    if ($raw==='' && !$required) { return null; }
    $id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || !isset($bins[$id])) {
        throw new InvalidArgumentException('Select a bin in the corresponding office.');
    }
    return $id;
}

function warehouse_transfer_items(PDO $pdo,array $transferIds): array
{
    if (!$transferIds) { return []; }
    $params=implode(',',array_fill(0,count($transferIds),'?'));
    $query=$pdo->prepare("SELECT i.*,p.sku,p.name product_name,p.unit,
            sb.code source_bin,sw.code source_warehouse,db.code destination_bin,dw.code destination_warehouse
        FROM inventory_transfer_items i JOIN products p ON p.id=i.product_id
        LEFT JOIN inventory_bins sb ON sb.id=i.source_bin_id LEFT JOIN inventory_warehouses sw ON sw.id=sb.warehouse_id
        LEFT JOIN inventory_bins db ON db.id=i.destination_bin_id LEFT JOIN inventory_warehouses dw ON dw.id=db.warehouse_id
        WHERE i.transfer_id IN ($params) ORDER BY i.transfer_id,i.line_number");
    $query->execute($transferIds);
    $items=[];
    foreach ($query as $row) {
        $items[(int)$row['transfer_id']][]=$row;
    }
    return $items;
}

function warehouse_transfer_item_values(array $item): array
{
    return [
        (int)$item['product_id'],
        (float)$item['quantity'],
        $item['source_bin_id']===null ? null : (int)$item['source_bin_id'],
        $item['destination_bin_id']===null ? null : (int)$item['destination_bin_id'],
    ];
}

function request_warehouse_transfer(PDO $pdo,array $input): int
{
    $source=filter_var($input['source_office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $target=filter_var($input['destination_office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $reason=is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
    $requestKey=$input['request_key'] ?? null;
    $actor=(int)user()['id'];

    if (!$source || !$target || $source===$target
        || !inventory_office_visible($pdo,$source) || !inventory_office_visible($pdo,$target)
        || $reason==='' || mb_strlen($reason)>500 || !is_string($requestKey) || !preg_match('/\A[a-f0-9]{64}\z/',$requestKey)) {
        throw new InvalidArgumentException('Select two different offices in your scope and provide a transfer reason.');
    }

    // Forms opened before the update can still submit their single item.
    $submitted=$input['items'] ?? [$input];
    $count=filter_var($input['item_count'] ?? (isset($input['items']) ? null : 1),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!is_array($submitted) || !$count || count($submitted)!==$count) {
        throw new InvalidArgumentException('Submit at least one complete transfer line.');
    }
    $sourceBins=inventory_bins_for_office($pdo,$source);
    $destinationBins=inventory_bins_for_office($pdo,$target);
    $product=$pdo->prepare('SELECT id FROM products WHERE id=? AND active=1');
    $items=[];
    foreach (array_values($submitted) as $index=>$line) {
        $lineNumber=$index+1;
        try {
            if (!is_array($line)) { throw new InvalidArgumentException('Enter a complete product line.'); }
            $productId=filter_var($line['product_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $product->execute([$productId ?: 0]);
            if (!$product->fetchColumn()) { throw new InvalidArgumentException('Select an active product.'); }
            $items[]=[
                $productId,
                warehouse_transfer_quantity($line['quantity'] ?? null,false),
                warehouse_transfer_bin($sourceBins,$line['source_bin_id'] ?? '',false),
                warehouse_transfer_bin($destinationBins,$line['destination_bin_id'] ?? '',(bool)$destinationBins),
            ];
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('Line '.$lineNumber.': '.$error->getMessage());
        }
    }

    $existing=$pdo->prepare('SELECT t.*,l.source_bin_id,l.destination_bin_id FROM inventory_transfer_locations l
        JOIN inventory_transfers t ON t.id=l.transfer_id WHERE l.request_key=?');
    $existing->execute([$requestKey]);
    $previous=$existing->fetch();
    if ($previous) {
        $id=(int)$previous['id'];
        $previousItems=warehouse_transfer_items($pdo,[$id])[$id] ?? [$previous];
        if ((int)$previous['requested_by']!==$actor || (int)$previous['source_office_id']!==$source
            || (int)$previous['destination_office_id']!==$target || $previous['reason']!==$reason
            || array_map('warehouse_transfer_item_values',$previousItems)!==$items) {
            throw new InvalidArgumentException('This form has already been submitted. Open a new transfer form.');
        }
        return $id;
    }

    $pdo->prepare("INSERT INTO inventory_transfers(transfer_number,source_office_id,destination_office_id,reason,status,requested_by)
        VALUES(?,?,?,?,'requested',?)")->execute(['TMP-'.bin2hex(random_bytes(8)),$source,$target,$reason,$actor]);
    $id=(int)$pdo->lastInsertId();
    $number='JDP-TRF-'.date('Ymd').'-'.str_pad((string)$id,5,'0',STR_PAD_LEFT);
    $pdo->prepare('UPDATE inventory_transfers SET transfer_number=? WHERE id=?')->execute([$number,$id]);
    $pdo->prepare('INSERT INTO inventory_transfer_locations(transfer_id,request_key) VALUES(?,?)')->execute([$id,$requestKey]);
    $insert=$pdo->prepare('INSERT INTO inventory_transfer_items(transfer_id,line_number,product_id,quantity,source_bin_id,destination_bin_id)
        VALUES(?,?,?,?,?,?)');
    foreach ($items as $index=>$item) {
        $insert->execute([$id,$index+1,...$item]);
    }
    audit($pdo,'request','inventory_transfer',$id,[
        'transfer_number'=>$number,'source_office_id'=>$source,'destination_office_id'=>$target,'line_count'=>count($items),
    ]);
    return $id;
}

function progress_warehouse_transfer(PDO $pdo,int $id,string $action,array $input): string
{
    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT t.*,l.source_bin_id,l.destination_bin_id
        FROM inventory_transfers t LEFT JOIN inventory_transfer_locations l ON l.transfer_id=t.id WHERE t.id=? FOR UPDATE');
    $query->execute([$id]);
    $transfer=$query->fetch();
    if (!$transfer) { throw new DomainException('Transfer not found.'); }

    $source=(int)$transfer['source_office_id'];
    $target=(int)$transfer['destination_office_id'];
    $comment=is_string($input['comment'] ?? null) ? trim($input['comment']) : '';
    if (mb_strlen($comment)>500) { throw new InvalidArgumentException('Keep the comment to 500 characters or fewer.'); }

    if ($action==='decide') {
        $decision=$input['decision'] ?? null;
        if (!in_array($decision,['approved','rejected'],true)) { throw new InvalidArgumentException('Choose approve or reject.'); }
        if ($transfer['status']!=='requested' || (int)$transfer['requested_by']===$actor
            || !inventory_office_visible($pdo,$source) || !inventory_office_visible($pdo,$target)) {
            throw new DomainException('Transfer is unavailable, outside your scope, or was requested by you.');
        }
        $pdo->prepare('UPDATE inventory_transfers SET status=?,approved_by=?,approval_comment=?,approved_at=NOW() WHERE id=?')
            ->execute([$decision,$actor,$comment ?: null,$id]);
        audit($pdo,$decision,'inventory_transfer',$id,['comment'=>$comment]);
        return 'Transfer request '.$decision.'.';
    }

    $items=warehouse_transfer_items($pdo,[$id])[$id] ?? [];
    $legacy=!$items && $transfer['product_id']!==null;
    if ($legacy) { $items=[['line_number'=>1]+$transfer]; }
    if (!$items) { throw new DomainException('This transfer has no product lines.'); }

    // Lock stock rows in product order even when users enter the lines in a different order.
    usort($items,static fn($a,$b)=>[(int)$a['product_id'],(int)$a['line_number']] <=> [(int)$b['product_id'],(int)$b['line_number']]);

    if ($action==='dispatch') {
        if ($transfer['status']!=='approved' || !inventory_office_visible($pdo,$source)) {
            throw new DomainException('Only an approved transfer in your source office scope can be dispatched.');
        }
        $debit=$pdo->prepare('UPDATE product_stock SET quantity=quantity-? WHERE product_id=? AND office_id=? AND quantity>=?');
        foreach ($items as $item) {
            [$product,$quantity,$bin]=warehouse_transfer_item_values($item);
            $debit->execute([$quantity,$product,$source,$quantity]);
            if ($debit->rowCount()!==1) {
                throw new DomainException('Line '.$item['line_number'].': insufficient source office stock.');
            }
            try {
                record_stock_movement($pdo,$product,$source,0,$quantity,'adjustment',
                    $legacy ? 'transfer_dispatch' : 'transfer_item_dispatch',(int)$item['id'],$actor,null,null,$bin);
            } catch (DomainException $error) {
                throw new DomainException('Line '.$item['line_number'].': '.$error->getMessage());
            }
        }
        $pdo->prepare("UPDATE inventory_transfers SET status='dispatched',dispatched_by=?,dispatched_at=NOW() WHERE id=?")
            ->execute([$actor,$id]);
        audit($pdo,'dispatch','inventory_transfer',$id,['line_count'=>count($items)]);
        return 'Transfer dispatched. Source stock has been reduced.';
    }

    if ($action!=='receive') { throw new InvalidArgumentException('Unknown warehouse transfer action.'); }
    if ($transfer['status']!=='dispatched' || !inventory_office_visible($pdo,$target)) {
        throw new DomainException('The transfer must be awaiting receipt in your destination office scope.');
    }

    $receiptLines=$input['receipts'] ?? null;
    if ($receiptLines===null && count($items)===1 && isset($input['received_quantity'])) {
        $receiptLines=[(int)$items[0]['id']=>['quantity'=>$input['received_quantity'] ?? null,'comment'=>$comment]];
    }
    if (!is_array($receiptLines) || count($receiptLines)!==count($items)) {
        throw new InvalidArgumentException('Enter a received quantity for every product line.');
    }

    $credit=$pdo->prepare('INSERT INTO product_stock(product_id,office_id,quantity) VALUES(?,?,?)
        ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)');
    $saveReceipt=$pdo->prepare('UPDATE inventory_transfer_items SET received_quantity=?,receipt_comment=? WHERE id=?');
    $receiptAudit=[];
    foreach ($items as $item) {
        $lineId=(int)$item['id'];
        [$product,$quantity,,$bin]=warehouse_transfer_item_values($item);
        $entry=$receiptLines[$lineId] ?? null;
        $receiptComment=is_array($entry) && is_string($entry['comment'] ?? null) ? trim($entry['comment']) : '';
        try {
            if (!is_array($entry)) { throw new InvalidArgumentException('Enter a received quantity.'); }
            $received=warehouse_transfer_quantity($entry['quantity'] ?? null,true);
            if ($received>$quantity) { throw new InvalidArgumentException('The received quantity cannot exceed dispatch.'); }
            if (mb_strlen($receiptComment)>500) { throw new InvalidArgumentException('Keep the shortage reason to 500 characters or fewer.'); }
            if ($received<$quantity && $receiptComment==='') {
                throw new InvalidArgumentException('Enter a shortage reason when the received quantity is below the dispatched quantity.');
            }
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('Line '.$item['line_number'].': '.$error->getMessage());
        }
        $credit->execute([$product,$target,$received]);
        if ($received>0) {
            record_stock_movement($pdo,$product,$target,$received,0,'receipt',
                $legacy ? 'transfer_receive' : 'transfer_item_receive',$lineId,$actor,null,null,$bin);
        }
        if (!$legacy) {
            $saveReceipt->execute([$received,$receiptComment!=='' ? $receiptComment : null,$lineId]);
        }
        $receiptAudit[]=['line_number'=>(int)$item['line_number'],'received_quantity'=>$received,'comment'=>$receiptComment];
    }

    $pdo->prepare("UPDATE inventory_transfers SET status='received',received_quantity=?,received_by=?,received_at=NOW(),receipt_comment=? WHERE id=?")
        ->execute([$legacy ? $received : null,$actor,$legacy && $receiptComment!=='' ? $receiptComment : null,$id]);
    audit($pdo,'receive','inventory_transfer',$id,['lines'=>$receiptAudit]);
    return 'Transfer receipt recorded. Destination stock reflects the quantities received.';
}

function warehouse_transfers_page(PDO $pdo,string $method): never
{
    require_access('inventory','view');
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? '';
        $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $permission=match($action) {'request'=>'create','decide'=>'approve','dispatch','receive'=>'edit',default=>null};
        if (!$permission) {
            flash('Unknown warehouse transfer action.','error');
            go('inventory-transfers');
        }
        require_access('inventory',$permission);
        try {
            if ($action==='decide') { workflow_check_approval_role($pdo,'stock_transfer'); }
            if ($action!=='request' && !$id) { throw new InvalidArgumentException('Select a valid transfer.'); }
            $pdo->beginTransaction();
            if ($action==='request') {
                request_warehouse_transfer($pdo,$_POST);
                $message='Transfer request submitted.';
            } else {
                $message=progress_warehouse_transfer($pdo,$id,$action,$_POST);
            }
            $pdo->commit();
            flash($message);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException || $error instanceof InvalidArgumentException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The inventory action failed. No stock was changed.','error');
            }
        }
        go('inventory-transfers');
    }

    [$office,$region]=scope();
    $officeFilter=' WHERE o.is_active=1';
    $officeArgs=[];
    $transferFilter='';
    $transferArgs=[];
    if ($office!==null) {
        $officeFilter.=' AND o.id=?';
        $officeArgs=[$office];
        $transferFilter=' WHERE t.source_office_id=? OR t.destination_office_id=?';
        $transferArgs=[$office,$office];
    } elseif ($region!==null) {
        $officeFilter.=' AND (o.id=? OR o.region_id=?)';
        $officeArgs=[$region,$region];
        $transferFilter=' WHERE t.source_office_id=? OR t.destination_office_id=? OR so.region_id=? OR dest.region_id=?';
        $transferArgs=[$region,$region,$region,$region];
    }

    $offices=[];
    $bins=[];
    $products=[];
    $canRequest=can_access('inventory','create');
    if ($canRequest) {
        $query=$pdo->prepare('SELECT o.id,o.name FROM offices o'.$officeFilter.' ORDER BY o.name');
        $query->execute($officeArgs);
        $offices=$query->fetchAll();
        $query=$pdo->prepare('SELECT b.id,b.code,b.name,w.code warehouse_code,o.id office_id,o.name office_name
            FROM inventory_bins b JOIN inventory_warehouses w ON w.id=b.warehouse_id
            JOIN offices o ON o.id=w.office_id'.$officeFilter.' ORDER BY o.name,w.code,b.code');
        $query->execute($officeArgs);
        $bins=$query->fetchAll();
        $products=$pdo->query('SELECT id,sku,name,unit FROM products WHERE active=1 ORDER BY name')->fetchAll();
    }
    $query=$pdo->prepare('SELECT t.*,p.sku,p.name product_name,p.unit,so.name source_name,dest.name destination_name,
            u.name requester,a.name approver,x.name dispatcher,y.name receiver,
            sb.code source_bin,sw.code source_warehouse,db.code destination_bin,dw.code destination_warehouse
        FROM inventory_transfers t LEFT JOIN products p ON p.id=t.product_id
        JOIN offices so ON so.id=t.source_office_id JOIN offices dest ON dest.id=t.destination_office_id
        JOIN users u ON u.id=t.requested_by LEFT JOIN users a ON a.id=t.approved_by
        LEFT JOIN users x ON x.id=t.dispatched_by LEFT JOIN users y ON y.id=t.received_by
        LEFT JOIN inventory_transfer_locations l ON l.transfer_id=t.id
        LEFT JOIN inventory_bins sb ON sb.id=l.source_bin_id LEFT JOIN inventory_warehouses sw ON sw.id=sb.warehouse_id
        LEFT JOIN inventory_bins db ON db.id=l.destination_bin_id LEFT JOIN inventory_warehouses dw ON dw.id=db.warehouse_id'
        .$transferFilter.' ORDER BY t.created_at DESC,t.id DESC LIMIT 300');
    $query->execute($transferArgs);
    $rows=$query->fetchAll();
    $items=warehouse_transfer_items($pdo,array_column($rows,'id'));
    show_warehouse_transfers($pdo,$offices,$bins,$products,$rows,$items,$canRequest);
    exit;
}

function show_warehouse_transfers(PDO $pdo,array $offices,array $bins,array $products,array $rows,array $items,bool $canRequest): void
{
    layout('Warehouse transfers',function () use ($pdo,$offices,$bins,$products,$rows,$items,$canRequest) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('inventory'))?>">Inventory</a>
            <a href="<?=e(url('inventory-locations'))?>">Warehouse locations</a>
            <a href="<?=e(url('inventory-bin-transfers'))?>">Bin transfers within an office</a>
        </div>
        <?php if ($canRequest): ?>
            <div class="card formcard">
                <div class="section"><div><h3>Request a transfer between offices</h3>
                    <p>Add the products and quantities moving on this shipment. Each line can use different bins.</p>
                </div></div>
                <?php if (count($offices)<2 || !$products): ?>
                    <p>To request a transfer, you need an active product and two active offices in your scope.</p>
                <?php else: ?>
                    <form method="post" id="warehouse-transfer-form">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="action" value="request">
                        <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                        <?php foreach (['source'=>'Source','destination'=>'Destination'] as $side=>$label): ?>
                            <label><?=$label?> office<select name="<?=$side?>_office_id" required>
                                <option value="">Select office</option>
                                <?php foreach ($offices as $office): ?>
                                    <option value="<?=(int)$office['id']?>"><?=e($office['name'])?></option>
                                <?php endforeach; ?>
                            </select></label>
                        <?php endforeach; ?>
                        <label class="wide">Transfer reason<input name="reason" maxlength="500" required></label>
                        <div class="scroll wide">
                            <table>
                                <thead><tr><th>Product</th><th>Quantity</th><th>Source bin</th><th>Destination bin</th><th>Action</th></tr></thead>
                                <tbody id="warehouse-transfer-items"><?php warehouse_transfer_input_row(0,$products,$bins); ?></tbody>
                            </table>
                        </div>
                        <input type="hidden" name="item_count" value="1">
                        <div class="actions wide">
                            <button type="button" class="btn btn-light" id="add-transfer-item" hidden>Add product line</button>
                            <button class="btn">Submit transfer request</button>
                        </div>
                    </form>
                    <template id="warehouse-transfer-item-template"><?php warehouse_transfer_input_row('__index__',$products,$bins); ?></template>
                    <script>
                    (() => {
                        const form = document.getElementById('warehouse-transfer-form');
                        const rows = document.getElementById('warehouse-transfer-items');
                        const template = document.getElementById('warehouse-transfer-item-template');
                        const add = document.getElementById('add-transfer-item');
                        let nextIndex = 1;
                        const refresh = () => {
                            for (const row of rows.rows) {
                                for (const side of ['source', 'destination']) {
                                    const office = form.elements[side + '_office_id'];
                                    const select = row.querySelector('[data-bin-side="' + side + '"]');
                                    let matching = 0;
                                    for (const option of select.options) {
                                        if (!option.value) continue;
                                        const available = option.dataset.office === office.value;
                                        option.hidden = !available;
                                        option.disabled = !available;
                                        if (available) matching++;
                                    }
                                    if (select.selectedOptions[0]?.disabled) select.value = '';
                                    select.disabled = matching === 0;
                                    select.required = side === 'destination' && matching > 0;
                                    if (side === 'destination') {
                                        select.options[0].text = matching ? 'Select destination bin' : 'Office stock (no bins configured)';
                                    }
                                }
                                row.querySelector('[data-remove-transfer-item]').hidden = rows.rows.length === 1;
                            }
                            form.elements.item_count.value = rows.rows.length;
                        };
                        add.hidden = false;
                        add.addEventListener('click', () => {
                            const row = template.content.firstElementChild.cloneNode(true);
                            for (const field of row.querySelectorAll('[name]')) {
                                field.name = field.name.replace('__index__', String(nextIndex));
                            }
                            nextIndex++;
                            rows.append(row);
                            refresh();
                            row.querySelector('select').focus();
                        });
                        rows.addEventListener('click', event => {
                            const remove = event.target.closest('[data-remove-transfer-item]');
                            if (remove && rows.rows.length > 1) {
                                remove.closest('tr').remove();
                                refresh();
                                add.focus();
                            }
                        });
                        form.elements.source_office_id.addEventListener('change', refresh);
                        form.elements.destination_office_id.addEventListener('change', refresh);
                        refresh();
                    })();
                    </script>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="section"><div><h3>Transfer register</h3><p>Current status and stock locations for the offices in your scope.</p></div></div>
            <div class="scroll"><table>
                <thead><tr><th>Transfer</th><th>Offices</th><th>Product lines</th><th>Reason</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $sourceVisible=inventory_office_visible($pdo,(int)$row['source_office_id']);
                    $destinationVisible=inventory_office_visible($pdo,(int)$row['destination_office_id']);
                    $id=(int)$row['id'];
                    $lines=$items[$id] ?? ($row['product_id']===null ? [] : [['line_number'=>1]+$row]);
                    ?>
                    <tr>
                        <td><b><?=e($row['transfer_number'])?></b><small>By <?=e($row['requester'])?></small></td>
                        <td><?=e($row['source_name'])?><small>To <?=e($row['destination_name'])?></small></td>
                        <td>
                            <?php foreach ($lines as $line): ?>
                                <div>
                                    <strong><?=e($line['sku'].' '.$line['product_name'])?></strong>
                                    <small><?=e($line['quantity'].' '.$line['unit'])?> requested<?php if ($line['received_quantity']!==null): ?>, <?=e($line['received_quantity'].' '.$line['unit'])?> received<?php endif; ?></small>
                                    <small>From <?=e($line['source_bin'] ? $line['source_warehouse'].' / '.$line['source_bin'] : 'office stock (FIFO)')?> to
                                    <?=e($line['destination_bin'] ? $line['destination_warehouse'].' / '.$line['destination_bin'] : 'office stock')?></small>
                                    <?php if ($line['receipt_comment']): ?><small>Receipt: <?=e($line['receipt_comment'])?></small><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </td>
                        <td><?=e($row['reason'])?></td>
                        <td><?=e(ucfirst($row['status']))?>
                            <?php if ($row['approver']): ?><small>Decision by <?=e($row['approver'])?></small><?php endif; ?>
                            <?php if ($row['dispatcher']): ?><small>Dispatched by <?=e($row['dispatcher'])?></small><?php endif; ?>
                            <?php if ($row['receiver']): ?><small>Received by <?=e($row['receiver'])?></small><?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['status']==='requested' && $sourceVisible && $destinationVisible && can_access('inventory','approve') && (int)$row['requested_by']!==(int)user()['id']): ?>
                                <form method="post">
                                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                                    <input type="hidden" name="action" value="decide">
                                    <input type="hidden" name="id" value="<?=$id?>">
                                    <input name="comment" maxlength="500" aria-label="Decision comment" placeholder="Decision comment">
                                    <button class="btn" name="decision" value="approved">Approve</button>
                                    <button class="btn btn-light" name="decision" value="rejected">Reject</button>
                                </form>
                            <?php elseif ($row['status']==='approved' && $sourceVisible && can_access('inventory','edit')): ?>
                                <form method="post">
                                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                                    <input type="hidden" name="action" value="dispatch">
                                    <input type="hidden" name="id" value="<?=$id?>">
                                    <button class="btn">Dispatch</button>
                                </form>
                            <?php elseif ($lines && $row['status']==='dispatched' && $destinationVisible && can_access('inventory','edit')): ?>
                                <form method="post">
                                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                                    <input type="hidden" name="action" value="receive">
                                    <input type="hidden" name="id" value="<?=$id?>">
                                    <?php foreach ($lines as $line): $lineId=(int)$line['id']; ?>
                                        <fieldset>
                                            <legend><?=e($line['line_number'].'. '.$line['sku'].' '.$line['product_name'])?></legend>
                                            <label>Received quantity (<?=e($line['unit'])?>)<input name="receipts[<?=$lineId?>][quantity]" type="number" min="0" step="0.001"
                                                max="<?=e($line['quantity'])?>" value="<?=e($line['quantity'])?>" required></label>
                                            <label>Shortage reason<input name="receipts[<?=$lineId?>][comment]" maxlength="500"></label>
                                        </fieldset>
                                    <?php endforeach; ?>
                                    <button class="btn">Record receipt</button>
                                </form>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="6">No stock transfers requested.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
}

function warehouse_transfer_input_row(int|string $index,array $products,array $bins): void
{
    ?>
    <tr>
        <td><select name="items[<?=$index?>][product_id]" aria-label="Product" required>
            <option value="">Select product</option>
            <?php foreach ($products as $product): ?>
                <option value="<?=(int)$product['id']?>"><?=e($product['sku'].' '.$product['name'].' ('.$product['unit'].')')?></option>
            <?php endforeach; ?>
        </select></td>
        <td><input name="items[<?=$index?>][quantity]" aria-label="Quantity" type="number"
            min="0.001" max="99999999999.999" step="0.001" required></td>
        <?php foreach (['source'=>'Source','destination'=>'Destination'] as $side=>$label): ?>
            <td><select name="items[<?=$index?>][<?=$side?>_bin_id]" data-bin-side="<?=$side?>" aria-label="<?=$label?> bin">
                <option value=""><?=$side==='source' ? 'Office stock (FIFO)' : 'Select bin if configured'?></option>
                <?php foreach ($bins as $bin): ?>
                    <option value="<?=(int)$bin['id']?>" data-office="<?=(int)$bin['office_id']?>">
                        <?=e($bin['office_name'].' / '.$bin['warehouse_code'].' / '.$bin['code'].' '.$bin['name'])?>
                    </option>
                <?php endforeach; ?>
            </select></td>
        <?php endforeach; ?>
        <td><button type="button" class="btn btn-light" data-remove-transfer-item hidden>Remove</button></td>
    </tr>
    <?php
}
