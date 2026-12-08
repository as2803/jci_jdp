<?php
declare(strict_types=1);

function inventory_cycle_count_due(PDO $pdo): array
{
    $today=date('Y-m-d');
    $args=[$today,$today];
    $scope=workflow_scope_filter('c.office_id','o.region_id',$args);
    $query=$pdo->prepare("SELECT COALESCE(SUM(c.due_on=?),0) due_today,COALESCE(SUM(c.due_on<?),0) overdue
        FROM inventory_cycle_counts c JOIN offices o ON o.id=c.office_id
        WHERE o.is_active=1 AND c.status IN ('scheduled','counting')".$scope);
    $query->execute($args);
    return $query->fetch();
}

function schedule_inventory_cycle_count(PDO $pdo,array $input): int
{
    $office=filter_var($input['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $date=$input['due_on'] ?? null;
    $name=is_string($input['name'] ?? null) ? trim($input['name']) : '';
    $key=$input['request_key'] ?? null;
    $products=$input['products'] ?? null;
    if (!$office || !inventory_office_visible($pdo,$office) || !is_string($date) || str_contains($date,"\0")
        || !valid_iso_date($date) || $name==='' || mb_strlen($name)>120 || !is_array($products) || !$products
        || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new InvalidArgumentException('Choose an office, a due date, and at least one product. Enter a session name up to 120 characters.');
    }

    $ids=[];
    $product=$pdo->prepare('SELECT id FROM products WHERE id=? AND active=1');
    foreach ($products as $raw) {
        $id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $product->execute([$id ?: 0]);
        if (!$product->fetchColumn()) { throw new InvalidArgumentException('Select active products for this session.'); }
        $ids[$id]=$id;
    }
    sort($ids,SORT_NUMERIC);
    $actor=(int)user()['id'];
    $q=$pdo->prepare('SELECT id,office_id,due_on,name,scheduled_by FROM inventory_cycle_counts WHERE request_key=?');
    $q->execute([$key]);
    if ($previous=$q->fetch()) {
        $q=$pdo->prepare('SELECT product_id FROM inventory_cycle_count_lines WHERE cycle_count_id=? ORDER BY product_id');
        $q->execute([$previous['id']]);
        if ((int)$previous['scheduled_by']!==$actor || (int)$previous['office_id']!==$office
            || $previous['due_on']!==$date || $previous['name']!==$name
            || array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))!==$ids) {
            throw new InvalidArgumentException('This form has already been submitted. Open a new schedule form.');
        }
        return (int)$previous['id'];
    }

    $pdo->prepare('INSERT INTO inventory_cycle_counts(office_id,name,due_on,scheduled_by,request_key) VALUES(?,?,?,?,?)')
        ->execute([$office,$name,$date,$actor,$key]);
    $sessionId=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO inventory_cycle_count_lines(cycle_count_id,product_id) VALUES(?,?)');
    foreach ($ids as $id) { $insert->execute([$sessionId,$id]); }
    audit($pdo,'schedule','inventory_cycle_count',$sessionId,['office_id'=>$office,'due_on'=>$date,'products'=>$ids]);
    return $sessionId;
}

function advance_inventory_cycle_count(PDO $pdo,int $id,string $action,array $input): string
{
    $query=$pdo->prepare('SELECT * FROM inventory_cycle_counts WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $session=$query->fetch();
    if (!$session || !inventory_office_visible($pdo,(int)$session['office_id'])) {
        throw new DomainException('Cycle count unavailable in your office scope.');
    }

    $office=(int)$session['office_id'];
    $actor=(int)user()['id'];
    $comment=is_string($input['comment'] ?? null) ? trim($input['comment']) : '';
    if (mb_strlen($comment)>500) { throw new InvalidArgumentException('Keep comments to 500 characters or fewer.'); }
    $query=$pdo->prepare('SELECT * FROM inventory_cycle_count_lines WHERE cycle_count_id=? ORDER BY product_id FOR UPDATE');
    $query->execute([$id]);
    $lines=$query->fetchAll();

    if ($action==='start') {
        if ($session['status']!=='scheduled') { throw new DomainException('Only a scheduled session can be started.'); }
        $book=$pdo->prepare('SELECT quantity FROM product_stock WHERE product_id=? AND office_id=? FOR UPDATE');
        $movement=$pdo->prepare('SELECT id FROM stock_movements WHERE product_id=? AND office_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $save=$pdo->prepare('UPDATE inventory_cycle_count_lines SET book_quantity=?,snapshot_movement_id=?,counted_quantity=NULL WHERE id=?');
        foreach ($lines as $line) {
            $book->execute([$line['product_id'],$office]);
            $quantity=(float)$book->fetchColumn();
            $movement->execute([$line['product_id'],$office]);
            $save->execute([$quantity,(int)$movement->fetchColumn(),$line['id']]);
        }
        $pdo->prepare("UPDATE inventory_cycle_counts SET status='counting',counted_by=?,started_at=NOW(),submitted_at=NULL WHERE id=?")
            ->execute([$actor,$id]);
        audit($pdo,'start','inventory_cycle_count',$id,['office_id'=>$office]);
        return 'Count started. Book stock was captured.';
    }

    if ($action==='submit') {
        if ($session['status']!=='counting' || (int)$session['counted_by']!==$actor) {
            throw new DomainException('Only the user who started this count can submit it.');
        }
        $counts=$input['counts'] ?? null;
        if (!is_array($counts) || count($counts)!==count($lines)) {
            throw new InvalidArgumentException('Enter a physical count for every product.');
        }
        $values=[];
        foreach ($lines as $line) {
            $raw=$counts[$line['id']] ?? null;
            if (!is_string($raw) || !preg_match('/\A(?:[0-9]{1,11}(?:\.[0-9]{1,3})?|\.[0-9]{1,3})\z/',trim($raw))) {
                throw new InvalidArgumentException('Each count must be non-negative with up to three decimal places.');
            }
            $values[(int)$line['id']]=(float)$raw;
        }
        $save=$pdo->prepare('UPDATE inventory_cycle_count_lines SET counted_quantity=? WHERE id=?');
        foreach ($values as $lineId=>$quantity) { $save->execute([$quantity,$lineId]); }
        $pdo->prepare("UPDATE inventory_cycle_counts SET status='submitted',submitted_at=NOW() WHERE id=?")->execute([$id]);
        audit($pdo,'submit','inventory_cycle_count',$id,['office_id'=>$office,'counts'=>$values]);
        return 'Count submitted for independent review.';
    }

    if ($session['status']!=='submitted' || (int)$session['counted_by']===$actor) {
        throw new DomainException('Only a different authorized user can sign off or return a submitted count.');
    }
    if ($action==='return') {
        if ($comment==='') { throw new InvalidArgumentException('Enter a reason for the recount.'); }
        $pdo->prepare("UPDATE inventory_cycle_counts SET status='scheduled',counted_by=NULL,started_at=NULL,submitted_at=NULL,review_comment=? WHERE id=?")
            ->execute([$comment,$id]);
        $pdo->prepare('UPDATE inventory_cycle_count_lines SET book_quantity=NULL,snapshot_movement_id=NULL,counted_quantity=NULL WHERE cycle_count_id=?')
            ->execute([$id]);
        audit($pdo,'return','inventory_cycle_count',$id,['office_id'=>$office,'comment'=>$comment]);
        return 'Session returned for a fresh count.';
    }
    if ($action!=='approve') { throw new InvalidArgumentException('Unknown cycle count action.'); }

    $book=$pdo->prepare('SELECT quantity FROM product_stock WHERE product_id=? AND office_id=? FOR UPDATE');
    $movement=$pdo->prepare('SELECT id FROM stock_movements WHERE product_id=? AND office_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $hasVariance=false;
    foreach ($lines as $line) {
        $book->execute([$line['product_id'],$office]);
        $quantity=(float)$book->fetchColumn();
        $movement->execute([$line['product_id'],$office]);
        if ((int)$movement->fetchColumn()!==(int)$line['snapshot_movement_id'] || $quantity!==(float)$line['book_quantity']) {
            throw new DomainException('Stock moved after the count began. Return the session for a recount before signing off.');
        }
        if ($line['counted_quantity']===null) { throw new DomainException('A product count is missing.'); }
        if ($quantity!==(float)$line['counted_quantity']) { $hasVariance=true; }
    }
    if ($hasVariance && $comment==='') { throw new InvalidArgumentException('Enter a sign-off comment for the stock variances.'); }

    $verification=$pdo->prepare("INSERT INTO inventory_verifications
        (office_id,product_id,system_quantity,counted_quantity,variance,reason,status,requested_by,decided_by,decision_comment,decided_at)
        VALUES(?,?,?,?,?,?,'approved',?,?,?,NOW())");
    $link=$pdo->prepare('UPDATE inventory_cycle_count_lines SET verification_id=? WHERE id=?');
    foreach ($lines as $line) {
        $product=(int)$line['product_id'];
        $before=(float)$line['book_quantity'];
        $counted=(float)$line['counted_quantity'];
        $delta=round($counted-$before,3);
        $verification->execute([$office,$product,$before,$counted,$delta,'Cycle count #'.$id.' '.$session['name'],
            $session['counted_by'],$actor,$comment!=='' ? $comment : null]);
        $verificationId=(int)$pdo->lastInsertId();
        $link->execute([$verificationId,$line['id']]);
        if ($delta!==0.0) {
            post_inventory_count_reconciliation($pdo,$product,$office,$before,$counted,$verificationId,$actor);
        }
    }
    $pdo->prepare("UPDATE inventory_cycle_counts SET status='approved',reviewed_by=?,reviewed_at=NOW(),review_comment=? WHERE id=?")
        ->execute([$actor,$comment!=='' ? $comment : null,$id]);
    audit($pdo,'approve','inventory_cycle_count',$id,['office_id'=>$office,'variance'=>$hasVariance,'comment'=>$comment]);
    return 'Cycle count signed off. Approved variances have been posted.';
}

function inventory_cycle_counts_page(PDO $pdo,string $method): never
{
    require_access('inventory','view');
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        if (!in_array($action,['schedule','start','submit','return','approve'],true)) {
            flash('Choose a valid cycle count action.','error');
            go('inventory-cycle-counts');
        }
        $review=in_array($action,['return','approve'],true);
        require_access('inventory',$review ? 'approve' : 'create');
        try {
            if ($review) { workflow_check_approval_role($pdo,'cycle_count'); }
            $pdo->beginTransaction();
            if ($action==='schedule') {
                $id=schedule_inventory_cycle_count($pdo,$_POST);
                $message='Cycle count scheduled.';
            } else {
                $message=advance_inventory_cycle_count($pdo,$id,$action,$_POST);
            }
            $pdo->commit();
            flash($message);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof InvalidArgumentException || $error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The cycle count could not be saved. No stock was changed.','error');
            }
        }
        go('inventory-cycle-counts'.($id ? '?id='.$id : ''));
    }

    if ($id) {
        $args=[$id];
        $scope=workflow_scope_filter('c.office_id','o.region_id',$args);
        $query=$pdo->prepare('SELECT c.*,o.name office_name,a.name scheduler,b.name counter,r.name reviewer
            FROM inventory_cycle_counts c JOIN offices o ON o.id=c.office_id
            JOIN users a ON a.id=c.scheduled_by LEFT JOIN users b ON b.id=c.counted_by LEFT JOIN users r ON r.id=c.reviewed_by
            WHERE c.id=? AND o.is_active=1'.$scope);
        $query->execute($args);
        $session=$query->fetch();
        if (!$session) {
            flash('Cycle count unavailable in your office scope.','error');
            go('inventory-cycle-counts');
        }
        $query=$pdo->prepare('SELECT l.*,p.sku,p.name,p.unit FROM inventory_cycle_count_lines l
            JOIN products p ON p.id=l.product_id WHERE l.cycle_count_id=? ORDER BY p.name,p.sku');
        $query->execute([$id]);
        show_inventory_cycle_count($session,$query->fetchAll());
        exit;
    }

    $args=[];
    $scope=workflow_scope_filter('c.office_id','o.region_id',$args);
    $query=$pdo->prepare("SELECT c.*,o.name office_name,u.name scheduler,
            (SELECT COUNT(*) FROM inventory_cycle_count_lines l WHERE l.cycle_count_id=c.id) line_count
        FROM inventory_cycle_counts c JOIN offices o ON o.id=c.office_id JOIN users u ON u.id=c.scheduled_by
        WHERE o.is_active=1".$scope." ORDER BY c.status='approved',c.due_on,c.id DESC LIMIT 300");
    $query->execute($args);
    $rows=$query->fetchAll();
    $due=inventory_cycle_count_due($pdo);
    $offices=[];
    $products=[];
    if (can_access('inventory','create')) {
        $args=[];
        $scope=workflow_scope_filter('o.id','o.region_id',$args);
        $query=$pdo->prepare('SELECT o.id,o.name FROM offices o WHERE o.is_active=1'.$scope.' ORDER BY o.name');
        $query->execute($args);
        $offices=$query->fetchAll();
        $products=$pdo->query('SELECT id,sku,name FROM products WHERE active=1 ORDER BY name,sku')->fetchAll();
    }

    layout('Cycle counts',function () use ($rows,$due,$offices,$products) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('inventory'))?>">Inventory</a>
            <a href="<?=e(url('inventory-verifications'))?>">Physical verification</a>
            <a href="<?=e(url('inventory-accuracy'))?>">Inventory accuracy</a>
            <?php if (can('ADMIN')): ?>
                <a href="<?=e(url('workflow-settings'))?>">Configure cycle count reminders</a>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="section"><div><h3>Count schedule</h3>
                <p><?=e($due['overdue'])?> overdue · <?=e($due['due_today'])?> due today</p>
            </div></div>
            <div class="scroll"><table>
                <thead><tr><th>Session</th><th>Office</th><th>Due date</th><th>Products</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $open=in_array($row['status'],['scheduled','counting'],true);
                    $today=date('Y-m-d');
                    ?>
                    <tr>
                        <td><a href="<?=e(url('inventory-cycle-counts?id='.(int)$row['id']))?>"><?=e($row['name'])?></a><small>Scheduled by <?=e($row['scheduler'])?></small></td>
                        <td><?=e($row['office_name'])?></td><td><?=e($row['due_on'])?></td><td><?=e($row['line_count'])?></td>
                        <td><?=e(ucfirst($row['status']))?>
                            <?php if ($open && $row['due_on']<$today): ?><strong> · Overdue</strong>
                            <?php elseif ($open && $row['due_on']===$today): ?><strong> · Due today</strong><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="5">No cycle counts in your office scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <?php if ($offices && $products): ?>
            <div class="card formcard">
                <div class="section"><h3>Schedule a cycle count</h3></div>
                <form method="post" action="<?=e(url('inventory-cycle-counts'))?>">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="action" value="schedule">
                    <label>Session name<input name="name" maxlength="120" required></label>
                    <label>Due date<input name="due_on" type="date" value="<?=e(date('Y-m-d'))?>" required></label>
                    <label>Office<select name="office_id" required>
                        <option value="">Select office</option>
                        <?php foreach ($offices as $office): ?>
                            <option value="<?=(int)$office['id']?>"><?=e($office['name'])?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label class="wide">Products to count
                        <select name="products[]" size="8" multiple required aria-describedby="cycle-count-product-help">
                            <?php foreach ($products as $product): ?>
                                <option value="<?=(int)$product['id']?>"><?=e($product['sku'].' '.$product['name'])?></option>
                            <?php endforeach; ?>
                        </select>
                        <small id="cycle-count-product-help">Hold Ctrl or Command to select multiple products.</small>
                    </label>
                    <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                    <div class="actions wide"><button class="btn">Schedule count</button></div>
                </form>
            </div>
        <?php endif; ?>
    <?php });
    exit;
}

function show_inventory_cycle_count(array $session,array $lines): void
{
    $actor=(int)user()['id'];
    $id=(int)$session['id'];
    $canStart=$session['status']==='scheduled' && can_access('inventory','create');
    $canSubmit=$session['status']==='counting' && (int)$session['counted_by']===$actor && can_access('inventory','create');
    $canReview=$session['status']==='submitted' && (int)$session['counted_by']!==$actor && can_access('inventory','approve');

    layout('Cycle count detail',function () use ($session,$lines,$id,$canStart,$canSubmit,$canReview) { ?>
        <div class="card">
            <div class="section"><div><h3><?=e($session['name'])?></h3>
                <p><?=e($session['office_name'])?> · Due <?=e($session['due_on'])?> · <?=e(ucfirst($session['status']))?></p>
                <?php if ($session['counter']): ?><p>Counted by <?=e($session['counter'])?></p><?php endif; ?>
                <?php if ($session['reviewer']): ?><p>Signed off by <?=e($session['reviewer'])?> on <?=e($session['reviewed_at'])?></p><?php endif; ?>
                <?php if ($session['review_comment']): ?><p>Review comment: <?=e($session['review_comment'])?></p><?php endif; ?>
            </div></div>
            <?php if ($canSubmit): ?><form method="post" action="<?=e(url('inventory-cycle-counts'))?>"><?php endif; ?>
            <div class="scroll"><table>
                <thead><tr><th>Product</th><th>Book quantity at start</th><th>Counted quantity</th><th>Variance</th></tr></thead>
                <tbody>
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td><?=e($line['sku'].' '.$line['name'])?><small><?=e($line['unit'])?></small></td>
                        <td><?=e($line['book_quantity'] ?? '—')?></td>
                        <td>
                            <?php if ($canSubmit): ?>
                                <input type="number" name="counts[<?=(int)$line['id']?>]" aria-label="<?=e('Count for '.$line['sku'])?>"
                                    min="0" max="99999999999.999" step="0.001" required>
                            <?php else: ?><?=e($line['counted_quantity'] ?? '—')?><?php endif; ?>
                        </td>
                        <td><?=e($line['counted_quantity']===null ? '—' : number_format((float)$line['counted_quantity']-(float)$line['book_quantity'],3))?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($canSubmit): ?>
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="id" value="<?=$id?>">
                <button class="btn" name="action" value="submit">Submit for sign-off</button>
            </form>
            <?php elseif ($canStart || $canReview): ?>
                <form method="post" action="<?=e(url('inventory-cycle-counts'))?>" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=$id?>">
                    <?php if ($canStart): ?>
                        <button class="btn" name="action" value="start">Start count and capture book stock</button>
                    <?php else: ?>
                        <label>Sign-off or recount comment
                            <input name="comment" maxlength="500" placeholder="Required for a variance or recount">
                        </label>
                        <button class="btn" name="action" value="approve">Sign off count</button>
                        <button class="btn btn-light" name="action" value="return">Return for recount</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    <?php }, ['inventory-cycle-counts', 'Cycle counts']);
}
