<?php
declare(strict_types=1);

function inventory_age_source(PDO $pdo,int $id,bool $lock=false): array
{
    $query=$pdo->prepare('SELECT b.*,p.sku,p.name AS product_name,p.unit,o.name AS office_name
        FROM inventory_batches b JOIN products p ON p.id=b.product_id JOIN offices o ON o.id=b.office_id WHERE b.id=?');
    $query->execute([$id]);
    $batch=$query->fetch();
    if (!$batch || !inventory_office_visible($pdo,(int)$batch['office_id'])) {
        throw new DomainException('This batch is unavailable in your office scope.');
    }
    if (!$lock) {
        return $batch;
    }

    // Match the stock-movement lock order before changing batch or bin quantities.
    $query=$pdo->prepare('SELECT quantity FROM product_stock WHERE product_id=? AND office_id=? FOR UPDATE');
    $query->execute([$batch['product_id'],$batch['office_id']]);
    $batch['book_quantity']=$query->fetchColumn();
    $query=$pdo->prepare('SELECT received_on,quantity_on_hand FROM inventory_batches WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $latest=$query->fetch();
    if (!$latest) {
        throw new DomainException('This batch is no longer available.');
    }
    return $latest+$batch;
}

function inventory_age_milli(string $quantity): int
{
    $sign=str_starts_with($quantity,'-') ? -1 : 1;
    [$whole,$fraction]=array_pad(explode('.',ltrim($quantity,'-'),2),2,'');
    return $sign*((int)$whole*1000+(int)str_pad($fraction,3,'0'));
}

function inventory_age_decimal(int $milli): string
{
    return intdiv($milli,1000).'.'.str_pad((string)($milli%1000),3,'0',STR_PAD_LEFT);
}

function inventory_age_bins(PDO $pdo,int $batchId,bool $lock=false): array
{
    $query=$pdo->prepare('SELECT s.bin_id,s.quantity_on_hand,i.code,w.code AS warehouse_code,w.office_id
        FROM inventory_bin_balances s JOIN inventory_bins i ON i.id=s.bin_id
        JOIN inventory_warehouses w ON w.id=i.warehouse_id
        WHERE s.batch_id=? AND s.quantity_on_hand>0 ORDER BY s.bin_id'.($lock ? ' FOR UPDATE' : ''));
    $query->execute([$batchId]);
    return $query->fetchAll();
}

function inventory_age_snapshot(PDO $pdo,array $batch): array
{
    if ($batch['received_on']!==null || (float)$batch['quantity_on_hand']<=0) {
        throw new DomainException('Choose an undated batch with stock on hand.');
    }
    $stock=$pdo->prepare('SELECT quantity_on_hand FROM inventory_batches
        WHERE product_id=? AND office_id=? ORDER BY id FOR UPDATE');
    $stock->execute([$batch['product_id'],$batch['office_id']]);
    $batchTotal=array_sum(array_map('inventory_age_milli',$stock->fetchAll(PDO::FETCH_COLUMN)));
    if ($batch['book_quantity']===false || $batchTotal!==inventory_age_milli($batch['book_quantity'])) {
        throw new DomainException('Reconcile the office stock and batch ledger before recovering receipt dates.');
    }

    $quantity=inventory_age_milli($batch['quantity_on_hand']);
    $locations=[0=>$quantity];
    foreach (inventory_age_bins($pdo,(int)$batch['id'],true) as $bin) {
        if ((int)$bin['office_id']!==(int)$batch['office_id']) {
            throw new DomainException('Reconcile the batch location before recovering receipt dates.');
        }
        $amount=inventory_age_milli($bin['quantity_on_hand']);
        $locations[(int)$bin['bin_id']]=$amount;
        $locations[0]-=$amount;
    }
    if ($locations[0]<0) {
        throw new DomainException('Bin quantities exceed the batch balance. Reconcile the batch before recovering dates.');
    }
    $query=$pdo->prepare('SELECT id FROM inventory_batch_movements WHERE batch_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $query->execute([$batch['id']]);
    return ['quantity'=>$quantity,'locations'=>$locations,'last_movement'=>(int)$query->fetchColumn()];
}

function inventory_age_parse_lines($input): array
{
    if (!is_array($input) || !$input || count($input)>20) {
        throw new DomainException('Enter between one and 20 documented receipt lines.');
    }
    $lines=[];
    foreach ($input as $line) {
        $quantity=$line['quantity'] ?? null;
        $date=$line['received_on'] ?? null;
        $reference=$line['reference'] ?? null;
        $bin=$line['bin_id'] ?? null;
        $binId=filter_var($bin,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_string($quantity) || !preg_match('/\A[0-9]{1,11}(?:\.[0-9]{1,3})?\z/',trim($quantity))
            || ($milli=inventory_age_milli(trim($quantity)))<=0 || $binId===false
            || !is_string($date) || str_contains($date,"\0") || !valid_iso_date($date)
            || $date<'1000-01-01' || $date>date('Y-m-d') || !is_string($reference) || !mb_check_encoding($reference,'UTF-8')
            || trim($reference)==='' || mb_strlen(trim($reference))>200) {
            throw new DomainException('For every line, enter a positive quantity, its current location, a past or current receipt date, and a source reference.');
        }
        $lines[]=[$milli,$binId,$date,trim($reference)];
    }
    return $lines;
}

function submit_inventory_age_recovery(PDO $pdo,int $batchId,$input,$requestKey): int
{
    if (!is_string($requestKey) || !preg_match('/\A[a-f0-9]{64}\z/',$requestKey)) {
        throw new DomainException('Open a new batch recovery form.');
    }
    $lines=inventory_age_parse_lines($input);
    $actor=(int)user()['id'];
    $batch=inventory_age_source($pdo,$batchId,true);
    $hash=hash('sha256',json_encode($lines,JSON_THROW_ON_ERROR));
    $query=$pdo->prepare('SELECT id,batch_id,requested_by,payload_hash FROM inventory_age_recoveries WHERE request_key=? FOR UPDATE');
    $query->execute([$requestKey]);
    if ($previous=$query->fetch()) {
        if ((int)$previous['batch_id']!==$batchId || (int)$previous['requested_by']!==$actor || $previous['payload_hash']!==$hash) {
            throw new DomainException('This form has already been used. Open a new form.');
        }
        return (int)$previous['id'];
    }

    $snapshot=inventory_age_snapshot($pdo,$batch);
    $remaining=$snapshot['locations'];
    foreach ($lines as [$quantity,$binId]) {
        if (!isset($remaining[$binId]) || $quantity>$remaining[$binId]) {
            throw new DomainException('The documented quantity exceeds what is on hand in that location.');
        }
        $remaining[$binId]-=$quantity;
    }

    $pdo->prepare('INSERT INTO inventory_age_recoveries(batch_id,snapshot,requested_by,request_key,payload_hash)
        VALUES(?,?,?,?,?)')->execute([$batchId,json_encode($snapshot,JSON_THROW_ON_ERROR),$actor,$requestKey,$hash]);
    $id=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO inventory_age_recovery_lines
        (recovery_id,line_number,quantity,bin_id,received_on,source_reference) VALUES(?,?,?,?,?,?)');
    foreach ($lines as $index=>[$quantity,$binId,$date,$reference]) {
        $insert->execute([$id,$index+1,inventory_age_decimal($quantity),$binId ?: null,$date,$reference]);
    }
    audit($pdo,'request','inventory_age_recovery',$id,[
        'office_id'=>(int)$batch['office_id'],'batch_id'=>$batchId,'lines'=>count($lines),
    ]);
    return $id;
}

function review_inventory_age_recovery(PDO $pdo,int $id,string $action,$comment): void
{
    if (!in_array($action,['approve','reject'],true) || !is_string($comment)
        || trim($comment)==='' || mb_strlen(trim($comment))>500) {
        throw new DomainException('Enter a review comment of up to 500 characters.');
    }
    $query=$pdo->prepare('SELECT batch_id FROM inventory_age_recoveries WHERE id=?');
    $query->execute([$id]);
    $batchId=(int)$query->fetchColumn();
    $batch=inventory_age_source($pdo,$batchId,true);
    $query=$pdo->prepare('SELECT * FROM inventory_age_recoveries WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $request=$query->fetch();
    $actor=(int)user()['id'];
    if (!$request || $request['status']!=='pending' || (int)$request['requested_by']===$actor) {
        throw new DomainException('A different inventory approver must review this pending request.');
    }
    if ($action==='approve') {
        $snapshot=json_decode($request['snapshot'],true,512,JSON_THROW_ON_ERROR);
        if (inventory_age_snapshot($pdo,$batch)!==$snapshot) {
            throw new DomainException('The batch or bin quantities changed. Reject this request and submit a fresh one.');
        }
        post_inventory_age_recovery($pdo,$batch,$id,$actor);
    }
    $status=$action==='approve' ? 'approved' : 'rejected';
    $pdo->prepare('UPDATE inventory_age_recoveries SET status=?,reviewed_by=?,review_comment=?,reviewed_at=NOW() WHERE id=?')
        ->execute([$status,$actor,trim($comment),$id]);
    audit($pdo,$action,'inventory_age_recovery',$id,[
        'office_id'=>(int)$batch['office_id'],'batch_id'=>$batchId,'comment'=>trim($comment),
    ]);
}

function post_inventory_age_recovery(PDO $pdo,array $batch,int $id,int $actor): void
{
    $query=$pdo->prepare('SELECT * FROM inventory_age_recovery_lines WHERE recovery_id=? ORDER BY line_number');
    $query->execute([$id]);
    $lines=$query->fetchAll();
    $batchId=(int)$batch['id'];
    $debit=$pdo->prepare('UPDATE inventory_batches SET quantity_on_hand=quantity_on_hand-? WHERE id=? AND quantity_on_hand>=?');
    $insert=$pdo->prepare('INSERT INTO inventory_batches(product_id,office_id,batch_number,received_on,quantity_on_hand)
        VALUES(?,?,?,?,?)');
    $debitBin=$pdo->prepare('UPDATE inventory_bin_balances SET quantity_on_hand=quantity_on_hand-?
        WHERE batch_id=? AND bin_id=? AND quantity_on_hand>=?');
    $insertBin=$pdo->prepare('INSERT INTO inventory_bin_balances(batch_id,bin_id,quantity_on_hand) VALUES(?,?,?)');
    $event=$pdo->prepare("INSERT INTO inventory_batch_movements(batch_id,quantity_in,quantity_out,source_type,source_id,created_by)
        VALUES(?,?,?,'inventory_age_recovery',?,?)");
    $link=$pdo->prepare('UPDATE inventory_age_recovery_lines SET dated_batch_id=? WHERE id=?');
    foreach ($lines as $line) {
        $quantity=$line['quantity'];
        $debit->execute([$quantity,$batchId,$quantity]);
        if ($debit->rowCount()!==1) {
            throw new DomainException('The source batch has insufficient stock for recovery.');
        }
        $number='DATED-'.$id.'-'.$line['line_number'];
        $insert->execute([$batch['product_id'],$batch['office_id'],$number,$line['received_on'],$quantity]);
        $datedBatch=(int)$pdo->lastInsertId();
        if ($line['bin_id']!==null) {
            $debitBin->execute([$quantity,$batchId,$line['bin_id'],$quantity]);
            if ($debitBin->rowCount()!==1) {
                throw new DomainException('The source bin has insufficient stock for recovery.');
            }
            $insertBin->execute([$datedBatch,$line['bin_id'],$quantity]);
        }
        $event->execute([$batchId,0,$quantity,$id,$actor]);
        $event->execute([$datedBatch,$quantity,0,$id,$actor]);
        $link->execute([$datedBatch,$line['id']]);
    }
}

function inventory_age_recovery_page(PDO $pdo,string $method): never
{
    require_access('inventory','view');
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? '';
        $id=(int)($_POST['id'] ?? 0);
        $batchId=(int)($_POST['batch_id'] ?? 0);
        require_access('inventory',$action==='submit' ? 'edit' : 'approve');
        try {
            $pdo->beginTransaction();
            if ($action==='submit') {
                $id=submit_inventory_age_recovery($pdo,$batchId,$_POST['lines'] ?? null,$_POST['request_key'] ?? null);
                $message='Receipt evidence submitted for independent review.';
            } else {
                workflow_check_approval_role($pdo,'inventory_age_recovery');
                review_inventory_age_recovery($pdo,$id,$action,$_POST['comment'] ?? null);
                $message=$action==='approve' ? 'Verified quantities assigned to dated batches.' : 'Recovery request rejected.';
            }
            $pdo->commit();
            flash($message);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log('Inventory receipt date recovery failed: '.$error->getMessage());
                flash('The recovery could not be saved. Please review the batch and try again.','error');
            }
        }
        go('inventory-age-recovery'.($id>0 ? '?id='.$id : ($batchId>0 ? '?batch_id='.$batchId : '')));
    }

    $args=[];
    $scope=workflow_scope_filter('b.office_id','o.region_id',$args);
    $query=$pdo->prepare('SELECT r.*,b.batch_number,p.sku,p.unit,o.name AS office_name,
        maker.name AS maker_name,reviewer.name AS reviewer_name,
        (SELECT SUM(l.quantity) FROM inventory_age_recovery_lines l WHERE l.recovery_id=r.id) AS allocated
        FROM inventory_age_recoveries r JOIN inventory_batches b ON b.id=r.batch_id
        JOIN products p ON p.id=b.product_id JOIN offices o ON o.id=b.office_id
        JOIN users maker ON maker.id=r.requested_by LEFT JOIN users reviewer ON reviewer.id=r.reviewed_by
        WHERE o.is_active=1'.$scope.
        (!empty($_GET['id']) ? ' AND r.id=?' : " ORDER BY r.status='pending' DESC,r.id DESC LIMIT 100"));

    if (!empty($_GET['id'])) {
        $query->execute([...$args,(int)$_GET['id']]);
        $request=$query->fetch();
        if (!$request) {
            http_response_code(404);
            exit('Recovery request unavailable.');
        }
        $query=$pdo->prepare('SELECT l.*,i.code AS bin_code,w.code AS warehouse_code,b.batch_number AS dated_batch_number
            FROM inventory_age_recovery_lines l LEFT JOIN inventory_bins i ON i.id=l.bin_id
            LEFT JOIN inventory_warehouses w ON w.id=i.warehouse_id LEFT JOIN inventory_batches b ON b.id=l.dated_batch_id
            WHERE l.recovery_id=? ORDER BY l.line_number');
        $query->execute([$request['id']]);
        show_inventory_age_review($request,$query->fetchAll());
    } elseif (!empty($_GET['batch_id'])) {
        try {
            $batch=inventory_age_source($pdo,(int)$_GET['batch_id']);
        } catch (DomainException $error) {
            http_response_code(404);
            exit(e($error->getMessage()));
        }
        show_inventory_age_form($batch,inventory_age_bins($pdo,(int)$batch['id']));
    } else {
        $query->execute($args);
        $requests=$query->fetchAll();
        $query=$pdo->prepare('SELECT b.id,b.batch_number,b.quantity_on_hand,p.sku,p.name AS product_name,p.unit,o.name AS office_name
            FROM inventory_batches b JOIN products p ON p.id=b.product_id JOIN offices o ON o.id=b.office_id
            WHERE b.received_on IS NULL AND b.quantity_on_hand>0 AND o.is_active=1'.$scope.'
            ORDER BY o.name,p.sku,b.id LIMIT 100');
        $query->execute($args);
        show_inventory_age_list($query->fetchAll(),$requests);
    }
    exit;
}
