<?php
declare(strict_types=1);

final class SaleCreditBlocked extends RuntimeException
{
}

function credit_receivable_aggregate(string $today): array
{
    // Net statement balances respect debt-only write-offs without turning them into refundable credit.
    [$ledger,$args]=receivable_ledger_sql($today,false);
    return ["SELECT customer_id,SUM(outstanding-customer_credit) AS exposure FROM ($ledger) invoice_balances GROUP BY customer_id",$args];
}
function credit_order_commitments_sql(bool $excludeOrder=false): string
{
    return "COALESCE((SELECT SUM(s.net_payable) FROM sales_order_headers s
                      WHERE s.customer_id=c.id AND s.status IN ('confirmed','dispatched')".
                      ($excludeOrder ? ' AND s.id<>?' : '')."),0)";
}

function credit_control_state(PDO $pdo, int $customerId): array
{
    $query=$pdo->prepare('SELECT * FROM customer_credit_controls WHERE customer_id=?');
    $query->execute([$customerId]);
    return $query->fetch() ?: ['enforce_limit'=>0,'manual_hold'=>0];
}

/** The sale must hold the customer lock before its first consistent read. */
function require_available_sale_credit(PDO $pdo, int $customerId, string $transactionTotal, string $today,
                                       ?int $orderId=null, string $document='invoice'): void
{
    $control=credit_control_state($pdo,$customerId);
    if ($control['manual_hold']) {
        throw new SaleCreditBlocked('Credit is on hold for this customer. Contact Finance.');
    }
    if (!$control['enforce_limit']) { return; }

    [$receivables,$args]=credit_receivable_aggregate($today);
    $commitments=credit_order_commitments_sql($orderId!==null);
    $query=$pdo->prepare("SELECT COALESCE(net.exposure,0)+($commitments)+CAST(? AS DECIMAL(14,2))>c.credit_limit
                         FROM customers c LEFT JOIN ($receivables) net ON net.customer_id=c.id WHERE c.id=?");
    $amountArgs=$orderId===null ? [$transactionTotal] : [$orderId,$transactionTotal];
    $query->execute([...$amountArgs,...$args,$customerId]);
    if ($query->fetchColumn()) {
        throw new SaleCreditBlocked('This '.$document.' would exceed the customer credit limit. Contact Finance.');
    }
}

function credit_control_actions(array $control): array
{
    return [
        $control['enforce_limit'] ? 'disable' : 'enable' => $control['enforce_limit'] ? 'Disable limit checking' : 'Enable limit checking',
        $control['manual_hold'] ? 'release' : 'hold' => $control['manual_hold'] ? 'Release manual hold' : 'Place manual hold',
    ];
}

function change_customer_credit_control(PDO $pdo, int $customerId, string $action, string $reason, bool $reconciled): void
{
    $reason=trim($reason);
    if ($reason==='' || mb_strlen($reason)>500) {
        throw new DomainException('Enter a reason of up to 500 characters.');
    }
    if ($action==='enable' && !$reconciled) {
        throw new DomainException('Confirm that historical payments have been reconciled before enabling automatic blocking.');
    }

    $pdo->beginTransaction();
    try {
        // Receipt posting, reversal, and sales take the office lock before the customer lock.
        $office=$pdo->prepare('SELECT id FROM offices WHERE id=? LOCK IN SHARE MODE');
        $office->execute([user()['office_id']]);
        $office->fetchColumn();
        $query=$pdo->prepare('SELECT id,office_id,active FROM customers WHERE id=? FOR UPDATE');
        $query->execute([$customerId]);
        $customer=$query->fetch();
        if (!$customer || !party_is_visible($pdo,$customer,true)) {
            throw new DomainException('Customer is unavailable in your Finance scope.');
        }
        $old=credit_control_state($pdo,$customerId);
        if (!isset(credit_control_actions($old)[$action])) {
            throw new DomainException('The available actions changed. Review the current credit profile and try again.');
        }
        if ($action==='enable' && !$customer['active']) {
            throw new DomainException('Only active customers can be enrolled in automatic credit blocking.');
        }

        $enforce=match($action) { 'enable'=>1, 'disable'=>0, default=>(int)$old['enforce_limit'] };
        $hold=match($action) { 'hold'=>1, 'release'=>0, default=>(int)$old['manual_hold'] };
        $holdReason=match($action) { 'hold'=>$reason, 'release'=>null, default=>$old['hold_reason'] ?? null };
        $actor=(int)user()['id'];
        $reconciledBy=$action==='enable' ? $actor : ($old['reconciled_by'] ?? null);
        $reconciledAt=$action==='enable' ? date('Y-m-d H:i:s') : ($old['reconciled_at'] ?? null);

        $query=$pdo->prepare('INSERT INTO customer_credit_controls
            (customer_id,enforce_limit,manual_hold,hold_reason,reconciled_by,reconciled_at,updated_by,updated_at)
            VALUES(?,?,?,?,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE enforce_limit=VALUES(enforce_limit),manual_hold=VALUES(manual_hold),
                hold_reason=VALUES(hold_reason),reconciled_by=VALUES(reconciled_by),reconciled_at=VALUES(reconciled_at),
                updated_by=VALUES(updated_by),updated_at=VALUES(updated_at)');
        $query->execute([$customerId,$enforce,$hold,$holdReason,$reconciledBy,$reconciledAt,$actor]);
        audit($pdo,'credit_'.$action,'customer',$customerId,[
            'reason'=>$reason,'enforce_limit'=>$enforce,'manual_hold'=>$hold,'reconciled_by'=>$reconciledBy,
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function credit_customer_query(string $where,string $from,string $today): array
{
    [$receivables,$args]=credit_receivable_aggregate($today);
    $commitments=credit_order_commitments_sql();
    return ["SELECT balances.*,GREATEST(credit_limit-exposure,0) AS headroom,
                   CASE WHEN active=0 THEN 'Inactive'
                        WHEN manual_hold=1 THEN 'Manual hold'
                        WHEN enforce_limit=0 THEN 'Limit checking off'
                        WHEN exposure>credit_limit THEN 'Over limit'
                        WHEN exposure=credit_limit THEN 'At limit'
                        ELSE 'Within limit' END AS credit_status
            FROM (SELECT ledger.*,receivable_exposure+order_commitments AS exposure
                  FROM (SELECT c.id,c.customer_code,c.name,c.active,c.credit_limit,c.credit_days,c.risk_category,
                         o.name AS office_name,COALESCE(k.enforce_limit,0) AS enforce_limit,
                         COALESCE(k.manual_hold,0) AS manual_hold,k.hold_reason,k.reconciled_at,
                         k.updated_at,reviewer.name AS reconciled_by,actor.name AS updated_by,
                         COALESCE(net.exposure,0) AS receivable_exposure,($commitments) AS order_commitments
                  $from LEFT JOIN ($receivables) net ON net.customer_id=c.id
                  LEFT JOIN customer_credit_controls k ON k.customer_id=c.id
                  LEFT JOIN users reviewer ON reviewer.id=k.reconciled_by
                  LEFT JOIN users actor ON actor.id=k.updated_by WHERE $where) ledger) balances",$args];
}

function handle_credit_control(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['credit-exposure','credit-profile'],true)) { return; }
    require_access('finance');
    header('Cache-Control: private, no-store');

    $id=filter_var($_GET['customer_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($path==='credit-profile' && !$id) { http_response_code(404); exit('Customer not found.'); }

    if ($path==='credit-profile' && $method==='POST') {
        require_access('finance','approve');
        verify_csrf();
        $action=$_POST['action'] ?? '';
        $reason=$_POST['reason'] ?? '';
        try {
            if (!is_string($action) || !is_string($reason)) { throw new DomainException('Choose a valid credit decision.'); }
            change_customer_credit_control($pdo,$id,$action,$reason,($_POST['reconciled'] ?? '')==='1');
            flash('Credit controls updated.');
        } catch (DomainException $error) { flash($error->getMessage(),'error'); }
        catch (Throwable $error) {
            error_log($error->getMessage());
            flash('The credit decision could not be saved. Try again.','error');
        }
        go('credit-profile?customer_id='.$id);
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    $today=date('Y-m-d');
    $from='FROM customers c LEFT JOIN offices o ON o.id=c.office_id';
    $args=[];
    // Scoped Finance users review their assigned customers. Shared customers are managed centrally.
    if ($path==='credit-profile') {
        $args=[$id];
        $where='c.id=?'.workflow_scope_filter('c.office_id','o.region_id',$args);
        [$sql,$balanceArgs]=credit_customer_query($where,$from,$today);
        $query=$pdo->prepare($sql);
        $query->execute([...$balanceArgs,...$args]);
        $customer=$query->fetch();
        if (!$customer) { http_response_code(404); exit('Customer not found in your Finance scope.'); }
        render_credit_profile($customer);
        exit;
    }

    $search=$_GET['q'] ?? '';
    if (!is_string($search)) { go('credit-exposure'); }
    $search=mb_substr(trim($search),0,120);
    $where='1=1'.workflow_scope_filter('c.office_id','o.region_id',$args);
    if ($search!=='') {
        $where.=' AND (c.name LIKE ? OR c.customer_code LIKE ?)';
        array_push($args,'%'.$search.'%','%'.$search.'%');
    }
    [$sql,$balanceArgs]=credit_customer_query($where,$from,$today);
    $order=' ORDER BY name,id';
    if (($_GET['format'] ?? '')==='csv') {
        $query=$pdo->prepare('SELECT customer_code,name,office_name,risk_category,credit_days,credit_limit,receivable_exposure,order_commitments,exposure,headroom,credit_status
                               FROM ('.$sql.') report'.$order);
        $query->execute([...$balanceArgs,...$args]);
        download_quality_report($query,'credit-exposure',['Customer code','Customer','Office','Risk','Credit days',
            'Credit limit','Outstanding invoices','Order commitments','Current exposure','Remaining credit','Credit status']);
    }
    $count=$pdo->prepare('SELECT COUNT(*) '.$from.' WHERE '.$where);
    $count->execute($args);
    $lastPage=max(1,(int)ceil((int)$count->fetchColumn()/50));
    $page=min($lastPage,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare($sql.$order.' LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute([...$balanceArgs,...$args]);
    render_credit_exposure($query->fetchAll(),$search,$page,$lastPage);
    exit;
}

function render_credit_exposure(array $customers, string $search, int $page, int $lastPage): void
{
    layout('Credit exposure',function () use ($customers,$search,$page,$lastPage) {
        $reportPath='credit-exposure?'.http_build_query(['q'=>$search]);
        ?><div class="procurement-shortcuts"><a href="<?=e(url('receivables'))?>">Receivables ledger</a></div>
        <div class="card formcard reportform"><form method="get">
            <label>Customer name or code<input name="q" value="<?=e($search)?>" maxlength="120"></label>
            <div><button class="btn">Search</button></div>
        </form></div>
        <div class="card"><div class="section">
            <div><h3>Customer credit exposure</h3><p>Exposure combines invoice balances and confirmed orders across offices, including posted payments, return credits and refunds.</p></div>
            <a class="btn btn-light" href="<?=e(url($reportPath.'&format=csv'))?>">Export CSV</a>
        </div><div class="scroll"><table>
            <thead><tr><th>CUSTOMER</th><th>OFFICE</th><th>RISK</th><th>CREDIT LIMIT</th><th>EXPOSURE</th><th>REMAINING</th><th>CREDIT STATUS</th></tr></thead>
            <tbody><?php if (!$customers): ?><tr><td colspan="7">No customers match your scope and search.</td></tr><?php endif; ?>
            <?php foreach ($customers as $customer): ?><tr>
                <td><a href="<?=e(url('credit-profile?customer_id='.$customer['id']))?>"><?=e($customer['name'])?></a><small><?=e($customer['customer_code'])?></small></td>
                <td><?=e($customer['office_name'] ?? 'Shared')?></td>
                <td><?=e($customer['risk_category'])?></td>
                <td>₹<?=number_format((float)$customer['credit_limit'],2)?></td>
                <td>₹<?=number_format((float)$customer['exposure'],2)?></td>
                <td>₹<?=number_format((float)$customer['headroom'],2)?></td>
                <td><?=e($customer['credit_status'])?></td>
            </tr><?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Credit exposure pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url($reportPath.'&page='.($page-1)))?>">Previous</a><?php endif; ?>
            <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
            <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url($reportPath.'&page='.($page+1)))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_credit_profile(array $customer): void
{
    layout('Customer credit profile',function () use ($customer) {
        ?><div class="procurement-shortcuts">
            <?php if (can_request_credit_limit() && $customer['active']): ?><a href="<?=e(url('credit-limit-new?customer_id='.$customer['id']))?>">Request credit terms</a><?php endif; ?>
            <a href="<?=e(url('receivables?'.http_build_query(['q'=>$customer['customer_code'],'status'=>'all'])))?>">Customer invoices</a>
        </div>
        <div class="hero"><h2><?=e($customer['name'])?></h2>
            <p><?=e($customer['customer_code'])?> · <?=e($customer['office_name'] ?? 'Shared')?> · <?=e($customer['credit_status'])?></p>
        </div>
        <div class="card"><div class="section"><h3>Credit terms and balance</h3></div>
            <div class="scroll"><table><thead><tr><th>CREDIT LIMIT</th><th>CREDIT DAYS</th><th>RISK</th><th>EXPOSURE</th><th>REMAINING</th></tr></thead>
            <tbody><tr><td>₹<?=number_format((float)$customer['credit_limit'],2)?></td><td><?=e($customer['credit_days'])?></td>
                <td><?=e($customer['risk_category'])?></td><td>₹<?=number_format((float)$customer['exposure'],2)?></td>
                <td>₹<?=number_format((float)$customer['headroom'],2)?></td></tr></tbody></table></div>
            <p>Outstanding invoices ₹<?=number_format((float)$customer['receivable_exposure'],2)?> · Order commitments ₹<?=number_format((float)$customer['order_commitments'],2)?></p>
            <p>Automatic limit checking is <?=$customer['enforce_limit']?'enabled':'off'?>. Manual hold is <?=$customer['manual_hold']?'active':'off'?>.</p>
            <?php if ($customer['hold_reason']!==null): ?><p class="notice">Hold reason <?=e($customer['hold_reason'])?></p><?php endif; ?>
            <?php if ($customer['reconciled_at']!==null): ?><p>Reconciliation confirmed by <?=e($customer['reconciled_by'])?> on <?=e($customer['reconciled_at'])?>.</p><?php endif; ?>
            <?php if ($customer['updated_at']!==null): ?><p>Last decision by <?=e($customer['updated_by'])?> on <?=e($customer['updated_at'])?>.</p><?php endif; ?>
        </div>
        <?php if (can_access('finance','approve')): ?>
        <div class="card formcard"><div class="section"><h3>Credit decision</h3></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label>Action<select name="action" required><option value="">Choose an action</option>
                    <?php foreach (credit_control_actions($customer) as $action=>$label): ?>
                        <?php if ($action==='enable' && !$customer['active']) { continue; } ?>
                        <option value="<?=e($action)?>"><?=e($label)?></option>
                    <?php endforeach; ?>
                </select></label>
                <?php if (!$customer['enforce_limit'] && $customer['active']): ?>
                <label class="wide credit-reconciliation"><input type="checkbox" name="reconciled" value="1"><span>
                    I have reconciled historical payments for this customer. Required when enabling limit checking.</span></label>
                <?php endif; ?>
                <label class="wide">Reason<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Save credit decision</button></div>
            </form>
        </div><?php endif;
    }, ['credit-exposure', 'Credit exposure']);
}
