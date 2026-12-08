<?php
declare(strict_types=1);

function handle_finance_refunds(PDO $pdo,string $path,string $method): void
{
    if (!in_array($path,['refunds','refund-new','refund'],true)) { return; }
    require_access('finance');
    header('Cache-Control: private, no-store');
    if ($path==='refund-new') {
        require_access('finance','create');
        $invoiceId=filter_var($_GET['invoice_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $invoice=$invoiceId ? find_receivable_invoice($pdo,$invoiceId,date('Y-m-d')) : null;
        if (!$invoice) { http_response_code(404); exit('Invoice not found in your Finance scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $id=request_finance_refund($pdo,$invoiceId,$_POST);
                flash('Refund submitted for approval.');
                go('refund?id='.$id);
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The refund request could not be saved. Try again.','error');
            }
            go('refund-new?invoice_id='.$invoiceId);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        render_new_finance_refund($invoice,available_return_credit_cents($pdo,$invoice));
        exit;
    }

    if ($path==='refund') {
        $id=filter_var($_GET['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $refund=$id ? find_finance_refund($pdo,$id) : null;
        if (!$refund) { http_response_code(404); exit('Refund not found in your Finance scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $action=$_POST['action'] ?? '';
                if (!is_string($action)) { throw new DomainException('Choose a valid refund action.'); }
                change_finance_refund($pdo,$id,$action,$_POST);
                flash(match ($action) {
                    'approve'=>'Refund approved for payout.',
                    'pay'=>'Payout recorded in receivables.',
                    'reverse'=>'Refund reversed and receivables updated.',
                    'reject'=>'Refund rejected.',
                    'withdraw'=>'Refund withdrawn.',
                });
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The refund action could not be saved. Try again.','error');
            }
            go('refund?id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        $invoice=find_receivable_invoice($pdo,(int)$refund['invoice_id'],date('Y-m-d'));
        render_finance_refund($refund,$invoice ? available_return_credit_cents($pdo,$invoice,$id) : 0);
        exit;
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    $filters=['open'=>'Open refunds','all'=>'All refunds']+finance_refund_statuses();
    $filter=$_GET['status'] ?? 'open';
    if (!is_string($filter) || !isset($filters[$filter])) { go('refunds'); }
    $args=[];
    $from='FROM finance_refunds f JOIN sales_invoices i ON i.id=f.invoice_id JOIN customers c ON c.id=i.customer_id
           JOIN offices o ON o.id=f.office_id WHERE 1=1'.workflow_scope_filter('f.office_id','o.region_id',$args);
    if ($filter==='open') { $from.=" AND f.status IN ('requested','approved')"; }
    elseif ($filter==='reversed') { $from.=' AND f.reversed_on IS NOT NULL'; }
    elseif ($filter!=='all') { $from.=' AND f.status=? AND f.reversed_on IS NULL'; $args[]=$filter; }

    $query=$pdo->prepare('SELECT COUNT(*) '.$from);
    $query->execute($args);
    $last=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($last,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT f.id,f.refund_number,f.amount,f.payment_method,f.status,f.reversed_on,
                           i.invoice_number,c.name AS customer,o.name AS office '.$from.
                         ' ORDER BY f.id DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_finance_refund_register($query->fetchAll(),$filters,$filter,$page,$last);
    exit;
}

function render_finance_refund_register(array $rows,array $filters,string $filter,int $page,int $last): void
{
    $methods=receivable_methods();
    layout('Customer refunds',function () use ($rows,$filters,$filter,$page,$last,$methods) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('receivables?status=credit'))?>">Invoices with customer credit</a>
            <a href="<?=e(url('receivable-payments'))?>">Payment receipts</a>
        </div>
        <div class="card formcard reportform"><form method="get">
            <label>Status<select name="status"><?php foreach ($filters as $key=>$text): ?>
                <option value="<?=e($key)?>" <?=$key===$filter?'selected':''?>><?=e($text)?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Filter</button></div>
        </form></div>
        <div class="card"><div class="scroll"><table>
            <thead><tr><th>REFUND</th><th>INVOICE</th><th>CUSTOMER</th><th>OFFICE</th><th>AMOUNT</th><th>METHOD</th><th>STATUS</th></tr></thead>
            <tbody><?php foreach ($rows as $row): ?><tr>
                <td><a href="<?=e(url('refund?id='.$row['id']))?>"><?=e($row['refund_number'])?></a></td>
                <td><?=e($row['invoice_number'])?></td><td><?=e($row['customer'])?></td><td><?=e($row['office'])?></td>
                <td>₹<?=number_format((float)$row['amount'],2)?></td><td><?=e($methods[$row['payment_method']])?></td>
                <td><?=e($filters[finance_refund_display_status($row)])?></td>
            </tr><?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7">No refunds in this view.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php if ($last>1): ?><nav class="report-pagination" aria-label="Refund register pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('refunds?'.http_build_query(['status'=>$filter,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=$page?> of <?=$last?></span>
            <?php if ($page<$last): ?><a class="btn btn-light" href="<?=e(url('refunds?'.http_build_query(['status'=>$filter,'page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_new_finance_refund(array $invoice,int $available): void
{
    layout('Request a customer refund',function () use ($invoice,$available) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('receivables?'.http_build_query(['status'=>'credit','q'=>$invoice['invoice_number']])))?>">Invoice credit</a>
        </div>
        <div class="hero"><h2><?=e($invoice['customer'])?></h2>
            <p><?=e($invoice['invoice_number'])?> · <?=e($invoice['office'])?></p></div>
        <?php if ($available<1): ?><p class="notice">This invoice has no unreserved credit available for a refund.</p>
        <?php else: ?><div class="card formcard">
            <div class="section"><h3>Available for refund ₹<?=number_format($available/100,2)?></h3></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Refund amount (INR)<input name="amount" type="number" min="0.01" max="<?=e(receivable_decimal($available))?>" step="0.01" required></label>
                <label>Payout method<select name="payment_method" required><option value="">Choose a method</option>
                    <?php foreach (receivable_methods() as $key=>$text): ?><option value="<?=e($key)?>"><?=e($text)?></option><?php endforeach; ?>
                </select></label>
                <label class="wide">Reason<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Submit for approval</button></div>
            </form></div><?php endif;
    }, ['refunds', 'Refund register']);
}

function render_finance_refund(array $refund,int $available): void
{
    $actions=finance_refund_actions($refund);
    $canPay=in_array('pay',$actions,true);
    $canReverse=in_array('reverse',$actions,true);
    $decisionButtons=['approve'=>'Approve refund','reject'=>'Reject','withdraw'=>'Withdraw request'];
    $decisions=array_intersect_key($decisionButtons,array_flip($actions));
    $status=finance_refund_display_status($refund);
    layout('Customer refund',function () use ($refund,$available,$canPay,$canReverse,$decisions,$status) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('receivables?'.http_build_query(['status'=>'all','q'=>$refund['invoice_number']])))?>">Invoice balance</a>
            <?php if (in_array($status,['paid','reversed'],true)): ?>
                <button class="btn btn-light" type="button" onclick="window.print()">Print refund record</button>
            <?php endif; ?>
        </div>
        <article class="invoice-paper">
            <div class="invoice-head"><div><h2><?=e($refund['customer'])?></h2>
                <p><?=e($refund['customer_code'])?> · <?=e($refund['office'])?></p></div>
                <div class="invoice-meta"><b><?=e($refund['refund_number'])?></b>
                <p><?=e(finance_refund_statuses()[$status])?></p></div></div>
            <p>Original invoice <?=e($refund['invoice_number'])?></p>
            <p><strong>₹<?=number_format((float)$refund['amount'],2)?> · <?=e(receivable_methods()[$refund['payment_method']])?></strong></p>
            <p>Requested by <?=e($refund['requester'])?> on <?=e($refund['created_at'])?>.</p>
            <p><?=nl2br(e($refund['request_reason']))?></p>
            <?php if ($refund['decided_at']): ?><p>Decision by <?=e($refund['reviewer'])?> on <?=e($refund['decided_at'])?>.</p>
                <p><?=nl2br(e($refund['decision_reason']))?></p><?php endif; ?>
            <?php if ($refund['paid_on']): ?><p>Paid on <?=e($refund['paid_on'])?> · Reference <?=e($refund['payout_reference'])?></p>
                <p>Recorded by <?=e($refund['recorder'])?> on <?=e($refund['paid_at'])?>.</p><?php endif; ?>
            <?php if ($refund['reversed_on']): ?><p>Reversed by <?=e($refund['reversed_by_name'])?> on <?=e($refund['reversed_on'])?>.</p>
                <p><?=nl2br(e($refund['reversal_reason']))?></p><?php endif; ?>
            <?php if (in_array($status,['requested','approved'],true)): ?><p>Credit available for this refund ₹<?=number_format($available/100,2)?></p><?php endif; ?>
        </article>
        <?php if ($decisions): ?><div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <label class="wide">Decision reason<textarea name="note" maxlength="500" required></textarea></label>
            <div class="actions wide"><?php foreach ($decisions as $action=>$label): ?>
                <button class="btn <?=$action==='approve'?'':'btn-light'?>" name="action" value="<?=e($action)?>"><?=e($label)?></button>
            <?php endforeach; ?></div>
        </form></div><?php endif; ?>
        <?php if ($canPay): ?><div class="card formcard">
            <div class="section"><div><h3>Record a completed payout</h3><p>Use the reference from the completed transfer or cash voucher.</p></div></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label>Payout date<input name="paid_on" type="date" min="<?=e(substr($refund['decided_at'],0,10))?>"
                    max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
                <label>Bank, payment or cash voucher reference<input name="payout_reference" maxlength="100" required></label>
                <div class="actions wide"><button class="btn" name="action" value="pay">Record payout</button></div>
            </form></div><?php endif; ?>
        <?php if ($canReverse): ?><div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <label class="wide credit-reconciliation"><input type="checkbox" name="confirmed" value="1" required><span>The payout was voided or the funds were recovered.</span></label>
            <label class="wide">Reversal reason<textarea name="note" maxlength="500" required></textarea></label>
            <div class="actions wide"><button class="btn btn-light" name="action" value="reverse">Reverse refund</button></div>
        </form></div><?php endif;
    }, ['refunds', 'Refund register']);
}
