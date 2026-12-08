<?php
declare(strict_types=1);

function requisition_designation_rank(array $person): int
{
    $name = preg_replace('/[^a-z0-9]+/', '', strtolower($person['designation'] ?? ''));
    if ($name !== '') {
        if (!(int)$person['designation_active']) {
            return 0;
        }
        return match ($name) {
            'ja', 'ji', 'juniorassistant', 'juniorinspector', 'accountant' => 10,
            'dpcm', 'dpcmanager', 'dpcincharge', 'dpcmanagerincharge' => 20,
            'am', 'assistantmanager', 'asstmanager' => 30,
            'rm', 'regionalmanager', 'regionalofficemanager' => 40,
            'dm', 'dymanager', 'deputymanager' => 50,
            'manager' => 60,
            'srmanager', 'seniormanager' => 70,
            'chiefmanager', 'cm' => 80,
            'dgp', 'dgm', 'deputygeneralmanager' => 90,
            'gm', 'generalmanager' => 100,
            'directorfinance', 'financedirector' => 110,
            'md', 'managingdirector' => 120,
            default => 0,
        };
    }

    // Existing accounts can predate Designation Master. Do not infer a rank for
    // a custom designation, or turn an entry-level DPC Officer into an approver.
    return match ($person['role_code']) {
        'DPC_OFFICER' => 10,
        'RO_MANAGER' => 40,
        'HO_MANAGER', 'ADMIN' => 60,
        'PROCUREMENT_HEAD' => 80,
        'DIRECTOR' => 110,
        'APPROVER' => match ($person['office_type']) {
            'DPC' => 20, 'RO', 'SHOP' => 40, 'HO' => 60, default => 0,
        },
        default => 0,
    };
}

function requisition_approval_context(PDO $pdo): array
{
    $offices = $pdo->query("SELECT id,code,name,type,region_id FROM offices
        WHERE is_active=1 AND type IN ('DPC','RO','SHOP','HO') ORDER BY name")->fetchAll();
    $people = $pdo->query("SELECT u.id,u.name,u.email,u.is_active,u.office_id,u.role_id,
        o.type AS office_type, o.name AS office_name, r.code AS role_code, r.name AS role_name,
        d.name AS designation,d.is_active AS designation_active,
        (r.code='ADMIN' OR (p.can_view=1 AND p.can_approve=1)) AS can_approve
        FROM users u JOIN offices o ON o.id=u.office_id JOIN roles r ON r.id=u.role_id
        LEFT JOIN designations d ON d.id=u.designation_id
        LEFT JOIN role_permissions p ON p.role_id=u.role_id AND p.module_code='procurement'")->fetchAll();
    foreach ($people as &$person) {
        $person['rank'] = requisition_designation_rank($person);
    }
    unset($person);
    usort($people, static fn(array $a,array $b): int => [$a['rank'], $a['name'], $a['id']] <=> [$b['rank'], $b['name'], $b['id']]);
    return ['offices'=>array_column($offices,null,'id'), 'people'=>array_column($people,null,'id'), 'rules'=>workflow_rules($pdo)];
}

function requisition_chain(array $offices, int $officeId): array
{
    $office = $offices[$officeId] ?? null;
    $chain = [];
    foreach ([3=>['DPC'], 2=>['RO','SHOP'], 1=>['HO']] as $level=>$types) {
        if (!$office || !in_array($office['type'],$types,true)) {
            continue;
        }
        $chain[$level] = $office;
        $office = $offices[(int)$office['region_id']] ?? null;
    }
    return isset($chain[1]) && (!isset($chain[3]) || isset($chain[2])) ? $chain : [];
}

function requisition_global_authorities(array $viewer): bool
{
    return $viewer['role_code']==='ADMIN' || $viewer['office_type']==='HO';
}

function requisition_request_offices(array $context, array $maker): array
{
    return array_filter($context['offices'], static function (array $office) use ($maker,$context): bool {
        if (requisition_global_authorities($maker)) {
            return true;
        }
        $inScope = (int)$office['id']===(int)$maker['office_id'];
        if (in_array($maker['office_type'],['RO','SHOP'],true)) {
            $region = requisition_chain($context['offices'],(int)$office['id'])[2] ?? null;
            $inScope = $inScope || ($region && (int)$region['id']===(int)$maker['office_id']);
        }
        return $inScope;
    });
}

function requisition_stage(int $level): string
{
    return match ($level) {3=>'DPC',2=>'Regional Office',1=>'Head Office'};
}

function requisition_stage_kind(int $level): string
{
    return match ($level) {3=>'pr_dpc',2=>'pr_region',1=>'pr_head'};
}

function requisition_eligible_person(array $context, array $maker, array $candidate, int $level, int $officeId, int $above): bool
{
    $requiredRole = (int)($context['rules'][requisition_stage_kind($level)]['required_role_id'] ?? 0);
    return (int)$candidate['is_active'] && (int)$candidate['can_approve']
        && (int)$candidate['office_id']===$officeId && (int)$candidate['id']!==(int)$maker['id']
        && $candidate['rank']>=20 && $candidate['rank']>$above
        && (!$requiredRole || (int)$candidate['role_id']===$requiredRole);
}

function requisition_planned_groups(array $context, array $maker, int $officeId): array
{
    $chain = requisition_chain($context['offices'],$officeId);
    $start = office_level($maker['office_type']);
    $makerRank = $maker['rank'];
    $options = [];
    if (!$chain || !$start) {
        return $options;
    }
    foreach ($chain as $level=>$office) {
        if ($level > $start) {
            continue;
        }
        $options[$level] = [
            'office'=>$office['name'],
            'required'=>$level!==3,
            'people'=>array_filter($context['people'], static fn(array $candidate): bool =>
                requisition_eligible_person($context,$maker,$candidate,$level,(int)$office['id'],$makerRank)),
        ];
    }
    return $options;
}

function requisition_authority_groups(array $context, array $maker, int $officeId, int $previousRank=0): array
{
    $chain = requisition_chain($context['offices'],$officeId);
    if (!$chain) {
        return [];
    }
    $requestingOffice = $context['offices'][$officeId];
    $groups = [];
    foreach ([2,1] as $level) {
        $target = $chain[$level] ?? null;
        if (!$target || ($level===2 && ($requestingOffice['type']!=='DPC' || $target['type']!=='RO'))) {
            continue;
        }
        $isHeadFallback = $level===1 && $requestingOffice['type']!=='HO';
        $minimumRank = $isHeadFallback ? 50 : ($level===2 ? 40 : 20);
        $above = max($maker['rank'],$previousRank,$minimumRank-1);
        $groups[$level] = [
            'id'=>(int)$target['id'],
            'office'=>$target['name'],
            'code'=>$target['code'],
            'people'=>array_filter($context['people'],static fn(array $candidate): bool =>
                (!$isHeadFallback || $candidate['designation']!==null)
                && requisition_eligible_person($context,$maker,$candidate,$level,(int)$target['id'],$above)),
        ];
    }
    return $groups;
}

function requisition_preferred_authorities(array $groups): array
{
    if (isset($groups[2])) {
        $regionalManagers = array_filter($groups[2]['people'],static fn(array $person): bool =>
            $person['role_code']==='RO_MANAGER' || $person['rank']===40);
        if ($regionalManagers) {
            $groups[2]['people'] = $regionalManagers;
            return [2=>$groups[2]];
        }
    }
    return array_intersect_key($groups,[1=>true]);
}

function requisition_select_authority(array $groups, int $officeId, int $approverId): int
{
    if (!$groups) {
        throw new DomainException('The requesting office needs an active reporting line to Head Office in Organization & locations.');
    }
    foreach ($groups as $level=>$group) {
        if ($group['id']===$officeId && isset($group['people'][$approverId])) {
            return $level;
        }
    }
    if (!array_filter(array_column($groups,'people'))) {
        throw new DomainException('No eligible approving authority is available. Check the reporting office, designation and Procurement approval permission in User management.');
    }
    throw new DomainException('Select an eligible approving authority from the listed approving office.');
}

function requisition_current_stage(array $request, array $groups): int
{
    if (!empty($request['head_approver_id']) || !empty($request['regional_approver_id'])) {
        return (int)$request['approval_level'];
    }
    $assigned = (int)($request['approver_id'] ?? 0);
    foreach ($groups as $level=>$group) {
        if ($assigned && isset($group['people'][$assigned])) {
            return $level;
        }
    }
    return array_key_first(requisition_preferred_authorities($groups)) ?? 1;
}

function requisition_review_assignment(PDO $pdo, array $context, array $request, int $viewerId): ?array
{
    $maker = $context['people'][(int)$request['created_by']] ?? null;
    if (!$maker || $request['status']!=='pending' || (int)$maker['id']===$viewerId) {
        return null;
    }
    $planned = !empty($request['head_approver_id']) && !empty($request['regional_approver_id']);
    $groups = $planned
        ? requisition_planned_groups($context,$maker,(int)$request['office_id'])
        : requisition_authority_groups($context,$maker,(int)$request['office_id'],(int)$request['previous_approval_rank']);
    if (empty($request['approver_id'])) {
        $groups = requisition_preferred_authorities($groups);
    }
    $stage = requisition_current_stage($request,$groups);
    if (!isset($groups[$stage]['people'][$viewerId])) {
        return null;
    }
    $rank = $groups[$stage]['people'][$viewerId]['rank'];
    if ($rank <= (int)($request['previous_approval_rank'] ?? 0)) {
        return null;
    }
    $assigned = (int)($request['approver_id'] ?? 0);
    $delegationId = null;
    if ($assigned && $assigned!==$viewerId) {
        // Both accounts must remain eligible for the same stage.
        if (!isset($groups[$stage]['people'][$assigned])) {
            return null;
        }
        $query = $pdo->prepare("SELECT id FROM procurement_delegations WHERE delegator_id=? AND delegatee_id=?
            AND status='approved' AND start_date<=CURDATE() AND end_date>=CURDATE() ORDER BY id DESC LIMIT 1");
        $query->execute([$assigned,$viewerId]);
        $delegationId = $query->fetchColumn() ?: null;
        if (!$delegationId) {
            return null;
        }
    }
    return ['stage'=>$stage,'groups'=>$groups,'rank'=>$rank,'delegation_id'=>$delegationId,'planned'=>$planned];
}

function requisition_approver_label(array $person): string
{
    return $person['name'].' · '.($person['designation'] ?: $person['role_name']);
}

function render_requisition_decision(int $id, bool $detail=false): void
{
    ?>
    <form class="<?=$detail ? 'compact-form' : 'inline'?>" method="post" action="<?=e(url('requisitions'))?>">
        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
        <input type="hidden" name="id" value="<?=$id?>">
        <?php if ($detail): ?>
            <input type="hidden" name="return_to_detail" value="1">
            <label>Decision comment <input name="comment" maxlength="500" placeholder="Optional"></label>
        <?php endif; ?>
        <button class="btn" name="action" value="approve">Approve</button>
        <button class="btn btn-light" name="action" value="reject">Return</button>
    </form>
    <?php
}

function requisition_action(PDO $pdo): never
{
    require_access('procurement','view');
    require_access('procurement','approve');
    verify_csrf();
    $id = filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT);
    $action = $_POST['action'] ?? '';
    $returnUrl = $id>0 && ($_POST['return_to_detail'] ?? '')==='1'
        ? 'requisitions/view?id='.$id
        : 'requisitions';
    $comment = is_string($_POST['comment'] ?? '') ? trim($_POST['comment'] ?? '') : '';
    if ($id<=0 || !in_array($action,['approve','reject'],true) || mb_strlen($comment)>500) {
        flash('Choose a valid approval action and keep the comment under 500 characters.','error');
        go($returnUrl);
    }
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare("SELECT * FROM requisitions WHERE id=? AND status='pending' FOR UPDATE");
        $query->execute([$id]);
        $request = $query->fetch();
        $viewerId = (int)user()['id'];
        $assignment = $request ? requisition_review_assignment($pdo,requisition_approval_context($pdo),$request,$viewerId) : null;
        if (!$assignment) {
            throw new DomainException('This requisition requires an eligible, assigned approver other than the requester.');
        }
        $stage = $assignment['stage'];
        $name = requisition_stage($stage);
        $event = ($action==='reject' ? 'rejected' : 'approved').'_level_'.$stage;
        $next = null;
        if ($action==='approve' && $stage>1 && $assignment['planned']) {
            $nextLevel = $stage===3 ? 2 : 1;
            $column = $nextLevel===2 ? 'regional_approver_id' : 'head_approver_id';
            $planned = (int)$request[$column];
            $eligible = array_filter($assignment['groups'][$nextLevel]['people'] ?? [],
                static fn(array $person): bool => $person['rank']>$assignment['rank']);
            $next = $planned ? ($eligible[$planned] ?? null) : reset($eligible);
            if (!$next) {
                throw new DomainException('The next '.requisition_stage($nextLevel).' approver is unavailable or needs a higher designation. Update the approval route before continuing.');
            }
            $pdo->prepare('UPDATE requisitions SET approval_level=?,approver_id=?,previous_approval_rank=? WHERE id=?')
                ->execute([$nextLevel,$next['id'],$assignment['rank'],$id]);
            $notice = $name.' approval saved. Sent to '.requisition_approver_label($next).' for '.requisition_stage($nextLevel).' approval.';
        } else {
            $status = $action==='approve' ? 'approved' : 'rejected';
            $pdo->prepare('UPDATE requisitions SET status=?,approved_by=?,approved_at=NOW() WHERE id=?')
                ->execute([$status,$viewerId,$id]);
            $notice = $action==='approve' ? 'Requisition approved by '.$name.'.' : 'Requisition returned by '.$name.'.';
        }
        $pdo->prepare('INSERT INTO requisition_events(requisition_id,user_id,event,comment) VALUES(?,?,?,?)')
            ->execute([$id,$viewerId,$event,$comment ?: $notice]);
        $auditAction = $action==='reject' ? 'rejected' : ($next ? 'approve_level_'.$stage : 'approved');
        audit($pdo,$auditAction,'requisition',$id,['approval_level'=>$stage,
            'next_approver_id'=>$next['id'] ?? null,'delegation_id'=>$assignment['delegation_id']]);
        $pdo->commit();
        flash($notice);
    } catch (Throwable $error) {
        $pdo->rollBack();
        if (!$error instanceof DomainException) {
            error_log($error->getMessage());
        }
        flash($error instanceof DomainException ? $error->getMessage() : 'Approval could not be saved.','error');
    }
    go($returnUrl);
}

function requisition_read_scope(?int $office, ?int $region, array &$args): string
{
    if ($office===null && $region===null) {
        return '';
    }
    if ($office!==null) {
        $scope = 'r.office_id=?';
        $args[] = $office;
    } else {
        $scope = '(o.id=? OR o.region_id=?)';
        array_push($args,$region,$region);
    }
    if (can_access('procurement','approve')) {
        $scope .= " OR r.approver_id=? OR EXISTS (
            SELECT 1 FROM procurement_delegations d WHERE d.delegator_id=r.approver_id
            AND d.delegatee_id=? AND d.status='approved' AND d.start_date<=CURDATE() AND d.end_date>=CURDATE())";
        array_push($args,(int)user()['id'],(int)user()['id']);
    }
    if (can_access('procurement','create')) {
        $scope .= " OR (r.status='approved' AND (r.created_by=? OR u.office_id=?))";
        array_push($args,(int)user()['id'],(int)user()['office_id']);
    }
    return ' AND ('.$scope.')';
}
