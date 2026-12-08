<?php
declare(strict_types=1);

function handle_finance_credit_allocations(PDO $pdo,string $path,string $method): void
{
    if (!in_array($path,['credit-allocations','credit-allocation-new','credit-allocation'],true)) { return; }
    require_access('finance');
    header('Cache-Control: private, no-store');
    $today=date('Y-m-d');

    if ($path==='credit-allocation-new') {
        require_access('finance','create');
        $id=filter_var($_GET['invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $source=$id ? find_receivable_invoice($pdo,$id,$today) : null;
        if (!$source) { http_response_code(404); exit('Invoice not found in your Finance scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $allocation=apply_finance_credit($pdo,$id,$_POST);
                flash('Customer credit applied to the selected invoice.');
                go('credit-allocation?id='.$allocation);
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The credit allocation could not be saved. Try again.','error');
            }
            go('credit-allocation-new?invoice_id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        $available=available_return_credit_cents($pdo,$source);
        render_new_finance_credit($source,$available,$available ? available_credit_targets($pdo,$source,$today) : []);
        exit;
    }

    if ($path==='credit-allocation') {
        $id=filter_var($_GET['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $allocation=$id ? find_finance_credit_allocation($pdo,$id) : null;
        if (!$allocation) { http_response_code(404); exit('Allocation not found in your Finance scope.'); }
        if ($method==='POST') {
            require_access('finance','approve');
            verify_csrf();
            try {
                reverse_finance_credit($pdo,$id,$_POST['reason'] ?? null);
                flash('Allocation reversed. Both invoice balances were updated.');
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The reversal could not be saved. Try again.','error');
            }
            go('credit-allocation?id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        render_finance_credit_allocation($allocation);
        exit;
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    $filters=['all'=>'All allocations','active'=>'Applied','reversed'=>'Reversed'];
    $filter=$_GET['status'] ?? 'all';
    if (!is_string($filter) || !isset($filters[$filter])) { go('credit-allocations'); }
    $args=[];
    $from='FROM finance_credit_allocations a JOIN sales_invoices s ON s.id=a.source_invoice_id
           JOIN sales_invoices t ON t.id=a.target_invoice_id JOIN customers c ON c.id=s.customer_id
           JOIN offices o ON o.id=s.office_id WHERE 1=1'.workflow_scope_filter('s.office_id','o.region_id',$args);
    if ($filter==='active') { $from.=' AND a.reversed_on IS NULL'; }
    if ($filter==='reversed') { $from.=' AND a.reversed_on IS NOT NULL'; }

    $query=$pdo->prepare('SELECT COUNT(*) '.$from);
    $query->execute($args);
    $last=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($last,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT a.id,a.allocation_number,a.amount,a.applied_on,a.reversed_on,s.invoice_number AS source_number,
                          t.invoice_number AS target_number,c.name AS customer,o.name AS office '.$from.
                          ' ORDER BY a.applied_on DESC,a.id DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_finance_credit_register($query->fetchAll(),$filters,$filter,$page,$last);
    exit;
}

function render_new_finance_credit(array $source,int $available,array $targets): void
{
    layout('Apply customer credit',function () use ($source,$available,$targets) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('credit-allocations'))?>">Credit allocation history</a>
        </div>
        <div class="hero"><h2><?=e($source['customer'])?></h2>
            <p>Source invoice <?=e($source['invoice_number'])?> · <?=e($source['office'])?></p></div>
        <?php if ($available<1): ?><p class="notice">This invoice has no unreserved return credit available to apply.</p>
        <?php elseif (!$targets): ?><p class="notice">This customer has no open invoices at this office.</p>
        <?php else: ?><div class="card formcard">
            <div class="section"><h3>Available to apply ₹<?=number_format($available/100,2)?></h3></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Open invoice<select name="target_invoice_id" required><option value="">Choose an invoice</option>
                    <?php foreach ($targets as $target): ?><option value="<?=e($target['id'])?>">
                        <?=e($target['invoice_number'])?> · <?=e($target['invoice_date'])?> · ₹<?=number_format((float)$target['outstanding'],2)?> outstanding
                    </option><?php endforeach; ?>
                </select></label>
                <label>Amount to apply (INR)<input type="number" name="amount" min="0.01" max="<?=e(receivable_decimal($available))?>" step="0.01" required></label>
                <label class="wide">Notes<textarea name="notes" maxlength="500"></textarea></label>
                <div class="actions wide"><button class="btn">Apply credit</button></div>
            </form>
        </div><?php endif;
    }, ['receivables?status=credit', 'Invoices with customer credit']);
}

function render_finance_credit_register(array $rows,array $filters,string $filter,int $page,int $last): void
{
    layout('Credit allocations',function () use ($rows,$filters,$filter,$page,$last) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('receivables?status=credit'))?>">Invoices with customer credit</a>
            <a href="<?=e(url('receivables'))?>">Receivables ledger</a>
        </div>
        <div class="card formcard reportform"><form method="get">
            <label>Status<select name="status"><?php foreach ($filters as $key=>$text): ?>
                <option value="<?=e($key)?>" <?=$key===$filter?'selected':''?>><?=e($text)?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Filter</button></div>
        </form></div>
        <div class="card"><div class="scroll"><table>
            <thead><tr><th>ALLOCATION</th><th>DATE</th><th>CUSTOMER</th><th>OFFICE</th><th>SOURCE INVOICE</th><th>TARGET INVOICE</th>
                <th>AMOUNT</th><th>STATUS</th></tr></thead>
            <tbody><?php foreach ($rows as $row): ?><tr>
                <td><a href="<?=e(url('credit-allocation?id='.$row['id']))?>"><?=e($row['allocation_number'])?></a></td>
                <td><?=e($row['applied_on'])?></td><td><?=e($row['customer'])?></td><td><?=e($row['office'])?></td>
                <td><?=e($row['source_number'])?></td><td><?=e($row['target_number'])?></td>
                <td>₹<?=number_format((float)$row['amount'],2)?></td><td><?=$row['reversed_on']?'Reversed':'Applied'?></td>
            </tr><?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="8">No allocations match your scope and filter.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php if ($last>1): ?><nav class="report-pagination" aria-label="Credit allocation pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('credit-allocations?'.http_build_query(['status'=>$filter,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=$page?> of <?=$last?></span>
            <?php if ($page<$last): ?><a class="btn btn-light" href="<?=e(url('credit-allocations?'.http_build_query(['status'=>$filter,'page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_finance_credit_allocation(array $allocation): void
{
    $canReverse=!$allocation['reversed_on'] && can_access('finance','approve')
        && (int)$allocation['created_by']!==(int)user()['id'];
    layout('Customer credit allocation',function () use ($allocation,$canReverse) {
        ?><div class="procurement-shortcuts">

            <button type="button" class="btn btn-light" onclick="window.print()">Print allocation</button>
        </div>
        <article class="invoice-paper">
            <div class="invoice-head"><div><h2><?=e($allocation['customer'])?></h2>
                <p><?=e($allocation['customer_code'])?> · <?=e($allocation['office'])?></p></div>
                <div class="invoice-meta"><b><?=e($allocation['allocation_number'])?></b>
                <p><?=$allocation['reversed_on']?'Reversed':'Applied'?></p></div></div>
            <p><strong>₹<?=number_format((float)$allocation['amount'],2)?></strong> applied on <?=e($allocation['applied_on'])?> by <?=e($allocation['applied_by_name'])?>.</p>
            <p>Source invoice <a href="<?=e(url('receivables?'.http_build_query(['status'=>'all','q'=>$allocation['source_number']])))?>"><?=e($allocation['source_number'])?></a></p>
            <p>Target invoice <a href="<?=e(url('receivables?'.http_build_query(['status'=>'all','q'=>$allocation['target_number']])))?>"><?=e($allocation['target_number'])?></a></p>
            <?php if ($allocation['notes']!==null): ?><p><?=nl2br(e($allocation['notes']))?></p><?php endif; ?>
            <?php if ($allocation['reversed_on']): ?><p>Reversed by <?=e($allocation['reversed_by_name'])?> on <?=e($allocation['reversed_on'])?>.</p>
                <p><?=nl2br(e($allocation['reversal_reason']))?></p><?php endif; ?>
        </article>
        <?php if ($canReverse): ?><div class="card formcard">
            <div class="section"><div><h3>Reverse allocation</h3><p>Reverse the credit applied to both invoice balances.</p></div></div>
            <form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label class="wide">Reversal reason<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn btn-light">Reverse allocation</button></div>
            </form></div><?php endif;
    }, ['credit-allocations', 'Credit allocations']);
}
