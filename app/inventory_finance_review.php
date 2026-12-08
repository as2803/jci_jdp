<?php
declare(strict_types=1);

function take_inventory_finance_snapshot(PDO $pdo,int $office,string $name,string $key): int
{
    if ($name==='' || mb_strlen($name)>120 || !preg_match('/\A[a-f0-9]{64}\z/',$key)
        || !inventory_office_visible($pdo,$office)) {
        throw new DomainException('Choose an active office in your scope and enter a reconciliation name.');
    }
    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT id,office_id,name,created_by FROM inventory_finance_reviews WHERE request_key=?');
    $query->execute([$key]);
    if ($previous=$query->fetch()) {
        if ((int)$previous['created_by']!==$actor || (int)$previous['office_id']!==$office || $previous['name']!==$name) {
            throw new DomainException('This snapshot form has already been used.');
        }
        return (int)$previous['id'];
    }
    $query=$pdo->prepare('SELECT p.sku,p.name,p.unit,SUM(t.book) book_qty,SUM(t.batch) batch_qty,
            SUM(t.bin) bin_qty,SUM(t.movement) movement_qty
        FROM (
            SELECT product_id,quantity book,0 batch,0 bin,0 movement FROM product_stock WHERE office_id=?
            UNION ALL SELECT product_id,0,quantity_on_hand,0,0 FROM inventory_batches WHERE office_id=?
            UNION ALL SELECT b.product_id,0,0,s.quantity_on_hand,0 FROM inventory_bin_balances s
                JOIN inventory_batches b ON b.id=s.batch_id WHERE b.office_id=?
            UNION ALL SELECT product_id,0,0,0,quantity_in-quantity_out FROM stock_movements WHERE office_id=?
        ) t JOIN products p ON p.id=t.product_id
        GROUP BY p.id,p.sku,p.name,p.unit ORDER BY p.sku');
    $query->execute([$office,$office,$office,$office]);
    $balances=$query->fetchAll();
    if (!$balances) { throw new DomainException('There are no recorded inventory balances for this office.'); }

    $pdo->prepare('INSERT INTO inventory_finance_reviews(office_id,name,snapshot_on,created_by,request_key) VALUES(?,?,?,?,?)')
        ->execute([$office,$name,date('Y-m-d'),$actor,$key]);
    $id=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO inventory_finance_snapshot_lines
        (review_id,sku,product_name,unit,book_qty,batch_qty,bin_qty,movement_qty) VALUES(?,?,?,?,?,?,?,?)');
    foreach ($balances as $row) {
        $insert->execute([$id,$row['sku'],$row['name'],$row['unit'],$row['book_qty'],$row['batch_qty'],$row['bin_qty'],$row['movement_qty']]);
    }
    audit($pdo,'snapshot','inventory_finance_review',$id,['office_id'=>$office,'rows'=>count($balances)]);
    return $id;
}

function read_inventory_finance_schedule(array $upload): array
{
    $name=$upload['tmp_name'] ?? null;
    $size=$upload['size'] ?? null;
    if (($upload['error'] ?? null)!==UPLOAD_ERR_OK || !is_string($name) || !is_uploaded_file($name)
        || !is_int($size) || $size<1 || $size>2*1024*1024) {
        throw new DomainException('Upload a CSV schedule up to 2 MB.');
    }

    $stream=fopen($name,'rb');
    if (!$stream) { throw new DomainException('The finance schedule could not be opened.'); }
    try {
        return parse_inventory_finance_schedule($stream);
    } finally {
        fclose($stream);
    }
}

function parse_inventory_finance_schedule($stream): array
{
    $header=fgetcsv($stream,0,',','"','');
    if (!$header) { throw new DomainException('The finance schedule is empty.'); }
    $header[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$header[0]);
    if (array_map(static fn($value)=>strtolower(trim((string)$value)),$header)!==['sku','quantity','carrying_value']) {
        throw new DomainException('Use the CSV columns sku, quantity, carrying_value in that order.');
    }
    $lines=[];
    $line=1;
    while (($row=fgetcsv($stream,0,',','"',''))!==false) {
        $line++;
        if ($row===[null]) { continue; }
        if (count($row)!==3) { throw new DomainException('CSV row '.$line.' must have three fields.'); }
        [$sku,$quantity,$value]=array_map(static fn($value)=>trim((string)$value),$row);
        $normalized=mb_strtoupper($sku);
        if ($sku==='' || mb_strlen($sku)>40 || !mb_check_encoding($sku,'UTF-8') || preg_match('/[\x00-\x1f\x7f]/',$sku)
            || isset($lines[$normalized]) || !preg_match('/\A-?[0-9]{1,14}(?:\.[0-9]{1,3})?\z/',$quantity)
            || !preg_match('/\A-?[0-9]{1,14}(?:\.[0-9]{1,2})?\z/',$value)) {
            throw new DomainException('Check CSV row '.$line.' for a duplicate or invalid SKU, quantity or carrying value.');
        }
        $lines[$normalized]=[$sku,$quantity,$value];
    }
    if (!$lines) { throw new DomainException('The schedule must contain at least one SKU line.'); }
    return array_values($lines);
}

function inventory_finance_submission(PDO $pdo,int $review): ?array
{
    $query=$pdo->prepare('SELECT s.*,u.name submitter,
            COALESCE((SELECT SUM(l.carrying_value) FROM inventory_finance_schedule_lines l WHERE l.submission_id=s.id),0) schedule_total,
            s.gl_value-COALESCE((SELECT SUM(l.carrying_value) FROM inventory_finance_schedule_lines l WHERE l.submission_id=s.id),0) gl_difference
        FROM inventory_finance_submissions s JOIN users u ON u.id=s.submitted_by
        WHERE s.review_id=? ORDER BY s.id DESC LIMIT 1');
    $query->execute([$review]);
    return $query->fetch() ?: null;
}

function inventory_finance_comparison(PDO $pdo,int $review,int $submission): array
{
    $query=$pdo->prepare('SELECT s.sku COLLATE utf8mb4_unicode_ci AS sku,s.product_name,s.unit,s.book_qty,s.batch_qty,s.bin_qty,s.movement_qty,
            f.finance_qty,f.carrying_value,
            (s.book_qty<>s.batch_qty OR s.book_qty<>s.movement_qty OR s.bin_qty>s.batch_qty) internal_exception,
            CASE WHEN f.sku IS NULL THEN NULL ELSE s.book_qty-f.finance_qty END quantity_difference,0 finance_only
        FROM inventory_finance_snapshot_lines s
        LEFT JOIN inventory_finance_schedule_lines f ON f.submission_id=? AND f.sku COLLATE utf8mb4_unicode_ci=s.sku
        WHERE s.review_id=?
        UNION ALL
        SELECT f.sku,NULL,NULL,0,0,0,0,f.finance_qty,f.carrying_value,0,-f.finance_qty,1
        FROM inventory_finance_schedule_lines f
        LEFT JOIN inventory_finance_snapshot_lines s ON s.review_id=? AND s.sku=f.sku COLLATE utf8mb4_unicode_ci
        WHERE f.submission_id=? AND s.sku IS NULL ORDER BY sku');
    $query->execute([$submission,$review,$review,$submission]);
    return $query->fetchAll();
}

function inventory_finance_issue(array $row,bool $hasSubmission): string
{
    $issues=[];
    if ($row['internal_exception']) { $issues[]='Stock, batch, bin or movement variance'; }
    if ($hasSubmission) {
        if ($row['finance_only'] && ((float)$row['finance_qty']!==0.0 || (float)$row['carrying_value']!==0.0)) {
            $issues[]='Finance-only SKU';
        } elseif ($row['finance_qty']===null && (float)$row['book_qty']!==0.0) {
            $issues[]='Missing finance quantity';
        } elseif ($row['quantity_difference']!==null && (float)$row['quantity_difference']!==0.0) {
            $issues[]='Quantity variance';
        }
    }
    return implode(', ',$issues);
}

function update_inventory_finance_review(PDO $pdo,int $id,string $action,array $input,array $financeLines): string
{
    $query=$pdo->prepare('SELECT * FROM inventory_finance_reviews WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $review=$query->fetch();
    if (!$review || !inventory_office_visible($pdo,(int)$review['office_id'])) {
        throw new DomainException('Reconciliation not found in your office scope.');
    }

    $actor=(int)user()['id'];
    if ($action==='submit') {
        if (!in_array($review['status'],['draft','returned'],true)) { throw new DomainException('Only draft or returned reconciliations can be submitted.'); }
        $scheduleRef=is_string($input['schedule_reference'] ?? null) ? trim($input['schedule_reference']) : '';
        $ledgerRef=is_string($input['gl_reference'] ?? null) ? trim($input['gl_reference']) : '';
        $gl=is_string($input['gl_value'] ?? null) ? trim($input['gl_value']) : '';
        $cutoff=$input['finance_on'] ?? null;
        if (!$financeLines || $scheduleRef==='' || $ledgerRef==='' || mb_strlen($scheduleRef)>200 || mb_strlen($ledgerRef)>200
            || !preg_match('/\A-?[0-9]{1,14}(?:\.[0-9]{1,2})?\z/',$gl) || $cutoff!==$review['snapshot_on']
            || ($input['cutoff_confirmed'] ?? null)!=='1') {
            throw new DomainException('Enter both finance references, the GL value in INR, and the stock snapshot date as the finance cutoff.');
        }
        $pdo->prepare('INSERT INTO inventory_finance_submissions(review_id,finance_on,schedule_reference,gl_reference,gl_value,submitted_by)
            VALUES(?,?,?,?,?,?)')->execute([$id,$cutoff,$scheduleRef,$ledgerRef,$gl,$actor]);
        $submission=(int)$pdo->lastInsertId();
        $insert=$pdo->prepare('INSERT INTO inventory_finance_schedule_lines(submission_id,sku,finance_qty,carrying_value) VALUES(?,?,?,?)');
        foreach ($financeLines as $line) { $insert->execute([$submission,...$line]); }
        $pdo->prepare("UPDATE inventory_finance_reviews SET status='submitted' WHERE id=?")->execute([$id]);
        audit($pdo,'submit','inventory_finance_review',$id,['submission_id'=>$submission,'references'=>[$scheduleRef,$ledgerRef]]);
        return 'Finance schedule submitted for independent review.';
    }

    $submission=inventory_finance_submission($pdo,$id);
    if ($review['status']!=='submitted' || !$submission || $actor===(int)$submission['submitted_by'] || $actor===(int)$review['created_by']) {
        throw new DomainException('A reviewer who neither captured the snapshot nor submitted the finance schedule must review this reconciliation.');
    }
    $comment=is_string($input['comment'] ?? null) ? trim($input['comment']) : '';
    if ($comment==='' || mb_strlen($comment)>500) {
        throw new DomainException('Enter a review comment of up to 500 characters.');
    }
    $status='returned';
    $evidence=null;
    if ($action==='approve') {
        $evidence=is_string($input['uat_reference'] ?? null) ? trim($input['uat_reference']) : '';
        if ($evidence==='' || mb_strlen($evidence)>200) { throw new DomainException('Enter the completed UAT evidence reference.'); }
        $comparison=inventory_finance_comparison($pdo,$id,(int)$submission['id']);
        if ((float)$submission['gl_difference']!==0.0
            || array_filter($comparison,static fn($line)=>inventory_finance_issue($line,true)!=='')) {
            throw new DomainException('Resolve all quantity, ledger and GL differences before sign-off.');
        }
        $status='approved';
    } elseif ($action!=='return') {
        throw new DomainException('Choose a valid review action.');
    }

    $pdo->prepare('UPDATE inventory_finance_reviews SET status=?,reviewed_by=?,reviewed_at=NOW(),review_comment=?,uat_reference=? WHERE id=?')
        ->execute([$status,$actor,$comment,$evidence,$id]);
    audit($pdo,$status,'inventory_finance_review',$id,[
        'submission_id'=>(int)$submission['id'],'comment'=>$comment,'uat_reference'=>$evidence,
    ]);
    return $status==='approved' ? 'Reconciliation and UAT evidence signed off.' : 'Reconciliation returned for correction.';
}

function inventory_finance_review_page(PDO $pdo,string $method): never
{
    auth();
    if (!can_access('inventory') && !can_access('finance')) {
        http_response_code(403);
        exit('Inventory or Finance access is required.');
    }
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        $permission=match($action) {'capture','submit'=>'create','return','approve'=>'approve',default=>null};
        if (!$permission) { http_response_code(405); exit; }
        require_access($action==='capture' ? 'inventory' : 'finance','view');
        require_access($action==='capture' ? 'inventory' : 'finance',$permission);
        try {
            if ($permission==='approve') { workflow_check_approval_role($pdo,'inventory_finance_review'); }
            $lines=$action==='submit' ? read_inventory_finance_schedule($_FILES['finance_schedule'] ?? []) : [];
            $pdo->beginTransaction();
            if ($action==='capture') {
                $office=filter_var($_POST['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
                $name=is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
                $key=is_string($_POST['request_key'] ?? null) ? $_POST['request_key'] : '';
                $id=take_inventory_finance_snapshot($pdo,$office,$name,$key);
                $message='Inventory snapshot captured. Add the matching Finance stock schedule and GL balance.';
            } else {
                $message=update_inventory_finance_review($pdo,$id,$action,$_POST,$lines);
            }
            $pdo->commit();
            flash($message);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The reconciliation could not be saved. Check the source file and try again.','error');
            }
        }
        go('inventory-finance-reconciliation'.($id ? '?id='.$id : ''));
    }

    $args=[];
    $scope=workflow_scope_filter('v.office_id','o.region_id',$args);
    $sql='SELECT v.*,o.name office_name,u.name creator,r.name reviewer FROM inventory_finance_reviews v
        JOIN offices o ON o.id=v.office_id JOIN users u ON u.id=v.created_by
        LEFT JOIN users r ON r.id=v.reviewed_by WHERE o.is_active=1'.$scope;
    if ($id) {
        $query=$pdo->prepare($sql.' AND v.id=?');
        $query->execute([...$args,$id]);
        $review=$query->fetch();
        if (!$review) { http_response_code(404); exit('Reconciliation not found in your scope.'); }
        $submission=inventory_finance_submission($pdo,$id);
        $comparison=inventory_finance_comparison($pdo,$id,(int)($submission['id'] ?? 0));
        if (($_GET['download'] ?? '')==='snapshot') { download_inventory_finance_snapshot($review,$comparison); }
        $query=$pdo->prepare('SELECT s.submitted_at,s.schedule_reference,s.gl_reference,u.name FROM inventory_finance_submissions s
            JOIN users u ON u.id=s.submitted_by WHERE s.review_id=? ORDER BY s.id DESC');
        $query->execute([$id]);
        show_inventory_finance_review($review,$submission,$comparison,$query->fetchAll());
        exit;
    }

    $query=$pdo->prepare($sql.' ORDER BY v.id DESC LIMIT 200');
    $query->execute($args);
    $reviews=$query->fetchAll();
    $offices=[];
    if (can_access('inventory') && can_access('inventory','create')) {
        $args=[];
        $scope=workflow_scope_filter('o.id','o.region_id',$args);
        $query=$pdo->prepare('SELECT o.id,o.name FROM offices o WHERE o.is_active=1'.$scope.' ORDER BY o.name');
        $query->execute($args);
        $offices=$query->fetchAll();
    }
    layout('Inventory and finance reconciliation',function () use ($offices,$reviews) { ?>
        <?php if (can_access('inventory')): ?>
            <div class="procurement-shortcuts"><a href="<?=e(url('inventory-reconciliation'))?>">Live stock reconciliation</a></div>
        <?php endif; ?>
        <?php if ($offices): ?>
            <div class="card formcard"><div class="section"><div><h3>Capture inventory snapshot</h3>
                <p>Capture an office's current stock, batch, bin and movement balances at the same cutoff as the Finance records.</p></div></div>
                <form method="post" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                    <label>Name<input name="name" maxlength="120" required></label>
                    <label>Office<select name="office_id" required>
                        <option value="">Select office</option>
                        <?php foreach ($offices as $office): ?>
                            <option value="<?=(int)$office['id']?>"><?=e($office['name'])?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <button class="btn" name="action" value="capture">Capture snapshot</button>
                </form>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Reconciliation register</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>Reconciliation</th><th>Office</th><th>Captured at</th><th>Prepared by</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($reviews as $review): ?>
                    <tr><td><a href="<?=e(url('inventory-finance-reconciliation?id='.$review['id']))?>"><?=e($review['name'])?></a></td>
                        <td><?=e($review['office_name'])?></td><td><?=e($review['created_at'])?></td>
                        <td><?=e($review['creator'])?></td><td><?=e($review['status']==='approved' ? 'Signed off' : ucfirst($review['status']))?></td></tr>
                <?php endforeach; ?>
                <?php if (!$reviews): ?><tr><td colspan="5">No reconciliations in your office scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
    exit;
}

function download_inventory_finance_snapshot(array $review,array $rows): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="inventory-snapshot-'.(int)$review['id'].'.csv"');
    header('Cache-Control: private, no-store');
    $file=fopen('php://output','wb');
    fputcsv($file,['SKU','Product','Unit','Stock quantity','Batch quantity','Bin quantity','Movement quantity'],',','"','');
    foreach ($rows as $row) {
        if ($row['finance_only']) { continue; }
        $text=array_map(static fn($value)=>preg_match('/\A[\s]*[=+\-@]/',$value) ? "'".$value : $value,
            [$row['sku'],$row['product_name'],$row['unit']]);
        fputcsv($file,[...$text,$row['book_qty'],$row['batch_qty'],$row['bin_qty'],$row['movement_qty']],',','"','');
    }
    fclose($file);
    exit;
}

function show_inventory_finance_review(array $review,?array $submission,array $comparison,array $history): void
{
    $id=(int)$review['id'];
    $canImport=can_access('finance') && can_access('finance','create') && in_array($review['status'],['draft','returned'],true);
    $canReview=can_access('finance') && can_access('finance','approve') && $review['status']==='submitted'
        && (int)user()['id']!==(int)$review['created_by'] && (int)user()['id']!==(int)($submission['submitted_by'] ?? 0);
    $issues=count(array_filter($comparison,static fn($line)=>inventory_finance_issue($line,(bool)$submission)!==''));
    $balanced=$submission && $issues===0 && (float)$submission['gl_difference']===0.0;

    layout('Inventory and finance reconciliation',function () use ($review,$submission,$comparison,$history,$id,$canImport,$canReview,$issues,$balanced) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('inventory-finance-reconciliation?id='.$id.'&download=snapshot'))?>">Download stock snapshot CSV</a>
        </div>
        <div class="card"><div class="section"><div>
            <h3><?=e($review['name'])?></h3>
            <p><?=e($review['office_name'].' · Captured '.$review['created_at'].' · '.($review['status']==='approved' ? 'Signed off' : ucfirst($review['status'])))?></p>
            <p><?=e($issues)?> product lines with exceptions</p>
            <?php if ($submission): ?>
                <p>Finance schedule <?=e($submission['schedule_reference'])?> · INR <?=e($submission['schedule_total'])?></p>
                <p>GL control <?=e($submission['gl_reference'])?> · INR <?=e($submission['gl_value'])?> · Difference INR <?=e($submission['gl_difference'])?></p>
                <p>Submitted by <?=e($submission['submitter'])?> for <?=e($submission['finance_on'])?></p>
            <?php endif; ?>
            <?php if ($review['review_comment']): ?><p>Review by <?=e($review['reviewer'])?>: <?=e($review['review_comment'])?></p><?php endif; ?>
            <?php if ($review['uat_reference']): ?><p>UAT evidence <?=e($review['uat_reference'])?> · Signed off <?=e($review['reviewed_at'])?></p><?php endif; ?>
        </div></div></div>
        <?php if ($canImport): ?>
            <div class="card formcard"><div class="section"><div><h3>Submit Finance records</h3>
                <p>Use the Finance stock schedule and GL extract for the office and snapshot cutoff. The CSV headers are <code>sku,quantity,carrying_value</code>. Values are in INR.</p>
            </div></div>
                <form method="post" action="<?=e(url('inventory-finance-reconciliation'))?>" enctype="multipart/form-data" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=$id?>">
                    <label>Finance cutoff date<input type="date" name="finance_on" value="<?=e($review['snapshot_on'])?>" required></label>
                    <label>Stock schedule reference<input name="schedule_reference" maxlength="200" required></label>
                    <label>Finance stock schedule CSV<input type="file" name="finance_schedule" accept=".csv,text/csv" required></label>
                    <label>GL account and extract reference<input name="gl_reference" maxlength="200" required></label>
                    <label>GL inventory balance (INR)<input name="gl_value" type="number" step="0.01" required></label>
                    <label class="wide"><input type="checkbox" name="cutoff_confirmed" value="1" required> Both Finance extracts cover the office at the snapshot cutoff.</label>
                    <button class="btn" name="action" value="submit">Compare and submit</button>
                </form>
            </div>
        <?php elseif ($canReview): ?>
            <div class="card formcard"><div class="section"><h3>Independent review</h3></div>
                <form method="post" action="<?=e(url('inventory-finance-reconciliation'))?>" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=$id?>">
                    <label>Review comment<input name="comment" maxlength="500" required></label>
                    <?php if ($balanced): ?>
                        <label>Completed UAT evidence reference<input name="uat_reference" maxlength="200"></label>
                        <button class="btn" name="action" value="approve">Sign off</button>
                    <?php else: ?>
                        <p>Resolve the product and GL differences to enable sign-off.</p>
                    <?php endif; ?>
                    <button class="btn btn-light" name="action" value="return">Return for correction</button>
                </form>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Product comparison</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>SKU</th><th>Unit</th><th>Stock</th><th>Batches</th><th>Bins</th><th>Movement ledger</th>
                    <th>Finance quantity</th><th>Quantity difference</th><th>Finance value (INR)</th><th>Exceptions</th></tr></thead>
                <tbody>
                <?php foreach ($comparison as $row): ?>
                    <tr>
                        <td><?=e($row['sku'])?><small><?=e($row['product_name'] ?? 'Finance schedule only')?></small></td><td><?=e($row['unit'] ?? '—')?></td>
                        <td><?=e($row['book_qty'])?></td><td><?=e($row['batch_qty'])?></td><td><?=e($row['bin_qty'])?></td><td><?=e($row['movement_qty'])?></td>
                        <td><?=e($row['finance_qty'] ?? '—')?></td><td><?=e($row['quantity_difference'] ?? '—')?></td><td><?=e($row['carrying_value'] ?? '—')?></td>
                        <td><?=e(inventory_finance_issue($row,(bool)$submission) ?: '—')?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
        <?php if ($history): ?>
            <div class="card"><div class="section"><h3>Finance submission history</h3></div>
                <div class="scroll"><table>
                    <thead><tr><th>Submitted at</th><th>Submitted by</th><th>Stock schedule reference</th><th>GL reference</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $entry): ?>
                        <tr><td><?=e($entry['submitted_at'])?></td><td><?=e($entry['name'])?></td>
                            <td><?=e($entry['schedule_reference'])?></td><td><?=e($entry['gl_reference'])?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
        <?php endif; ?>
    <?php }, ['inventory-finance-reconciliation', 'Reconciliation register']);
}
