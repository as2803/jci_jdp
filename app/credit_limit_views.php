<?php
declare(strict_types=1);

function handle_credit_limit_requests(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['credit-limit-requests','credit-limit-new','credit-limit-request'],true)) { return; }
    auth();
    if (!can_view_credit_limit_requests()) { http_response_code(403); exit('Permission denied.'); }
    header('Cache-Control: private, no-store');

    if ($path==='credit-limit-new') {
        if (!can_request_credit_limit()) { http_response_code(403); exit('Permission denied.'); }
        $customerId=filter_var($_GET['customer_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $customer=$customerId ? find_credit_limit_customer($pdo,$customerId) : null;
        if (!$customer) { http_response_code(404); exit('Customer not found in your scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $id=submit_credit_limit_request($pdo,$customerId,$_POST);
                flash('Credit request submitted for Finance evaluation.');
                go('credit-limit-request?id='.$id);
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The credit request could not be submitted. Try again.','error');
            }
            go('credit-limit-new?customer_id='.$customerId);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        $pending=active_credit_limit_request($pdo,$customerId);
        render_credit_limit_new($customer,$pending);
        exit;
    }

    if ($path==='credit-limit-request') {
        $id=filter_var($_GET['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $request=$id ? find_credit_limit_request($pdo,$id) : null;
        if (!$request) { http_response_code(404); exit('Credit request not found in your scope.'); }
        if ($method==='POST') {
            verify_csrf();
            try {
                $action=$_POST['action'] ?? '';
                if (!is_string($action)) { throw new DomainException('Choose a valid action.'); }
                change_credit_limit_request($pdo,$request,$action,$_POST);
                flash(match ($action) {
                    'evaluate'=>'Evaluation saved and routed to the approver.',
                    'approve'=>'Credit terms approved and assigned.',
                    'reject'=>'Credit request rejected.',
                    'withdraw'=>'Credit request withdrawn.',
                });
            } catch (DomainException $error) { flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The credit decision could not be saved. Try again.','error');
            }
            go('credit-limit-request?id='.$id);
        }
        if ($method!=='GET') { http_response_code(405); exit; }
        $exposure=can_access('credit_limits') ? credit_limit_exposure_now($pdo,(int)$request['customer_id']) : null;
        render_credit_limit_request($request,$exposure);
        exit;
    }

    if ($method!=='GET') { http_response_code(405); exit; }
    $reviewer=can_access('credit_limits','edit') || can_access('credit_limits','approve');
    $filters=($reviewer ? ['action'=>'My review queue'] : [])+['open'=>'Open requests','all'=>'All requests']+credit_limit_statuses();
    $filter=$_GET['status'] ?? ($reviewer ? 'action' : 'open');
    if (!is_string($filter) || !isset($filters[$filter])) { go('credit-limit-requests'); }
    $args=[];
    $from='FROM customer_credit_requests r JOIN customers c ON c.id=r.customer_id LEFT JOIN offices o ON o.id=c.office_id
           JOIN users u ON u.id=r.requested_by LEFT JOIN roles authority ON authority.id=r.required_role_id WHERE 1=1'.credit_limit_requests_scope($args);
    if ($filter==='action') {
        $queue=[];
        if (can_access('credit_limits','edit')) { $queue[]="r.status='submitted'"; }
        if (can_access('credit_limits','approve')) {
            $queue[]="(r.status IN ('submitted','evaluated') AND r.required_role_id=?
                        AND r.requested_by<>? AND (r.evaluated_by IS NULL OR r.evaluated_by<>?))";
            array_push($args,user()['role_id'],user()['id'],user()['id']);
        }
        $from.=' AND ('.implode(' OR ',$queue).')';
    } elseif ($filter==='open') { $from.=" AND r.status IN ('submitted','evaluated')"; }
    elseif ($filter!=='all') { $from.=' AND r.status=?'; $args[]=$filter; }

    $query=$pdo->prepare('SELECT COUNT(*) '.$from);
    $query->execute($args);
    $last=max(1,(int)ceil((int)$query->fetchColumn()/50));
    $page=min($last,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT r.id,r.proposed_limit,r.created_at,r.required_role,r.status,c.name AS customer,c.customer_code,
                          o.name AS office,u.name AS requester,authority.name AS authority_name '.$from.' ORDER BY r.id DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_credit_limit_register($query->fetchAll(),$filters,$filter,$page,$last);
    exit;
}

function render_credit_limit_register(array $rows, array $filters, string $filter, int $page, int $last): void
{
    $statuses=credit_limit_statuses();
    layout('Credit limit approvals',function () use ($rows,$filters,$filter,$page,$last,$statuses) {
        ?><div class="procurement-shortcuts">
            <?php if (can_access('customers')): ?><a href="<?=e(url('customers'))?>">Customer Master</a><?php endif; ?>
            <?php if (can_access('finance')): ?><a href="<?=e(url('credit-exposure'))?>">Credit exposure</a><?php endif; ?>
            <?php if (can_access('credit_limit_settings')): ?><a href="<?=e(url('credit-limit-settings'))?>">Approval settings</a><?php endif; ?>
        </div>
        <div class="card formcard reportform"><form method="get">
            <label>Status<select name="status"><?php foreach ($filters as $key=>$text): ?>
                <option value="<?=e($key)?>" <?=$key===$filter?'selected':''?>><?=e($text)?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Filter</button></div>
        </form></div>
        <div class="card"><div class="scroll"><table>
            <thead><tr><th>REQUEST</th><th>CUSTOMER</th><th>OFFICE</th><th>PROPOSED LIMIT</th><th>APPROVAL AUTHORITY</th><th>STATUS</th></tr></thead>
            <tbody><?php foreach ($rows as $row): ?><tr>
                <td><a href="<?=e(url('credit-limit-request?id='.$row['id']))?>">#<?=e($row['id'])?></a><small><?=e($row['requester'])?> · <?=e($row['created_at'])?></small></td>
                <td><?=e($row['customer'])?><small><?=e($row['customer_code'])?></small></td>
                <td><?=e($row['office'] ?? 'Shared')?></td><td>₹<?=number_format((float)$row['proposed_limit'],2)?></td>
                <td><?=e($row['authority_name'] ?? $row['required_role'])?></td><td><?=e($statuses[$row['status']])?></td>
            </tr><?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="6">No requests in this queue.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php if ($last>1): ?><nav class="report-pagination" aria-label="Credit request pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('credit-limit-requests?'.http_build_query(['status'=>$filter,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=$page?> of <?=$last?></span>
            <?php if ($page<$last): ?><a class="btn btn-light" href="<?=e(url('credit-limit-requests?'.http_build_query(['status'=>$filter,'page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_credit_limit_new(array $customer, ?array $pending): void
{
    layout('Request a credit limit change',function () use ($customer,$pending) {
        ?>        <div class="hero"><h2><?=e($customer['name'])?></h2><p><?=e($customer['customer_code'])?> · <?=e($customer['office'] ?? 'Shared')?></p></div>
        <?php if ($pending): ?>
            <p class="notice">A credit request is already open for this customer.
                <?php if (can_access('credit_limits') || (int)$pending['requested_by']===(int)user()['id']): ?>
                    <a href="<?=e(url('credit-limit-request?id='.$pending['id']))?>">View request</a>
                <?php endif; ?>
            </p>
        <?php elseif (!$customer['active']): ?><p class="notice">Activate the customer before submitting a credit request.</p>
        <?php else: ?>
            <div class="card formcard"><form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Proposed credit limit (INR)<input name="credit_limit" type="number" min="0" max="999999999999.99" step="0.01" value="<?=e($customer['credit_limit'])?>" required></label>
                <label>Proposed credit days<input name="credit_days" type="number" min="0" max="3650" step="1" value="<?=e($customer['credit_days'])?>" required></label>
                <label>Proposed risk category<select name="risk_category"><?php foreach (credit_limit_risks() as $risk): ?>
                    <option <?=$risk===$customer['risk_category']?'selected':''?>><?=e($risk)?></option>
                <?php endforeach; ?></select></label>
                <label class="wide">Business reason<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Submit for Finance evaluation</button></div>
            </form></div>
        <?php endif;
    }, ['credit-limit-requests', 'Credit limit approvals']);
}

function render_credit_limit_request(array $request, ?string $exposure): void
{
    $statuses=credit_limit_statuses();
    $finance=can_access('credit_limits');
    $evaluate=can_access('credit_limits','edit') && $request['status']==='submitted';
    $decide=credit_limit_can_decide($request);
    $reject=credit_limit_can_decide($request,true);
    $withdraw=(int)$request['requested_by']===(int)user()['id'] && in_array($request['status'],['submitted','evaluated'],true);

    layout('Credit limit request',function () use ($request,$statuses,$finance,$evaluate,$decide,$reject,$withdraw,$exposure) {
        ?><div class="procurement-shortcuts">
            <?php if (can_request_credit_limit() && in_array($request['status'],['approved','rejected','withdrawn'],true)): ?>
                <a href="<?=e(url('credit-limit-new?customer_id='.$request['customer_id']))?>">New credit request</a>
            <?php endif; ?>
        </div>
        <div class="hero"><h2><?=e($request['customer_name'])?></h2>
            <p><?=e($request['customer_code'])?> · Request #<?=e($request['id'])?> · <?=e($statuses[$request['status']])?></p>
        </div>
        <div class="card">
            <div class="section"><h3>Proposed credit terms</h3></div>
            <div class="scroll"><table><thead><tr><th>TERMS</th><th>CREDIT LIMIT</th><th>CREDIT DAYS</th><th>RISK CATEGORY</th></tr></thead>
            <tbody><tr><th>At submission</th><td>₹<?=number_format((float)$request['previous_limit'],2)?></td><td><?=e($request['previous_days'])?></td><td><?=e($request['previous_risk'])?></td></tr>
                <tr><th>Requested</th><td>₹<?=number_format((float)$request['proposed_limit'],2)?></td><td><?=e($request['proposed_days'])?></td><td><?=e($request['proposed_risk'])?></td></tr>
                <?php if ($request['status']==='approved'): ?><tr><th>Approved</th><td>₹<?=number_format((float)$request['proposed_limit'],2)?></td><td><?=e($request['proposed_days'])?></td><td><?=e($request['reviewed_risk'])?></td></tr><?php endif; ?>
            </tbody></table></div>
            <p>Approval authority <?=e($request['authority_name'] ?? $request['required_role'])?></p>
            <p>Requested by <?=e($request['requester'])?> on <?=e($request['created_at'])?>.</p>
            <p><?=nl2br(e($request['request_reason']))?></p>
            <?php if ($exposure!==null): ?><p>Current exposure ₹<?=number_format((float)$exposure,2)?>, including confirmed orders awaiting invoicing.</p><?php endif; ?>
            <?php if ($request['evaluated_at'] && $finance): ?>
                <p>Evaluated by <?=e($request['evaluator'])?> on <?=e($request['evaluated_at'])?>. Assessed risk <?=e($request['reviewed_risk'])?>.</p>
                <p>Exposure at evaluation ₹<?=number_format((float)$request['evaluation_exposure'],2)?></p>
                <p><?=nl2br(e($request['evaluation_note']))?></p>
            <?php endif; ?>
            <?php if ($request['decided_at']): ?>
                <p><?=e($statuses[$request['status']])?> by <?=e($request['decision_by'])?> on <?=e($request['decided_at'])?>.</p>
                <p><?=nl2br(e($request['decision_note']))?></p>
                <?php if ($finance && $request['decision_exposure']!==null): ?><p>Exposure at assignment ₹<?=number_format((float)$request['decision_exposure'],2)?></p><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($evaluate || $decide || $reject || $withdraw): ?>
        <div class="card formcard"><div class="section"><h3><?=$evaluate ? 'Finance evaluation' : (($decide || $reject) ? 'Approval decision' : 'Withdraw request')?></h3></div>
            <form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <?php if ($evaluate): ?>
                    <label>Assessed risk<select name="reviewed_risk"><?php foreach (credit_limit_risks() as $risk): ?>
                        <option <?=$risk===$request['proposed_risk']?'selected':''?>><?=e($risk)?></option>
                    <?php endforeach; ?></select></label>
                <?php endif; ?>
                <label class="wide"><?=$evaluate ? 'Evaluation findings' : 'Decision reason'?><textarea name="note" maxlength="500" required></textarea></label>
                <div class="actions wide">
                    <?php if ($evaluate): ?><button class="btn" name="action" value="evaluate">Route for approval</button><?php endif; ?>
                    <?php if ($decide): ?><button class="btn" name="action" value="approve">Approve credit terms</button><?php endif; ?>
                    <?php if ($reject): ?><button class="btn btn-light" name="action" value="reject">Reject</button><?php endif; ?>
                    <?php if ($withdraw): ?><button class="btn btn-light" name="action" value="withdraw">Withdraw request</button><?php endif; ?>
                </div>
            </form>
        </div><?php endif;
    }, ['credit-limit-requests', 'Credit limit approvals']);
}
