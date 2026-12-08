<?php
declare(strict_types=1);

function handle_finance_writeoffs(PDO $pdo,string $path,string $method): void
{
    if (!in_array($path,['writeoffs','writeoff-new','writeoff'],true)) { return; }
    require_access('writeoffs');
    header('Cache-Control: private, no-store');
    $today=date('Y-m-d');

    if ($path==='writeoff-new') {
        require_access('writeoffs','create');
        $invoiceId=filter_var($_GET['invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $invoice=$invoiceId ? find_writeoff_invoice($pdo,$invoiceId,$today) : null;
        if (!$invoice) { http_response_code(404); exit('Invoice not found in your write-off scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $id=request_finance_writeoff($pdo,$invoiceId,$_POST);
                flash('Write-off submitted to the assigned approver.');
                go('writeoff?id='.$id);
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The write-off request could not be saved. Try again.','error');
            }
            go('writeoff-new?invoice_id='.$invoiceId);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        render_new_finance_writeoff($invoice,pending_finance_writeoff($pdo,$invoiceId));
        exit;
    }

    if ($path==='writeoff') {
        $id=filter_var($_GET['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $row=$id ? find_finance_writeoff($pdo,$id) : null;
        if (!$row) { http_response_code(404); exit('Write-off not found in your scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $action=$_POST['action'] ?? '';
                if (!is_string($action)) { throw new DomainException('Choose a valid write-off action.'); }
                change_finance_writeoff($pdo,$id,$action,$_POST['reason'] ?? null);
                flash(match ($action) {
                    'approve'=>'Write-off posted to receivables.',
                    'reject'=>'Write-off rejected.','withdraw'=>'Request withdrawn.',
                    'reverse'=>'Write-off reversed and invoice balance updated.',
                });
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The write-off decision could not be saved. Try again.','error');
            }
            go('writeoff?id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        render_finance_writeoff($row,find_writeoff_invoice($pdo,(int)$row['invoice_id'],$today));
        exit;
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    $review=can_access('writeoffs','approve');
    $filters=($review ? ['assigned'=>'My approval queue'] : [])+['all'=>'All write-offs']+finance_writeoff_statuses();
    $status=$_GET['status'] ?? ($review ? 'assigned' : 'all');
    $term=$_GET['q'] ?? '';
    if (!is_string($status) || !isset($filters[$status]) || !is_string($term)) { go('writeoffs'); }
    $term=mb_substr(trim($term),0,120);
    $args=[];
    $from='FROM finance_writeoffs w JOIN sales_invoices i ON i.id=w.invoice_id JOIN customers c ON c.id=i.customer_id
           JOIN offices o ON o.id=i.office_id LEFT JOIN roles authority ON authority.id=w.approval_role_id WHERE 1=1'.finance_writeoff_scope($args);
    if ($status==='assigned') {
        $from.=" AND w.status='requested' AND w.approval_role_id=? AND w.created_by<>?";
        array_push($args,user()['role_id'],user()['id']);
    } elseif ($status==='reversed') { $from.=' AND w.reversed_on IS NOT NULL'; }
    elseif ($status!=='all') { $from.=' AND w.status=? AND w.reversed_on IS NULL'; $args[]=$status; }
    if ($term!=='') {
        $from.=' AND (i.invoice_number LIKE ? OR c.name LIKE ? OR c.customer_code LIKE ? OR w.writeoff_number LIKE ?)';
        $like='%'.$term.'%';
        array_push($args,$like,$like,$like,$like);
    }
    $params=['status'=>$status,'q'=>$term];
    $order=' ORDER BY w.id DESC';
    if (($_GET['format'] ?? '')==='csv') {
        $query=$pdo->prepare("SELECT w.writeoff_number,i.invoice_number,c.customer_code,c.name,o.name AS office,w.amount,
                             w.approval_basis,authority.name AS approver,IF(w.reversed_on IS NULL,w.status,'reversed') AS status,
                             w.created_at,w.posted_on,w.reversed_on ".$from.$order);
        $query->execute($args);
        download_quality_report($query,'receivable-writeoffs',['Write-off','Invoice','Customer code','Customer','Office',
            'Write-off amount','Approval basis','Approval role','Status','Requested on','Posted on','Reversed on']);
    }

    $query=$pdo->prepare('SELECT COUNT(*) '.$from);
    $query->execute($args);
    $last=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($last,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT w.id,w.writeoff_number,w.amount,w.status,w.posted_on,w.reversed_on,
                           i.invoice_number,c.name AS customer,o.name AS office,authority.name AS approval_role_name '.$from.$order.
                         ' LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_finance_writeoff_register($query->fetchAll(),$filters,$params,$page,$last);
    exit;
}

function render_new_finance_writeoff(array $invoice,?int $pending): void
{
    layout('Request a receivable write-off',function () use ($invoice,$pending) {
        ?><div class="procurement-shortcuts">
            <?php if (can_access('finance')): ?><a href="<?=e(url('receivables?'.http_build_query(['status'=>'all','q'=>$invoice['invoice_number']])))?>">Invoice balance</a><?php endif; ?>
        </div>
        <div class="hero"><h2><?=e($invoice['customer'])?></h2><p><?=e($invoice['invoice_number'])?> · <?=e($invoice['office'])?></p></div>
        <?php if ($pending): ?><p class="notice">An open write-off request exists for this invoice. <a href="<?=e(url('writeoff?id='.$pending))?>">View request</a></p>
        <?php elseif ((float)$invoice['outstanding']<=0): ?><p class="notice">The invoice has no outstanding balance to write off.</p>
        <?php else: ?><div class="card formcard">
            <div class="section"><h3>Outstanding ₹<?=number_format((float)$invoice['outstanding'],2)?></h3></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Amount to write off (INR)<input name="amount" type="number" min="0.01" max="<?=e($invoice['outstanding'])?>" step="0.01" required></label>
                <label class="wide">Reason and recovery details<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Submit for approval</button></div>
            </form>
        </div><?php endif;
    }, ['writeoffs', 'Write-off register']);
}

function render_finance_writeoff_register(array $rows,array $filters,array $params,int $page,int $last): void
{
    layout('Receivable write-offs',function () use ($rows,$filters,$params,$page,$last) {
        ?><div class="procurement-shortcuts">
            <?php if (can_access('finance')): ?><a href="<?=e(url('receivables'))?>">Receivables ledger</a><?php endif; ?>
            <?php if (can_access('writeoff_settings')): ?><a href="<?=e(url('writeoff-settings'))?>">Approval settings</a><?php endif; ?>
        </div>
        <div class="card formcard reportform"><form method="get">
            <label>Customer, invoice or write-off<input name="q" maxlength="120" value="<?=e($params['q'])?>"></label>
            <label>Status<select name="status"><?php foreach ($filters as $key=>$label): ?>
                <option value="<?=e($key)?>" <?=$key===$params['status']?'selected':''?>><?=e($label)?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Filter</button></div>
        </form></div>
        <div class="card"><div class="section"><h3>Write-off report</h3>
            <a class="btn btn-light" href="<?=e(url('writeoffs?'.http_build_query($params+['format'=>'csv'])))?>">Export CSV</a>
        </div><div class="scroll"><table>
            <thead><tr><th>WRITE-OFF</th><th>INVOICE</th><th>CUSTOMER</th><th>OFFICE</th><th>AMOUNT</th><th>APPROVER</th><th>STATUS</th></tr></thead>
            <tbody><?php foreach ($rows as $row): ?><tr>
                <td><a href="<?=e(url('writeoff?id='.$row['id']))?>"><?=e($row['writeoff_number'])?></a></td>
                <td><?=e($row['invoice_number'])?></td><td><?=e($row['customer'])?></td><td><?=e($row['office'])?></td>
                <td>₹<?=number_format((float)$row['amount'],2)?></td><td><?=e($row['approval_role_name'] ?? 'Unavailable')?></td>
                <td><?=e($filters[finance_writeoff_status($row)])?></td>
            </tr><?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7">No write-offs match your scope and filters.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php if ($last>1): ?><nav class="report-pagination" aria-label="Write-off report pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('writeoffs?'.http_build_query($params+['page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=$page?> of <?=$last?></span>
            <?php if ($page<$last): ?><a class="btn btn-light" href="<?=e(url('writeoffs?'.http_build_query($params+['page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_finance_writeoff(array $row,?array $invoice): void
{
    $status=finance_writeoff_status($row);
    $labels=finance_writeoff_statuses();
    $buttons=array_intersect_key(['approve'=>'Approve and post','reject'=>'Reject','withdraw'=>'Withdraw request','reverse'=>'Reverse write-off'],
                                 array_flip(finance_writeoff_actions($row)));
    layout('Receivable write-off',function () use ($row,$invoice,$status,$labels,$buttons) {
        ?><div class="procurement-shortcuts invoice-actions">
            <?php if (can_access('finance')): ?><a href="<?=e(url('receivables?'.http_build_query(['status'=>'all','q'=>$row['invoice_number']])))?>">Invoice balance</a><?php endif; ?>
            <?php if ($row['posted_on']): ?><button class="btn btn-light" type="button" onclick="window.print()">Print record</button><?php endif; ?>
        </div>
        <article class="invoice-paper">
            <div class="invoice-head"><div><h2><?=e($row['customer'])?></h2><p><?=e($row['customer_code'])?> · <?=e($row['office'])?></p></div>
                <div class="invoice-meta"><b><?=e($row['writeoff_number'])?></b><p><?=e($labels[$status])?></p></div></div>
            <p>Original invoice <?=e($row['invoice_number'])?></p>
            <p><strong>Write-off amount ₹<?=number_format((float)$row['amount'],2)?></strong></p>
            <p>Required approver <?=e($row['approval_role_name'] ?? 'Unavailable')?> · Total used to determine authority ₹<?=number_format((float)$row['approval_basis'],2)?></p>
            <?php if ($invoice): ?><p>Current outstanding ₹<?=number_format((float)$invoice['outstanding'],2)?></p><?php endif; ?>
            <p>Requested by <?=e($row['requester'])?> on <?=e($row['created_at'])?>.</p>
            <p><?=nl2br(e($row['request_reason']))?></p>
            <?php if ($row['decided_at']): ?><p>Decision by <?=e($row['reviewer'])?> on <?=e($row['decided_at'])?>.</p>
                <p><?=nl2br(e($row['decision_reason']))?></p><?php endif; ?>
            <?php if ($row['posted_on']): ?><p>Posted on <?=e($row['posted_on'])?>.</p><?php endif; ?>
            <?php if ($row['reversed_on']): ?><p>Reversed by <?=e($row['reverser'])?> on <?=e($row['reversed_on'])?>.</p>
                <p><?=nl2br(e($row['reversal_reason']))?></p><?php endif; ?>
        </article>
        <?php if ($buttons): ?><div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <label class="wide">Decision reason<textarea name="reason" maxlength="500" required></textarea></label>
            <div class="actions wide"><?php foreach ($buttons as $key=>$text): ?>
                <button class="btn <?=$key==='approve'?'':'btn-light'?>" name="action" value="<?=e($key)?>"><?=e($text)?></button>
            <?php endforeach; ?></div>
        </form></div><?php endif;
    }, ['writeoffs', 'Write-off register']);
}
