<?php
declare(strict_types=1);

function finance_approval_policy_config(string $workflow): array
{
    return match ($workflow) {
        'credit_limit'=>['table'=>'credit_limit_policy','permission'=>'credit_limit_settings','module'=>'credit_limits',
            'settings_route'=>'credit-limit-settings','register'=>'credit-limit-requests','title'=>'Credit limit approval settings'],
        'writeoff'=>['table'=>'finance_writeoff_policy','permission'=>'writeoff_settings','module'=>'writeoffs',
            'settings_route'=>'writeoff-settings','register'=>'writeoffs','title'=>'Write-off approval settings'],
    };
}

function finance_approval_policy(PDO $pdo,string $workflow='credit_limit'): array
{
    $table=finance_approval_policy_config($workflow)['table'];
    $row=$pdo->query("SELECT * FROM $table WHERE id=1")->fetch();
    if (!$row) { throw new DomainException('The approval rules are unavailable.'); }
    return $row;
}

function finance_approval_authority(PDO $pdo,int $amount,string $workflow='credit_limit'): array
{
    $policy=finance_approval_policy($pdo,$workflow);
    $band=match (true) {
        $amount<=receivable_money_cents((string)$policy['first_ceiling'])=>'first',
        $amount<=receivable_money_cents((string)$policy['second_ceiling'])=>'second',
        default=>'highest',
    };
    $query=$pdo->prepare('SELECT id,code FROM roles WHERE id=?');
    $query->execute([$policy[$band.'_role_id']]);
    $role=$query->fetch();
    if (!$role) { throw new DomainException('The assigned approval role is unavailable. Contact an administrator.'); }
    return $role;
}

function finance_approval_eligible_roles(PDO $pdo,string $workflow): array
{
    $query=$pdo->prepare("SELECT r.id,r.code,r.name FROM roles r
        LEFT JOIN role_permissions p ON p.role_id=r.id AND p.module_code=?
        WHERE r.code='ADMIN' OR (p.can_view=1 AND p.can_approve=1)
        ORDER BY r.name");
    $query->execute([finance_approval_policy_config($workflow)['module']]);
    return $query->fetchAll();
}

function save_finance_approval_policy(PDO $pdo,array $input,string $workflow='credit_limit'): void
{
    $config=finance_approval_policy_config($workflow);
    if (!can_access($config['permission'],'edit')) { throw new DomainException('Your role cannot change these approval settings.'); }
    try {
        $first=receivable_money_cents($input['first_ceiling'] ?? null);
        $second=receivable_money_cents($input['second_ceiling'] ?? null);
    } catch (DomainException) { throw new DomainException('Enter both ceilings in rupees with up to two decimal places.'); }
    if ($first<1 || $second<=$first) { throw new DomainException('Enter two positive ceilings in increasing order.'); }
    $reason=credit_limit_note($input['reason'] ?? null,'Enter a reason for changing the approval rules.');
    $revision=filter_var($input['revision'] ?? null,FILTER_VALIDATE_INT);
    $roles=[];
    foreach (['first','second','highest'] as $band) {
        $roles[$band]=filter_var($input[$band.'_role_id'] ?? null,FILTER_VALIDATE_INT);
    }
    $eligible=array_column(finance_approval_eligible_roles($pdo,$workflow),'code','id');
    foreach ($roles as $id) {
        if (!$id || !isset($eligible[$id])) { throw new DomainException('Choose a role with approval access for each band.'); }
    }

    $pdo->beginTransaction();
    try {
        $before=finance_approval_policy($pdo,$workflow);
        $table=$config['table'];
        $terms=[receivable_decimal($first),receivable_decimal($second),...array_values($roles)];
        $query=$pdo->prepare("UPDATE $table SET first_ceiling=?,second_ceiling=?,first_role_id=?,
                            second_role_id=?,highest_role_id=?,updated_by=?,updated_at=NOW(),revision=revision+1
                            WHERE id=1 AND revision=?");
        $query->execute([...$terms,user()['id'],$revision]);
        if (!$query->rowCount()) { throw new DomainException('The approval rules changed. Reload the page and review them before saving.'); }
        audit($pdo,$workflow==='writeoff' ? 'finance_writeoff_policy_updated' : 'credit_limit_policy_updated',$table,1,[
            'previous'=>$before,'ceilings'=>array_slice($terms,0,2),'roles'=>$roles,'reason'=>$reason,
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function handle_finance_approval_settings(PDO $pdo,string $path,string $method): void
{
    $workflow=match ($path) {'credit-limit-settings'=>'credit_limit','writeoff-settings'=>'writeoff',default=>null};
    if ($workflow===null) { return; }
    $config=finance_approval_policy_config($workflow);
    require_access($config['permission']);
    header('Cache-Control: private, no-store');
    if ($method==='POST') {
        require_access($config['permission'],'edit');
        verify_csrf();
        try {
            save_finance_approval_policy($pdo,$_POST,$workflow);
            flash('Approval rules saved.');
        } catch (DomainException $error) { flash($error->getMessage(),'error'); }
        catch (Throwable $error) {
            error_log($error->getMessage());
            flash('Approval rules could not be saved. Try again.','error');
        }
        go($config['settings_route']);
    }
    if ($method!=='GET') { http_response_code(405); exit; }
    $policy=finance_approval_policy($pdo,$workflow);
    $roles=finance_approval_eligible_roles($pdo,$workflow);
    $names=$pdo->query('SELECT id,name FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
    $labels=['first'=>'First band','second'=>'Second band','highest'=>'Above the second ceiling'];
    $edit=can_access($config['permission'],'edit');
    $canView=$workflow==='credit_limit' ? can_view_credit_limit_requests() : can_access('writeoffs');
    layout($config['title'],function () use ($policy,$roles,$names,$labels,$edit,$canView,$config) {
        ?><div class="procurement-shortcuts">
            <?php if ($canView): ?><a href="<?=e(url($config['register']))?>">Approval register</a><?php endif; ?>
            <?php if (can_access('role_access','edit')): ?><a href="<?=e(url('role-access'))?>">Role access</a><?php endif; ?>
        </div>
        <div class="card formcard"><div class="section"><div><h3>Approval bands</h3>
            <p>New requests use the saved rules. Open requests retain the authority assigned at submission.</p>
        </div></div>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="revision" value="<?=e($policy['revision'])?>">
            <label>First ceiling (INR)<input name="first_ceiling" type="number" min="0.01" max="999999999999.99" step="0.01" value="<?=e($policy['first_ceiling'])?>" <?=$edit?'required':'readonly'?>></label>
            <label>Second ceiling (INR)<input name="second_ceiling" type="number" min="0.01" max="999999999999.99" step="0.01" value="<?=e($policy['second_ceiling'])?>" <?=$edit?'required':'readonly'?>></label>
            <?php foreach ($labels as $band=>$label): ?>
                <label><?=e($label)?> approver
                    <?php $current=$policy[$band.'_role_id']; ?>
                    <?php if ($edit): ?><select name="<?=e($band.'_role_id')?>" required>
                        <?php if (!in_array($current,array_column($roles,'id'))): ?><option value="">Select an eligible role</option><?php endif; ?>
                        <?php foreach ($roles as $role): ?><option value="<?=e($role['id'])?>" <?=$role['id']==$current?'selected':''?>><?=e($role['name'])?></option><?php endforeach; ?>
                    </select><?php else: ?><input value="<?=e($names[$current] ?? 'Unavailable')?>" readonly><?php endif; ?>
                </label>
            <?php endforeach; ?>
            <?php if ($edit): ?><label class="wide">Reason<textarea name="reason" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Save approval rules</button></div><?php endif; ?>
        </form></div><?php
    });
    exit;
}
