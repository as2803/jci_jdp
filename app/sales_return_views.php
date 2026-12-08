<?php
declare(strict_types=1);

function handle_sales_returns(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['sales-returns','sales-return','sales-return-new'],true)) { return; }
    auth();
    if (!can_access('sales') && !can_access('quality') && !can_access('finance')) { http_response_code(403); exit('Permission denied.'); }
    header('Cache-Control: private, no-store');

    if ($path==='sales-return-new') {
        require_access('sales','create');
        $invoiceId=filter_var($_GET['invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $invoice=$invoiceId ? find_returnable_sale($pdo,$invoiceId) : null;
        if (!$invoice) { http_response_code(404); exit('Invoice not found in your scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $id=submit_sales_return($pdo,$invoice,$_POST);
                flash('Return submitted for inspection.');
                go('sales-return?id='.$id);
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The return could not be submitted. Try again.','error');
            }
            go('sales-return-new?invoice_id='.$invoiceId);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        render_new_sales_return($invoice,returnable_sale_lines($pdo,$invoiceId));
        exit;
    }

    if ($path==='sales-return') {
        $id=filter_var($_GET['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $return=$id ? find_sales_return($pdo,$id) : null;
        if (!$return) { http_response_code(404); exit('Return not found in your scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $action=$_POST['action'] ?? '';
                if (!is_string($action)) { throw new DomainException('Choose a valid return action.'); }
                change_sales_return($pdo,$return,$action,$_POST);
                flash(match ($action) {'inspect'=>'Inspection saved.','approve'=>'Return approved and credit note posted.',
                    'reject'=>'Return rejected.','withdraw'=>'Return withdrawn.'});
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The return action could not be saved. Try again.','error');
            }
            go('sales-return?id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        render_sales_return($return,sales_return_lines($pdo,$id));
        exit;
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    $filters=['all'=>'All returns']+sales_return_statuses();
    $filter=$_GET['status'] ?? 'all';
    if (!is_string($filter) || !isset($filters[$filter])) { go('sales-returns'); }
    $args=[];
    $from='FROM sales_returns r JOIN sales_invoices i ON i.id=r.invoice_id JOIN customers c ON c.id=i.customer_id
           JOIN offices o ON o.id=i.office_id WHERE 1=1'.workflow_scope_filter('i.office_id','o.region_id',$args);
    if ($filter!=='all') { $from.=' AND r.status=?'; $args[]=$filter; }
    $query=$pdo->prepare('SELECT COUNT(*) '.$from);
    $query->execute($args);
    $last=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($last,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT r.*,i.invoice_number,c.name AS customer,o.name AS office '.$from.
        ' ORDER BY (r.status IN (\'requested\',\'inspected\')) DESC,r.id DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_sales_return_register($query->fetchAll(),$filters,$filter,$page,$last);
    exit;
}

function render_sales_return_register(array $returns, array $filters, string $filter, int $page, int $last): void
{
    layout('Sales returns',function () use ($returns,$filters,$filter,$page,$last) {
        ?><div class="procurement-shortcuts">
            <?php if (can_access('sales')): ?><a href="<?=e(url('sales-history'))?>">Sales invoices</a><?php endif; ?>
            <?php if (can_access('finance')): ?><a href="<?=e(url('receivables'))?>">Receivables</a><?php endif; ?>
        </div>
        <div class="card formcard reportform"><form method="get">
            <label>Status<select name="status"><?php foreach ($filters as $key=>$label): ?>
                <option value="<?=e($key)?>" <?=$key===$filter?'selected':''?>><?=e($label)?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Filter</button></div>
        </form></div>
        <div class="card"><div class="scroll"><table><thead><tr><th>RETURN</th><th>INVOICE</th><th>CUSTOMER</th><th>OFFICE</th>
            <th>STATUS</th><th>CREDIT NOTE</th></tr></thead>
            <tbody><?php foreach ($returns as $return): ?><tr>
                <td><a href="<?=e(url('sales-return?id='.$return['id']))?>"><?=e($return['return_number'])?></a></td>
                <td><?=e($return['invoice_number'])?></td><td><?=e($return['customer'])?></td>
                <td><?=e($return['office'])?></td><td><?=e($filters[$return['status']])?></td>
                <td><?=e($return['credit_note_number'] ?? '—')?></td>
            </tr><?php endforeach; ?>
            <?php if (!$returns): ?><tr><td colspan="6">No returns match your scope and filter.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php if ($last>1): ?><nav class="report-pagination" aria-label="Sales return pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('sales-returns?'.http_build_query(['status'=>$filter,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=$page?> of <?=$last?></span>
            <?php if ($page<$last): ?><a class="btn btn-light" href="<?=e(url('sales-returns?'.http_build_query(['status'=>$filter,'page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_new_sales_return(array $invoice, array $items): void
{
    $available=array_filter($items,static fn(array $item): bool=>(float)$item['available']>0);
    layout('Request a sales return',function () use ($invoice,$available) {
        ?><div class="procurement-shortcuts"><a href="<?=e(url('sales-returns'))?>">Sales returns</a></div>
        <div class="hero"><h2><?=e($invoice['customer'])?></h2><p><?=e($invoice['invoice_number'])?> · <?=e($invoice['office'])?></p></div>
        <?php if (!$available): ?><p class="notice">All invoice quantities are already returned or included in open requests.</p>
        <?php else: ?><div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
            <div class="scroll wide"><table><thead><tr><th>ITEM</th><th>SOLD</th><th>AVAILABLE TO RETURN</th><th>RETURN QTY</th></tr></thead>
            <tbody><?php foreach ($available as $item): ?><tr>
                <td><?=e($item['sku'].' · '.$item['product_name'])?></td><td><?=e($item['quantity'])?></td><td><?=e($item['available'])?></td>
                <td><input aria-label="Return quantity for <?=e($item['sku'])?>" name="quantity[<?=$item['id']?>]" type="number"
                           min="0" max="<?=e($item['available'])?>" step="0.001"></td>
            </tr><?php endforeach; ?></tbody></table></div>
            <label class="wide">Reason for return<textarea name="reason" maxlength="500" required></textarea></label>
            <div class="actions wide"><button class="btn">Submit for inspection</button></div>
        </form></div><?php endif;
    }, ['invoice?id='.(int)$invoice['id'], 'Sales invoice']);
}

function render_sales_return(array $return, array $items): void
{
    $status=$return['status'];
    $inspect=can_inspect_sales_return($return);
    $approve=can_approve_sales_return($return);
    $reject=can_approve_sales_return($return,true);
    $withdraw=(int)$return['created_by']===(int)user()['id'] && in_array($status,['requested','inspected'],true);
    $posted=$status==='posted';
    $money=can_access('finance') || can_access('sales');
    layout($posted ? 'Return credit note' : 'Sales return',function () use ($return,$items,$status,$inspect,$approve,$reject,$withdraw,$posted,$money) {
        ?><div class="procurement-shortcuts invoice-actions">
            <?php if (can_access('sales')): ?><a href="<?=e(url('invoice?id='.$return['invoice_id']))?>">Original invoice</a><?php endif; ?>
            <?php if ($posted && $money): ?><button type="button" class="btn btn-light" onclick="window.print()">Print credit note</button><?php endif; ?>
        </div>
        <article class="invoice-paper">
            <div class="invoice-head"><div><h2><?=e($return['customer'])?></h2><p><?=e($return['office'])?></p></div>
                <div class="invoice-meta"><b><?=e($posted ? $return['credit_note_number'] : $return['return_number'])?></b>
                    <p><?=e(sales_return_statuses()[$status])?></p></div></div>
            <p>Original invoice <?=e($return['invoice_number'])?> · <?=e($return['invoice_date'])?></p>
            <p>Requested by <?=e($return['requester'])?> on <?=e($return['created_at'])?>.</p>
            <p>Return reason <?=nl2br(e($return['reason']))?></p>
            <?php if ($return['inspected_by']): ?><p>Inspected by <?=e($return['inspector'])?> on <?=e($return['inspected_at'])?>.</p>
                <p><?=nl2br(e($return['inspection_note']))?></p><?php endif; ?>
            <?php if ($return['decided_by']): ?><p>Decision by <?=e($return['approver'])?> on <?=e($return['decided_at'])?>.</p>
                <p><?=nl2br(e($return['decision_note']))?></p><?php endif; ?>
            <div class="scroll"><table><thead><tr><th>ITEM</th><th>RETURNED</th><th>SALEABLE</th>
                <?php if ($posted && $money): ?><th>TAXABLE</th><th>CGST</th><th>SGST</th><th>IGST</th><th>CREDIT</th><?php endif; ?></tr></thead>
                <tbody><?php foreach ($items as $item): ?><tr>
                    <td><?=e($item['sku'].' · '.$item['product_name'])?></td><td><?=e($item['quantity'].' '.$item['unit'])?></td>
                    <td><?=e($item['restock_quantity'] ?? '—')?></td>
                    <?php if ($posted && $money): foreach (['taxable_credit','cgst_credit','sgst_credit','igst_credit','net_credit'] as $field): ?>
                        <td>₹<?=number_format((float)$item[$field],2)?></td><?php endforeach; endif; ?>
                </tr><?php endforeach; ?></tbody></table></div>
            <?php if ($posted && $money): ?><p><strong>Credit note total ₹<?=number_format((float)$return['net_credit'],2)?></strong> · Posted <?=e($return['posted_on'])?></p><?php endif; ?>
        </article>
        <?php if ($inspect || $approve || $reject || $withdraw): ?>
        <div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <?php if ($inspect): foreach ($items as $item): ?>
                <label>Saleable quantity for <?=e($item['sku'])?><input name="restock_quantity[<?=$item['id']?>]" type="number"
                    min="0" max="<?=e($item['quantity'])?>" step="0.001" required></label>
            <?php endforeach; endif; ?>
            <label class="wide"><?=$inspect?'Inspection findings':'Decision reason'?><textarea name="note" maxlength="500" required></textarea></label>
            <div class="actions wide">
                <?php if ($inspect): ?><button class="btn" name="action" value="inspect">Save inspection</button><?php endif; ?>
                <?php if ($approve): ?><button class="btn" name="action" value="approve">Approve and post credit note</button><?php endif; ?>
                <?php if ($reject): ?><button class="btn btn-light" name="action" value="reject">Reject return</button><?php endif; ?>
                <?php if ($withdraw): ?><button class="btn btn-light" name="action" value="withdraw">Withdraw request</button><?php endif; ?>
            </div>
        </form></div><?php endif;
    }, ['sales-returns', 'Sales returns']);
}
