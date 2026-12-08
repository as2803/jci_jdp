<?php
declare(strict_types=1);

function credit_limit_risks(): array
{
    return ['Normal','Medium','High'];
}

function credit_limit_statuses(): array
{
    return ['submitted'=>'Awaiting evaluation','evaluated'=>'Awaiting approval','approved'=>'Approved',
            'rejected'=>'Rejected','withdrawn'=>'Withdrawn'];
}


function can_request_credit_limit(): bool
{
    return can_access('credit_limits','create') || can_access('customers','edit');
}

function can_view_credit_limit_requests(): bool
{
    return can_access('credit_limits') || can_request_credit_limit();
}

function credit_limit_scope_filter(array &$args): string
{
    $user=user();
    if ($user['role_code']==='FINANCE_HEAD') { return ''; }
    if ($user['role_code']==='FINANCE_MANAGER' && $user['office_type']==='HO') {
        $args[]=(int)$user['office_id'];
        return ' AND (c.office_id=? OR c.office_id IS NULL)';
    }
    return workflow_scope_filter('c.office_id','o.region_id',$args);
}

function credit_limit_customer_in_scope(PDO $pdo, array $customer): bool
{
    return user()['role_code']==='FINANCE_HEAD'
        || ($customer['office_id']===null && user()['role_code']==='FINANCE_MANAGER' && user()['office_type']==='HO')
        || party_is_visible($pdo,$customer,true);
}

function find_credit_limit_customer(PDO $pdo, int $id): ?array
{
    $args=[$id];
    $scope=credit_limit_scope_filter($args);
    $query=$pdo->prepare('SELECT c.id,c.customer_code,c.name,c.active,c.credit_limit,c.credit_days,c.risk_category,
                                  o.name AS office FROM customers c LEFT JOIN offices o ON o.id=c.office_id WHERE c.id=?'.$scope);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function credit_limit_requests_scope(array &$args): string
{
    $scope=credit_limit_scope_filter($args);
    if (!can_access('credit_limits')) {
        $scope.=' AND r.requested_by=?';
        $args[]=(int)user()['id'];
    }
    return $scope;
}

function find_credit_limit_request(PDO $pdo, int $id): ?array
{
    $args=[$id];
    $scope=credit_limit_requests_scope($args);
    $query=$pdo->prepare('SELECT r.*,c.customer_code,c.name AS customer_name,c.active,o.name AS office,
                            maker.name AS requester,reviewer.name AS evaluator,decision.name AS decision_by,authority.name AS authority_name
                          FROM customer_credit_requests r JOIN customers c ON c.id=r.customer_id
                          LEFT JOIN offices o ON o.id=c.office_id JOIN users maker ON maker.id=r.requested_by
                          LEFT JOIN users reviewer ON reviewer.id=r.evaluated_by LEFT JOIN users decision ON decision.id=r.decided_by
                          LEFT JOIN roles authority ON authority.id=r.required_role_id
                          WHERE r.id=?'.$scope);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function active_credit_limit_request(PDO $pdo, int $customerId): ?array
{
    $query=$pdo->prepare("SELECT id,requested_by FROM customer_credit_requests
                          WHERE customer_id=? AND status IN ('submitted','evaluated')");
    $query->execute([$customerId]);
    return $query->fetch() ?: null;
}

function lock_credit_limit_customer(PDO $pdo, int $id): array
{
    // Approval shares the customer lock with invoice posting, order confirmation and receipts.
    $office=$pdo->prepare('SELECT id FROM offices WHERE id=? LOCK IN SHARE MODE');
    $office->execute([user()['office_id']]);
    $office->fetchColumn();
    $query=$pdo->prepare('SELECT id,office_id,active,credit_limit,credit_days,risk_category FROM customers WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $customer=$query->fetch();
    if (!$customer || !credit_limit_customer_in_scope($pdo,$customer)) {
        throw new DomainException('The customer is outside your credit approval scope.');
    }
    return $customer;
}

function credit_limit_note(mixed $value, string $error): string
{
    if (!is_string($value) || trim($value)==='' || mb_strlen(trim($value))>500) {
        throw new DomainException($error);
    }
    return trim($value);
}

function submit_credit_limit_request(PDO $pdo, int $customerId, array $input): int
{
    if (!can_request_credit_limit()) { throw new DomainException('Your role cannot submit credit requests.'); }
    try { $amount=receivable_money_cents($input['credit_limit'] ?? null); }
    catch (DomainException) { throw new DomainException('Enter a non-negative credit limit with up to two decimal places.'); }
    $days=filter_var($input['credit_days'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>3650]]);
    $risk=$input['risk_category'] ?? '';
    $key=$input['request_key'] ?? '';
    if ($days===false || ($amount>0 && $days<1)) {
        throw new DomainException('A positive credit limit requires between 1 and 3,650 credit days.');
    }
    if (!in_array($risk,credit_limit_risks(),true) || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Choose a valid risk category and reload the request form if needed.');
    }
    $notes=credit_limit_note($input['reason'] ?? null,'Enter a request reason of up to 500 characters.');
    $proposed=receivable_decimal($amount);
    $requester=(int)user()['id'];

    $pdo->beginTransaction();
    try {
        $customer=lock_credit_limit_customer($pdo,$customerId);
        $prior=$pdo->prepare('SELECT id FROM customer_credit_requests WHERE request_key=? AND customer_id=? AND requested_by=?');
        $prior->execute([$key,$customerId,$requester]);
        if ($id=$prior->fetchColumn()) { $pdo->commit(); return (int)$id; }
        if (!$customer['active']) { throw new DomainException('Credit requests require an active customer.'); }
        if (active_credit_limit_request($pdo,$customerId)) { throw new DomainException('This customer already has an open credit request.'); }
        if ($amount===receivable_money_cents((string)$customer['credit_limit']) && $days===(int)$customer['credit_days']
            && $risk===$customer['risk_category']) {
            throw new DomainException('Change the credit limit, credit days or risk category before submitting.');
        }
        $authority=finance_approval_authority($pdo,$amount);
        $pdo->prepare('INSERT INTO customer_credit_requests
                        (request_key,customer_id,office_id,requested_by,previous_limit,previous_days,previous_risk,
                         proposed_limit,proposed_days,proposed_risk,required_role,required_role_id,request_reason)
                        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$key,$customerId,$customer['office_id'],$requester,$customer['credit_limit'],$customer['credit_days'],
                $customer['risk_category'],$proposed,$days,$risk,$authority['code'],$authority['id'],$notes]);
        $id=(int)$pdo->lastInsertId();
        audit($pdo,'credit_limit_submitted','credit_limit_request',$id,['customer_id'=>$customerId,'proposed_limit'=>$proposed,'required_role'=>$authority['code'],'required_role_id'=>$authority['id']]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function credit_limit_can_decide(array $request, bool $reject=false): bool
{
    $ready=$request['status']==='evaluated' || ($reject && $request['status']==='submitted');
    return $ready && can_access('credit_limits','approve')
        && (int)user()['role_id']===(int)$request['required_role_id']
        && (int)user()['id']!==(int)$request['requested_by'] && (int)user()['id']!==(int)$request['evaluated_by'];
}

function credit_limit_exposure_now(PDO $pdo, int $customerId): string
{
    [$receivables,$args]=credit_receivable_aggregate(date('Y-m-d'));
    $orders=credit_order_commitments_sql();
    $query=$pdo->prepare("SELECT COALESCE(net.exposure,0)+($orders) FROM customers c
                         LEFT JOIN ($receivables) net ON net.customer_id=c.id WHERE c.id=?");
    $query->execute([...$args,$customerId]);
    return (string)$query->fetchColumn();
}

function change_credit_limit_request(PDO $pdo, array $visible, string $action, array $input): void
{
    $actor=(int)user()['id'];
    $id=(int)$visible['id'];
    $customerId=(int)$visible['customer_id'];
    $note=credit_limit_note($input['note'] ?? null,'Enter evaluation findings or a decision reason of up to 500 characters.');

    $pdo->beginTransaction();
    try {
        $customer=lock_credit_limit_customer($pdo,$customerId);
        $query=$pdo->prepare('SELECT * FROM customer_credit_requests WHERE id=? AND customer_id=? FOR UPDATE');
        $query->execute([$id,$customerId]);
        $request=$query->fetch();
        $allowed=$request && match ($action) {
            'evaluate'=>can_access('credit_limits','edit') && $request['status']==='submitted',
            'approve'=>credit_limit_can_decide($request),
            'reject'=>credit_limit_can_decide($request,true),
            'withdraw'=>(int)$request['requested_by']===$actor && in_array($request['status'],['submitted','evaluated'],true),
            default=>false,
        };
        if (!$allowed) { throw new DomainException('This action is unavailable for your role or the current request status.'); }

        if (in_array($action,['evaluate','approve'],true)) {
            $current=[$customer['office_id'],(string)$customer['credit_limit'],(int)$customer['credit_days'],$customer['risk_category']];
            $previous=[$request['office_id'],(string)$request['previous_limit'],(int)$request['previous_days'],$request['previous_risk']];
            if ($current!==$previous || !$customer['active']) {
                throw new DomainException('Customer scope or credit terms changed, or the customer is inactive. Withdraw the request and submit a new one when eligible.');
            }
        }

        if ($action==='evaluate') {
            $risk=$input['reviewed_risk'] ?? '';
            if (!in_array($risk,credit_limit_risks(),true)) { throw new DomainException('Choose the assessed risk category.'); }
            $exposure=credit_limit_exposure_now($pdo,$customerId);
            $pdo->prepare("UPDATE customer_credit_requests SET status='evaluated',evaluated_by=?,evaluated_at=NOW(),
                           reviewed_risk=?,evaluation_note=?,evaluation_exposure=? WHERE id=?")
                ->execute([$actor,$risk,$note,$exposure,$id]);
            audit($pdo,'credit_limit_evaluated','credit_limit_request',$id,['customer_id'=>$customerId,'risk'=>$risk,'exposure'=>$exposure]);
        } else {
            $status=match ($action) {'approve'=>'approved','reject'=>'rejected','withdraw'=>'withdrawn'};
            $exposure=null;
            if ($action==='approve') {
                $exposure=credit_limit_exposure_now($pdo,$customerId);
                $terms=['credit_limit'=>$request['proposed_limit'],'credit_days'=>$request['proposed_days'],'risk_category'=>$request['reviewed_risk']];
                $pdo->prepare('UPDATE customers SET credit_limit=?,credit_days=?,risk_category=? WHERE id=?')
                    ->execute([...array_values($terms),$customerId]);
                party_log($pdo,'customers',$customerId,$customer['office_id']===null ? null : (int)$customer['office_id'],
                    'credit_limit_approved',party_master_changes('customers',$customer,$terms),$note);
            }
            $pdo->prepare('UPDATE customer_credit_requests SET status=?,decided_by=?,decided_at=NOW(),decision_note=?,decision_exposure=? WHERE id=?')
                ->execute([$status,$actor,$note,$exposure,$id]);
            audit($pdo,'credit_limit_'.$status,'credit_limit_request',$id,[
                'customer_id'=>$customerId,'old_limit'=>$request['previous_limit'],'proposed_limit'=>$request['proposed_limit'],
                'required_role'=>$request['required_role'],'exposure'=>$exposure,'reason'=>$note,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
