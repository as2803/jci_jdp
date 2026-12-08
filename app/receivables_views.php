<?php
declare(strict_types=1);

function render_receivables_ledger(PDO $pdo,string $today): void
{
    $asOf=$_GET['as_of'] ?? $today;
    $status=$_GET['status'] ?? 'outstanding';
    $search=$_GET['q'] ?? '';
    $statuses=['outstanding'=>'Outstanding','overdue'=>'Overdue','settled'=>'Settled','credit'=>'Customer credit','all'=>'All invoices'];
    if (!is_string($asOf) || str_contains($asOf,"\0") || !valid_iso_date($asOf) || $asOf>$today
        || !is_string($status) || !isset($statuses[$status]) || !is_string($search)) {
        flash('Enter a valid receivable date and status.','error');
        go('receivables');
    }
    $search=mb_substr(trim($search),0,120);
    [$sql,$args]=receivable_ledger_sql($asOf);
    if ($search!=='') {
        $sql.=' AND (i.invoice_number LIKE ? OR c.customer_code LIKE ? OR c.name LIKE ?)';
        $like='%'.$search.'%';
        array_push($args,$like,$like,$like);
    }
    $aged=$pdo->prepare("SELECT CASE WHEN a.due_on IS NULL THEN 'unknown' WHEN a.days_late<=0 THEN 'current'
                                  WHEN a.days_late<=30 THEN 'days_1_30' WHEN a.days_late<=60 THEN 'days_31_60'
                                  WHEN a.days_late<=90 THEN 'days_61_90' ELSE 'days_91' END AS bucket,
                                 SUM(a.outstanding) AS total
                         FROM (SELECT b.*,DATEDIFF(?,b.due_on) AS days_late FROM ($sql) b WHERE b.outstanding>0) a
                         GROUP BY bucket");
    $aged->execute([$asOf,...$args]);
    $ageTotals=$aged->fetchAll(PDO::FETCH_KEY_PAIR);
    $aging=['current'=>'Current','days_1_30'=>'1–30 days overdue','days_31_60'=>'31–60 days overdue',
        'days_61_90'=>'61–90 days overdue','days_91'=>'91+ days overdue','unknown'=>'Due date unrecorded'];

    $filtered=' FROM ('.$sql.') r WHERE 1=1';
    if ($status==='outstanding' || $status==='overdue') { $filtered.=' AND r.outstanding>0'; }
    if ($status==='overdue') { $filtered.=' AND r.due_on<?'; $args[]=$asOf; }
    if ($status==='settled') { $filtered.=' AND r.outstanding=0 AND r.customer_credit=0'; }
    if ($status==='credit') { $filtered.=' AND r.customer_credit>0'; }
    $order=' ORDER BY r.invoice_date DESC,r.id DESC';
    if (($_GET['format'] ?? '')==='csv') {
        $query=$pdo->prepare('SELECT r.invoice_number,r.invoice_date,r.customer_code,r.customer,r.office,r.due_on,r.invoiced,r.paid,r.credited,r.credit_in,r.credit_out,r.refunded,r.written_off,r.outstanding,r.customer_credit'.$filtered.$order);
        $query->execute($args);
        download_quality_report($query,'receivables',['Invoice','Invoice date','Customer code','Customer','Office','Due date','Invoiced','Allocated','Credit notes','Credit received','Credit applied out','Refunded','Written off','Outstanding','Customer credit']);
    }
    $query=$pdo->prepare('SELECT COUNT(*)'.$filtered);
    $query->execute($args);
    $lastPage=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($lastPage,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT r.*'.$filtered.$order.' LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    $rows=$query->fetchAll();
    $params=['as_of'=>$asOf,'status'=>$status,'q'=>$search];
    layout('Receivables ledger',function () use ($rows,$asOf,$today,$statuses,$status,$search,$aging,$ageTotals,$params,$page,$lastPage) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('receivable-payments'))?>">Payment receipts</a>
            <a href="<?=e(url('sales-gl'))?>">Sales GL export</a>
            <a href="<?=e(url('refunds'))?>">Customer refunds</a>
            <a href="<?=e(url('credit-allocations'))?>">Credit allocations</a>
            <?php if (can_access('writeoffs')): ?><a href="<?=e(url('writeoffs'))?>">Write-offs</a><?php endif; ?>
            <a href="<?=e(url('credit-exposure'))?>">Credit exposure</a>
            <a href="<?=e(url('sales-returns?status=posted'))?>">Return credit notes</a>
        </div>
        <div class="card formcard reportform"><form method="get">
            <label>Customer or invoice<input name="q" value="<?=e($search)?>" maxlength="120"></label>
            <label>As of<input name="as_of" type="date" value="<?=e($asOf)?>" max="<?=e($today)?>" required></label>
            <label>Status<select name="status"><?php foreach ($statuses as $code=>$label): ?>
                <option value="<?=e($code)?>" <?=$status===$code?'selected':''?>><?=e($label)?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Apply filters</button></div>
        </form></div>
        <div class="card">
            <div class="section"><div><h3>Outstanding aging</h3><p>Open balances for the selected date and customer search.</p></div></div>
            <div class="scroll"><table><thead><tr>
                <th>TOTAL OUTSTANDING</th><?php foreach ($aging as $label): ?><th><?=e($label)?></th><?php endforeach; ?>
            </tr></thead><tbody><tr>
                <td>₹<?=number_format(array_sum($ageTotals),2)?></td>
                <?php foreach ($aging as $key=>$label): ?><td>₹<?=number_format((float)($ageTotals[$key] ?? 0),2)?></td><?php endforeach; ?>
            </tr></tbody></table></div>
            <p class="notice">Balances reflect recorded payments, posted return credit notes and recorded refunds. Older invoices without due dates appear in the unrecorded bucket.</p>
        </div>
        <div class="card"><div class="section">
            <h3>Invoice balances</h3>
            <a class="btn btn-light" href="<?=e(url('receivables?'.http_build_query($params+['format'=>'csv'])))?>">Export CSV</a>
        </div><div class="scroll"><table>
            <thead><tr><th>INVOICE</th><th>CUSTOMER</th><th>OFFICE</th><th>INVOICE DATE</th><th>DUE DATE</th><th>INVOICED</th><th>ALLOCATED</th><th>CREDIT NOTES</th><th>CREDIT ALLOCATIONS</th><th>REFUNDED</th><th>WRITTEN OFF</th><th>OUTSTANDING</th><th>CUSTOMER CREDIT</th><th>ACTION</th></tr></thead>
            <tbody><?php if (!$rows): ?><tr><td colspan="14">No invoices match these filters.</td></tr><?php endif; ?>
            <?php foreach ($rows as $row): ?><tr>
                <td><?php if(can_access('sales')): ?><a href="<?=e(url('invoice?id='.$row['id']))?>"><?=e($row['invoice_number'])?></a>
                        <?php else: ?><?=e($row['invoice_number'])?><?php endif; ?></td>
                <td><?=e($row['customer_code'].' · '.$row['customer'])?></td><td><?=e($row['office'])?></td>
                <td><?=e($row['invoice_date'])?></td><td><?=e($row['due_on'] ?? 'Unrecorded')?></td>
                <td>₹<?=number_format((float)$row['invoiced'],2)?></td><td>₹<?=number_format((float)$row['paid'],2)?></td>
                <td>₹<?=number_format((float)$row['credited'],2)?></td>
                <td><?php if ((float)$row['credit_in']>0): ?><div>Received ₹<?=number_format((float)$row['credit_in'],2)?></div><?php endif; ?>
                    <?php if ((float)$row['credit_out']>0): ?><div>Applied out ₹<?=number_format((float)$row['credit_out'],2)?></div><?php endif; ?>
                    <?php if (!(float)$row['credit_in'] && !(float)$row['credit_out']): ?>—<?php endif; ?></td>
                <td>₹<?=number_format((float)$row['refunded'],2)?></td>
                <td>₹<?=number_format((float)$row['written_off'],2)?></td>
                <td>₹<?=number_format((float)$row['outstanding'],2)?></td>
                <td>₹<?=number_format((float)$row['customer_credit'],2)?></td>
                <td><?php if ($asOf===$today): ?>
                    <?php if ((float)$row['outstanding']>0): ?>
                        <?php if (can_access('finance','create')): ?><a href="<?=e(url('receivable-payment?invoice_id='.$row['id']))?>">Record payment</a><?php endif; ?>
                        <?php if (can_access('writeoffs','create')): ?><a href="<?=e(url('writeoff-new?invoice_id='.$row['id']))?>">Request write-off</a><?php endif; ?>
                    <?php elseif ((float)$row['customer_credit']>0 && (float)$row['credited']>0 && can_access('finance','create')): ?>
                        <a href="<?=e(url('credit-allocation-new?invoice_id='.$row['id']))?>">Apply credit</a>
                        <a href="<?=e(url('refund-new?invoice_id='.$row['id']))?>">Request refund</a>
                    <?php endif; ?>
                <?php endif; ?></td>
            </tr><?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Receivable pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('receivables?'.http_build_query($params+['page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
            <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url('receivables?'.http_build_query($params+['page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_receivable_payment(array $invoice,array $open,string $today,string $url): void
{
    layout('Record payment',function () use ($invoice,$open,$today,$url) {
        ?>        <div class="hero"><h2><?=e($invoice['customer'])?></h2>
            <p><?=e($invoice['customer_code'])?> · <?=e($invoice['office'])?></p></div>
        <div class="card formcard">
        <?php if (!$open): ?><p class="notice">This customer has no open invoice balances at this office.</p><?php else: ?>
            <div class="section"><div><h3>Allocate a payment</h3><p>Apply the full receipt amount to open invoices for this customer and office.</p></div></div>
            <form method="post" action="<?=e(url($url))?>">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Payment received on<input type="date" name="received_on" value="<?=e($today)?>" max="<?=e($today)?>" required></label>
                <label>Amount received (₹)<input name="amount" type="number" min="0.01" max="999999999999.99" step="0.01" required></label>
                <label>Payment method<select name="payment_method" required><option value="">Choose method</option>
                    <?php foreach (receivable_methods() as $code=>$label): ?><option value="<?=e($code)?>"><?=e($label)?></option><?php endforeach; ?>
                </select></label>
                <label>Payment reference<input name="external_reference" maxlength="100"><small>Required except for cash.</small></label>
                <label class="wide">Notes<textarea name="notes" maxlength="500"></textarea></label>
                <div class="scroll wide"><table>
                    <thead><tr><th>INVOICE</th><th>DATE</th><th>OUTSTANDING</th><th>ALLOCATE (₹)</th></tr></thead>
                    <tbody><?php foreach ($open as $row): ?><tr>
                        <td><?=e($row['invoice_number'])?></td><td><?=e($row['invoice_date'])?></td>
                        <td>₹<?=number_format((float)$row['outstanding'],2)?></td>
                        <td><input type="number" name="allocation[<?=e($row['id'])?>]" min="0" max="999999999999.99" step="0.01"
                                   aria-label="<?=e('Allocation for '.$row['invoice_number'])?>"></td>
                    </tr><?php endforeach; ?></tbody>
                </table></div>
                <div class="actions wide"><button class="btn">Record and allocate payment</button></div>
            </form>
        <?php endif; ?></div><?php
    }, ['receivables', 'Receivables']);
}

function render_receivable_receipt(array $receipt,array $allocations): void
{
    layout('Payment receipt',function () use ($receipt,$allocations) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('receivables'))?>">Receivables</a></div>
        <div class="hero"><h2><?=e($receipt['receipt_number'])?></h2>
            <p><?=e($receipt['customer_code'].' · '.$receipt['customer'])?> · <?=e($receipt['office'])?></p>
            <p><?=e($receipt['received_on'])?> · <?=e(receivable_methods()[$receipt['payment_method']])?>
                <?=e($receipt['external_reference'] ?? '')?> · ₹<?=number_format((float)$receipt['amount'],2)?>
                · <?=$receipt['reversed_on'] ? 'Reversed' : 'Allocated'?></p></div>
        <div class="card"><div class="section"><div><h3>Invoice allocations</h3><p>Recorded by <?=e($receipt['maker'])?>.</p></div></div>
            <?php if ($receipt['notes']): ?><p><?=nl2br(e($receipt['notes']))?></p><?php endif; ?>
            <div class="scroll"><table><thead><tr><th>INVOICE</th><th>DATE</th><th>AMOUNT</th></tr></thead>
                <tbody><?php foreach ($allocations as $row): ?><tr>
                    <td><?=e($row['invoice_number'])?></td><td><?=e($row['invoice_date'])?></td>
                    <td>₹<?=number_format((float)$row['amount'],2)?></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
        </div>
        <?php if ($receipt['reversed_on']): ?>
            <div class="card"><div class="section"><h3>Reversal</h3></div>
                <p>Reversed <?=e($receipt['reversed_on'])?> by <?=e($receipt['reversed_by_name'])?>.</p>
                <p><?=nl2br(e($receipt['reversal_reason']))?></p>
            </div>
        <?php elseif ((int)$receipt['created_by']!==(int)user()['id'] && can_access('finance','approve')): ?>
            <div class="card formcard"><div class="section"><div><h3>Reverse payment</h3>
                <p>Reversal restores the invoice balances and retains the original receipt for audit.</p>
            </div></div>
            <form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label class="wide">Reason<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Reverse receipt</button></div>
            </form></div>
        <?php endif;
    }, ['receivable-payments', 'Payment receipts']);
}

function render_receivable_payments(PDO $pdo): void
{
    $search=$_GET['q'] ?? '';
    if (!is_string($search)) { go('receivable-payments'); }
    $search=mb_substr(trim($search),0,120);
    $args=[];
    $source=' FROM finance_receipts r JOIN customers c ON c.id=r.customer_id JOIN offices o ON o.id=r.office_id
              LEFT JOIN finance_payment_reversals x ON x.receipt_id=r.id WHERE 1=1';
    $source.=workflow_scope_filter('r.office_id','o.region_id',$args);
    if ($search!=='') {
        $source.=' AND (r.receipt_number LIKE ? OR r.external_reference LIKE ? OR c.name LIKE ? OR c.customer_code LIKE ?)';
        $like='%'.$search.'%';
        array_push($args,$like,$like,$like,$like);
    }
    $query=$pdo->prepare('SELECT COUNT(*)'.$source);
    $query->execute($args);
    $lastPage=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($lastPage,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT r.id,r.receipt_number,r.received_on,r.amount,r.payment_method,r.external_reference,
                                 c.name AS customer,o.name AS office,x.reversed_on'.$source.
                         ' ORDER BY r.received_on DESC,r.id DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    $rows=$query->fetchAll();
    layout('Payment receipts',function () use ($rows,$search,$page,$lastPage) {
        ?>        <div class="card formcard"><form method="get"><label>Customer, receipt or reference<input name="q" value="<?=e($search)?>" maxlength="120"></label>
            <div class="actions"><button class="btn">Search</button></div></form></div>
        <div class="card"><div class="section"><h3>Payment receipt register</h3></div>
            <div class="scroll"><table>
            <thead><tr><th>RECEIPT</th><th>DATE</th><th>CUSTOMER</th><th>OFFICE</th><th>METHOD</th><th>REFERENCE</th><th>AMOUNT</th><th>STATUS</th></tr></thead>
            <tbody><?php if (!$rows): ?><tr><td colspan="8">No matching payment receipts.</td></tr><?php endif; ?>
                <?php foreach ($rows as $row): ?><tr>
                    <td><a href="<?=e(url('receivable-receipt?id='.$row['id']))?>"><?=e($row['receipt_number'])?></a></td>
                    <td><?=e($row['received_on'])?></td><td><?=e($row['customer'])?></td><td><?=e($row['office'])?></td>
                    <td><?=e(receivable_methods()[$row['payment_method']])?></td><td><?=e($row['external_reference'] ?? '—')?></td>
                    <td>₹<?=number_format((float)$row['amount'],2)?></td><td><?=$row['reversed_on'] ? 'Reversed' : 'Allocated'?></td>
                </tr><?php endforeach; ?>
            </tbody></table></div>
            <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Payment pages">
                <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('receivable-payments?'.http_build_query(['q'=>$search,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
                <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url('receivable-payments?'.http_build_query(['q'=>$search,'page'=>$page+1])))?>">Next</a><?php endif; ?>
            </nav><?php endif; ?>
        </div><?php
    }, ['receivables', 'Receivables']);
}
