<?php
declare(strict_types=1);

function party_statuses(): array
{
    return ['draft'=>'Draft','submitted'=>'Submitted','verified'=>'Verified','approved'=>'Approved',
        'active'=>'Active','rejected'=>'Rejected','suspended'=>'Suspended'];
}

function party_status(array $party): string
{
    return $party['onboarding_status'] ?? (!empty($party['active']) ? 'active' : 'draft');
}

function party_is_visible(PDO $pdo, array $party, bool $write = false): bool
{
    [$office,$region]=scope();
    if ($office===null && $region===null) { return true; }
    if ($party['office_id']===null) { return !$write; }
    if ($office!==null) { return (int)$party['office_id']===$office; }
    $query=$pdo->prepare('SELECT id FROM offices WHERE id=? AND (id=? OR region_id=?)');
    $query->execute([(int)$party['office_id'],$region,$region]);
    return (bool)$query->fetchColumn();
}

function party_change_value(string $kind, string $field, mixed $value): ?string
{
    if ($value===null || $value==='') { return null; }
    if ($kind==='vendors' && $field==='bank_account') {
        return '•••• '.substr((string)$value,-4);
    }
    if ($field==='credit_limit') { return number_format((float)$value,2,'.',''); }
    return (string)$value;
}

function party_log(PDO $pdo, string $kind, int $id, ?int $officeId, string $action, array $changes = [], string $comment = ''): void
{
    $pdo->prepare('INSERT INTO party_history(kind,record_id,office_id,actor_id,action,changes_json,comment) VALUES(?,?,?,?,?,?,?)')
        ->execute([$kind,$id,$officeId,user()['id']??null,$action,json_encode($changes,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),
            $comment==='' ? null : $comment]);
    audit($pdo,'party_'.$action,$kind,$id,['office_id'=>$officeId,'fields'=>array_keys($changes)]);
}

function party_master_changes(string $kind, array $old, array $submitted): array
{
    $changes=[];
    foreach ($submitted as $field=>$value) {
        $before=$old[$field] ?? null;
        if ($field==='credit_limit') {
            $changed=party_change_value($kind,$field,$before)!==party_change_value($kind,$field,$value);
        } else {
            $changed=(string)$before!==(string)$value;
        }
        if ($changed) {
            $changes[$field]=['old'=>party_change_value($kind,$field,$before),'new'=>party_change_value($kind,$field,$value)];
        }
    }
    return $changes;
}

function party_prepare_master_save(PDO $pdo, string $kind, ?array $old, array $submitted): array
{
    unset($submitted['active']);
    if ($kind==='customers') { unset($submitted['credit_limit'],$submitted['credit_days'],$submitted['risk_category']); }
    if ($old && !party_is_visible($pdo,$old,true)) { throw new DomainException('This record is outside your editable office scope.'); }
    [$office,$region]=scope();
    if ($office!==null || $region!==null) {
        $submitted['office_id']=$old ? $old['office_id'] : (int)user()['office_id'];
    }
    if (!$old && $submitted['office_id']===null) { $submitted['office_id']=(int)user()['office_id']; }
    if ($submitted['office_id']!==null) {
        $selectedOffice=filter_var($submitted['office_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$selectedOffice) { throw new DomainException('Choose a valid active office for this record.'); }
        $submitted['office_id']=$selectedOffice;
        $officeCheck=$pdo->prepare('SELECT id FROM offices WHERE id=? AND is_active=1');
        $officeCheck->execute([$submitted['office_id']]);
        if (!$officeCheck->fetchColumn()) { throw new DomainException('Choose an active office for this record.'); }
    }
    if ($kind==='vendors' && (int)($old['blacklisted'] ?? 0)!==(int)($submitted['blacklisted'] ?? 0)
        && !can_access('vendors','approve')) {
        throw new DomainException('Vendor approval permission is required to change the blacklist status.');
    }
    $changes=party_master_changes($kind,$old ?? [],$submitted);
    $state=$old ? party_status($old) : 'draft';
    $sensitive = $kind==='vendors'
        ? ['name','gstin','pan','bank_account','ifsc','office_id','blacklisted']
        : ['name','customer_type','gstin','pan','office_id'];
    $mustResubmit = !$old || ($changes && in_array($state,['draft','submitted','verified','approved','rejected'],true))
        || ($state==='active' && array_intersect(array_keys($changes),$sensitive))
        || ($state==='suspended' && $kind==='vendors' && isset($changes['blacklisted']));
    if ($mustResubmit) {
        $submitted['active']=0;
        $submitted['onboarding_status']='draft';
        $submitted['onboarding_maker_id']=(int)user()['id'];
        $submitted['onboarding_verified_by']=null;
        $submitted['onboarding_approved_by']=null;
        $submitted['onboarding_changed_at']=date('Y-m-d H:i:s');
    }
    if ($mustResubmit && $state!=='draft') {
        $changes['onboarding_status']=['old'=>$state,'new'=>'draft'];
    }
    return [$submitted,$changes];
}

function party_validate_submission(string $kind,array $party): void
{
    if (empty($party['office_id'])) { throw new DomainException('Assign the record to an office before submitting for approval.'); }
    if (!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',strtoupper(trim((string)($party['pan'] ?? ''))))) {
        throw new DomainException('A valid PAN is required before submission.');
    }
    $gstin=strtoupper(trim((string)($party['gstin'] ?? '')));
    if ($gstin!=='' && (!preg_match('/\A[0-9]{2}([A-Z]{5}[0-9]{4}[A-Z])[A-Z0-9]Z[A-Z0-9]\z/',$gstin,$matches)
        || $matches[1]!==strtoupper(trim((string)$party['pan'])))) {
        throw new DomainException('GSTIN must be valid and match the PAN on the record.');
    }
    if ($kind==='customers') {
        if ($party['customer_type']!=='Retail' && $gstin==='') {
            throw new DomainException('Enter the GSTIN for this non-retail customer.');
        }
        if ($party['customer_type']==='Retail' && !preg_match('/\A[6-9][0-9]{9}\z/',(string)$party['phone'])) {
            throw new DomainException('Enter a valid ten-digit mobile number for this retail customer.');
        }
    } else {
        if (!empty($party['blacklisted'])) { throw new DomainException('Clear the vendor blacklist before submitting for approval.'); }
        if (!preg_match('/\A[A-Z]{4}0[A-Z0-9]{6}\z/',strtoupper(trim((string)($party['ifsc'] ?? ''))))
            || !preg_match('/\A[0-9]{9,18}\z/',(string)($party['bank_account'] ?? ''))) {
            throw new DomainException('A valid IFSC and bank account number are required before submission.');
        }
    }
}

function party_transition_options(string $kind, array $party): array
{
    $state=party_status($party);
    $userId=(int)user()['id'];
    $maker=(int)($party['onboarding_maker_id'] ?? 0);
    $verifier=(int)($party['onboarding_verified_by'] ?? 0);
    $approver=(int)($party['onboarding_approved_by'] ?? 0);
    $canEdit=can_access($kind,'edit') || can_access($kind,'create');
    $canApprove=can_access($kind,'approve');
    return match ($state) {
        'draft','rejected','suspended'=>$canEdit && (!$maker || $maker===$userId || $state==='suspended') ? ['submit'=>'Submit for verification'] : [],
        'submitted'=>$canApprove && $maker!==$userId ? ['verify'=>'Verify details','reject'=>'Return to maker'] : [],
        'verified'=>$canApprove && $maker!==$userId && $verifier!==$userId ? ['approve'=>'Approve','reject'=>'Return to maker'] : [],
        'approved'=>$canApprove && ($approver===$userId || can('ADMIN')) ? ['activate'=>'Activate'] : [],
        'active'=>$canApprove ? ['suspend'=>'Suspend'] : [],
    };
}

function transition_party(PDO $pdo, string $kind, int $id, string $action, string $comment): void
{
    if (!in_array($kind,['customers','vendors'],true) || mb_strlen($comment)>500
        || (in_array($action,['verify','reject','suspend'],true) && trim($comment)==='')) {
        throw new DomainException('Provide verification findings or a reason when verifying, returning, or suspending a record.');
    }
    $pdo->beginTransaction();
    try {
        $query=$pdo->prepare("SELECT * FROM $kind WHERE id=? FOR UPDATE");
        $query->execute([$id]);
        $party=$query->fetch();
        if (!$party || !party_is_visible($pdo,$party,true) || !isset(party_transition_options($kind,$party)[$action])) {
            throw new DomainException('This action is unavailable for the current status, reviewer, or office scope.');
        }
        $state=party_status($party);
        if ($state==='submitted' || $state==='verified') {
            workflow_check_approval_role($pdo,($kind==='customers' ? 'customer_' : 'vendor_').($state==='submitted' ? 'verification' : 'approval'));
        }
        if (in_array($action,['submit','verify','approve','activate'],true)) { party_validate_submission($kind,$party); }
        $next=match ($action) {
            'submit'=>'submitted','verify'=>'verified','approve'=>'approved','activate'=>'active','reject'=>'rejected','suspend'=>'suspended'
        };
        $maker=$party['onboarding_maker_id'];
        $verified=$party['onboarding_verified_by'];
        $approved=$party['onboarding_approved_by'];
        if ($action==='submit') {
            $maker=(int)user()['id'];
            $verified=$approved=null;
        } elseif ($action==='verify') {
            $verified=(int)user()['id'];
        } elseif ($action==='approve') {
            $approved=(int)user()['id'];
        }
        $pdo->prepare("UPDATE $kind SET onboarding_status=?,active=?,onboarding_maker_id=?,onboarding_verified_by=?,
                       onboarding_approved_by=?,onboarding_changed_at=NOW() WHERE id=?")
            ->execute([$next,(int)($next==='active'),$maker,$verified,$approved,$id]);
        party_log($pdo,$kind,$id,$party['office_id']===null ? null : (int)$party['office_id'],$next,
            ['onboarding_status'=>['old'=>$state,'new'=>$next]],trim($comment));
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function handle_party_onboarding(PDO $pdo,string $path,string $method): void
{
    if ($path!=='party-onboarding') { return; }
    $kind=$_GET['kind'] ?? '';
    if (!in_array($kind,['customers','vendors'],true)) { http_response_code(404); exit; }
    require_access($kind);
    $base='party-onboarding?kind='.$kind;
    $id=filter_var($_GET['id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? '';
        $comment=$_POST['comment'] ?? '';
        try {
            if (!is_string($action) || !is_string($comment)) { throw new DomainException('Choose a valid approval action.'); }
            transition_party($pdo,$kind,$id,$action,$comment);
            flash('Onboarding status updated.');
        } catch (DomainException $error) {
            flash($error->getMessage(),'error');
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('Unable to update onboarding. Try again.','error');
        }
        go($base.'&id='.$id);
    }
    if ($method!=='GET') { http_response_code(405); exit; }
    $code=$kind==='customers' ? 'customer_code' : 'vendor_code';
    if ($id) {
        $query=$pdo->prepare("SELECT p.*,o.name AS office_name FROM $kind p LEFT JOIN offices o ON o.id=p.office_id WHERE p.id=?");
        $query->execute([$id]);
        $party=$query->fetch();
        if (!$party || !party_is_visible($pdo,$party)) { http_response_code(404); exit('Record not found in your office scope.'); }
        $arg=[$kind,$id];
        $historySql='SELECT h.*,u.name AS actor FROM party_history h LEFT JOIN users u ON u.id=h.actor_id
                     LEFT JOIN offices o ON o.id=h.office_id WHERE h.kind=? AND h.record_id=?';
        $historySql.=workflow_scope_filter('h.office_id','o.region_id',$arg);
        $query=$pdo->prepare($historySql.' ORDER BY h.id DESC LIMIT 100');
        $query->execute($arg);
        render_party_detail($party,$query->fetchAll(),$kind,$code,$base,party_is_visible($pdo,$party,true));
        exit;
    }

    $status=$_GET['status'] ?? '';
    $state=$_GET['state'] ?? '';
    $q=$_GET['q'] ?? '';
    if (!is_string($q) || !is_string($state) || !is_string($status) || ($status!=='' && !isset(party_statuses()[$status]))) { go($base); }
    $q=mb_substr(trim($q),0,120);
    $state=mb_substr(trim($state),0,100);
    $args=[];
    $sql="SELECT p.id,p.$code AS code,p.name,p.gstin,p.state_name,p.active,p.onboarding_status,o.name AS office_name
          FROM $kind p LEFT JOIN offices o ON o.id=p.office_id WHERE 1=1";
    $restriction=workflow_scope_filter('p.office_id','o.region_id',$args);
    if ($restriction!=='') { $sql.=' AND (p.office_id IS NULL OR '.substr($restriction,5).')'; }
    if ($status!=='') { $sql.=" AND COALESCE(p.onboarding_status,IF(p.active=1,'active','draft'))=?"; $args[]=$status; }
    if ($state!=='') { $sql.=' AND p.state_name=?'; $args[]=$state; }
    if ($q!=='') {
        $sql.=" AND (p.name LIKE ? OR p.$code LIKE ? OR p.gstin LIKE ? OR CAST(p.id AS CHAR)=?)";
        array_push($args,'%'.$q.'%','%'.$q.'%','%'.$q.'%',$q);
    }
    $count=$pdo->prepare('SELECT COUNT(*) FROM ('.$sql.') parties');
    $count->execute($args);
    $lastPage=max(1,(int)ceil((int)$count->fetchColumn()/50));
    $page=min($lastPage,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare($sql.' ORDER BY p.name,p.id LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_party_register($query->fetchAll(),$kind,$base,$q,$state,$status,$page,$lastPage);
    exit;
}

function render_party_register(array $rows,string $kind,string $base,string $q,string $state,string $status,int $page,int $lastPage): void
{
    $labels=party_statuses();
    $filters=['kind'=>$kind,'q'=>$q,'state'=>$state,'status'=>$status];
    layout($kind==='customers' ? 'Customer onboarding' : 'Vendor onboarding',function () use ($rows,$kind,$base,$q,$state,$status,$page,$lastPage,$labels,$filters) {
        ?><div class="procurement-shortcuts"><a href="<?=e(url($kind))?>">Master records</a>
            <?php if ($kind==='vendors'): ?><a href="<?=e(url('vendor-compliance'))?>">Compliance register</a><?php if(can_access('procurement')): ?><a href="<?=e(url('vendor-performance'))?>">Vendor performance</a><?php endif; ?><?php endif; ?></div>
        <div class="card formcard">
            <form method="get" action="<?=e(url('party-onboarding'))?>">
                <input type="hidden" name="kind" value="<?=e($kind)?>">
                <label>Name, ID, code or GSTIN<input type="search" name="q" maxlength="120" value="<?=e($q)?>"></label>
                <label>State<input name="state" maxlength="100" value="<?=e($state)?>"></label>
                <label>Status<select name="status"><option value="">All statuses</option>
                    <?php foreach ($labels as $key=>$label): ?><option value="<?=e($key)?>" <?=$key===$status ? 'selected' : ''?>><?=e($label)?></option><?php endforeach; ?>
                </select></label>
                <div class="actions"><button class="btn">Search</button></div>
            </form>
        </div>
        <div class="card"><div class="section"><h3>Onboarding register</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>CODE</th><th>NAME</th><th>GSTIN</th><th>STATE</th><th>OFFICE</th><th>STATUS</th></tr></thead>
                <tbody><?php if (!$rows): ?><tr><td colspan="6">No matching records in your office scope.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $row): ?><tr>
                        <td><a href="<?=e(url($base.'&id='.$row['id']))?>"><?=e($row['code'])?></a></td>
                        <td><?=e($row['name'])?></td><td><?=e($row['gstin'] ?? '—')?></td><td><?=e($row['state_name'] ?? '—')?></td>
                        <td><?=e($row['office_name'] ?? 'Shared')?></td><td><?=e($labels[party_status($row)])?></td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Onboarding pages">
                <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('party-onboarding?'.http_build_query($filters+['page'=>$page-1])))?>">Previous</a><?php endif; ?>
                <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url('party-onboarding?'.http_build_query($filters+['page'=>$page+1])))?>">Next</a><?php endif; ?>
            </nav><?php endif; ?>
        </div><?php
    });
}

function render_party_detail(array $party,array $history,string $kind,string $code,string $base,bool $canWrite): void
{
    $options=$canWrite ? party_transition_options($kind,$party) : [];
    $labels=party_statuses();
    layout('Onboarding and change history',function () use ($party,$history,$kind,$code,$base,$canWrite,$options,$labels) {
        ?><div class="procurement-shortcuts">
            <?php if ($kind==='vendors'): ?><a href="<?=e(url('vendor-documents?vendor_id='.$party['id']))?>">Compliance documents</a><?php endif; ?>
            <?php if ($kind==='customers' && $canWrite && $party['active'] && can_request_credit_limit()): ?>
                <a href="<?=e(url('credit-limit-new?customer_id='.$party['id']))?>">Request credit terms</a>
            <?php endif; ?>
            <?php if ($kind==='customers' && $canWrite && can_access('finance')): ?><a href="<?=e(url('credit-profile?customer_id='.$party['id']))?>">Credit profile</a><?php endif; ?>
            <?php if ($canWrite && can_access($kind,'edit')): ?><a href="<?=e(url($kind.'?edit='.$party['id']))?>">Edit master record</a><?php endif; ?>
        </div>
        <div class="hero">
            <h2><?=e($party['name'])?></h2>
            <p><?=e($party[$code])?> · <?=e($party['office_name'] ?? 'Shared office scope')?> · <?=e($labels[party_status($party)])?></p>
        </div>
        <div class="card"><div class="section"><h3>Details for review</h3></div>
            <p>PAN <?=e($party['pan'] ?? '—')?> · GSTIN <?=e($party['gstin'] ?? '—')?> · State <?=e($party['state_name'] ?? '—')?></p>
            <?php if ($kind==='vendors'): ?>
                <p>Bank account <?=e(party_change_value($kind,'bank_account',$party['bank_account']) ?? '—')?> · IFSC <?=e($party['ifsc'] ?? '—')?> · Bank verification <?=e($party['bank_verification_status'] ?? 'Not recorded')?></p>
                <?php if (!empty($party['blacklisted'])): ?><p class="notice error">This vendor is blacklisted.</p><?php endif; ?>
            <?php else: ?><p><?=e($party['customer_type'])?> · Credit limit ₹<?=number_format((float)$party['credit_limit'],2)?> · <?=e($party['credit_days'])?> credit days</p><?php endif; ?>
        </div>
        <?php if ($options): ?>
            <div class="card formcard"><div class="section"><h3>Onboarding decision</h3></div>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <label class="wide">Verification findings or reason<textarea name="comment" maxlength="500"></textarea></label>
                    <div class="actions wide">
                        <?php foreach ($options as $action=>$label): ?><button class="btn" name="action" value="<?=e($action)?>"><?=e($label)?></button><?php endforeach; ?>
                    </div>
                </form>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Change and approval history</h3></div>
            <div class="scroll"><table><thead><tr><th>DATE</th><th>USER</th><th>ACTION</th><th>CHANGES</th><th>COMMENT</th></tr></thead>
                <tbody><?php if (!$history): ?><tr><td colspan="5">No history recorded since onboarding tracking was enabled.</td></tr><?php endif; ?>
                    <?php foreach ($history as $event): ?>
                        <?php $changes=json_decode($event['changes_json'],true) ?: []; ?>
                        <tr><td><?=e($event['created_at'])?></td><td><?=e($event['actor'] ?? 'System')?></td>
                            <td><?=e($labels[$event['action']] ?? ucfirst($event['action']))?></td>
                            <td><?php foreach ($changes as $field=>$change): ?>
                                <div><?=e(ucfirst(str_replace('_',' ',$field)))?> <?=e($change['old'] ?? '—')?> → <?=e($change['new'] ?? '—')?></div>
                            <?php endforeach; ?></td><td><?=e($event['comment'] ?? '—')?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </div><?php
    }, [$base, 'Onboarding register']);
}
