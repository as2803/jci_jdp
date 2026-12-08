<?php
declare(strict_types=1);

function requisition_form_text(array $input, string $field): string
{
    return is_string($input[$field] ?? null) ? trim($input[$field]) : '';
}

function requisition_validate_lines(array $input, array $products): array
{
    $fields = ['product_id','quantity','estimated_amount'];
    $lines = [];
    $sum = 0.0;
    $count = is_array($input['product_id'] ?? null) ? count($input['product_id']) : 0;
    foreach ($fields as $field) {
        if ($count<1 || $count>50 || !is_array($input[$field] ?? null) || !array_is_list($input[$field]) || count($input[$field])!==$count) {
            throw new DomainException('Add between 1 and 50 product lines, with a quantity and unit estimate on each line.');
        }
    }
    foreach ($input['product_id'] as $index=>$rawProduct) {
        $number = $index+1;
        $product = filter_var($rawProduct,FILTER_VALIDATE_INT);
        $quantity = $input['quantity'][$index];
        $rate = $input['estimated_amount'][$index];
        if (!$product || !isset($products[$product])) {
            throw new DomainException('Select an active product on line '.$number.'.');
        }
        if (!is_numeric($quantity) || (float)$quantity<1 || floor((float)$quantity)!==(float)$quantity || (float)$quantity>99999999999) {
            throw new DomainException('Enter a valid whole-number quantity on line '.$number.'.');
        }
        if (!is_numeric($rate) || (float)$rate<0 || (float)$rate*$quantity>999999999999.99) {
            throw new DomainException('Enter a valid unit estimate on line '.$number.'.');
        }
        $rate = round((float)$rate,2);
        $amount = round((float)$quantity*$rate,2);
        $sum += $amount;
        $lines[] = ['product'=>$product,'quantity'=>(int)$quantity,'rate'=>$rate,'amount'=>$amount];
    }
    if (round($sum,2)>999999999999.99) {
        throw new DomainException('The total estimate exceeds the amount supported by a requisition.');
    }
    return [$lines,$sum];
}

function requisition_route_revision(array $request): string
{
    return hash('sha256',json_encode(array_intersect_key($request,array_flip([
        'id','status','updated_at','approval_level','approver_id','head_approver_id','regional_approver_id','previous_approval_rank',
    ])),JSON_THROW_ON_ERROR));
}

function requisition_form(PDO $pdo, bool $edit, string $method): never
{
    require_access('procurement','view');
    require_access('procurement',$edit ? 'approve' : 'create');
    $context = requisition_approval_context($pdo);
    $viewer = $context['people'][(int)user()['id']];
    $maker = $viewer;
    $request = null;
    $lockedQuery = null;
    $minRank = 0;
    if ($edit) {
        if (!requisition_global_authorities($viewer)) {
            http_response_code(403);
            exit('Head Office or administrator access is required to change an approval route.');
        }
        $id = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT);
        $lockedQuery = $pdo->prepare("SELECT * FROM requisitions WHERE id=? AND status='pending' FOR UPDATE");
        $query = $pdo->prepare("SELECT * FROM requisitions WHERE id=? AND status='pending'");
        $query->execute([$id]);
        $request = $query->fetch();
        if (!$request) {
            http_response_code(404);
            exit('Pending requisition not found.');
        }
        $maker = $context['people'][(int)$request['created_by']];
        $offices = array_intersect_key($context['offices'],[(int)$request['office_id']=>true]);
        $minRank = (int)$request['previous_approval_rank'];
    } else {
        $offices = requisition_request_offices($context,$maker);
    }

    $products = $edit ? [] : array_column($pdo->query('SELECT id,sku,name FROM products WHERE active=1 ORDER BY name')->fetchAll(),null,'id');
    $officeId = $edit ? (int)$request['office_id'] : (int)filter_var($_POST['office_id'] ?? null,FILTER_VALIDATE_INT);
    if (!$officeId && count($offices)===1) {
        $officeId = (int)array_key_first($offices);
    }
    $title = requisition_form_text($_POST,'title');
    $description = requisition_form_text($_POST,'description');
    $requiredDate = requisition_form_text($_POST,'required_date');
    $approvalOfficeId = (int)filter_var($_POST['approval_office_id'] ?? null,FILTER_VALIDATE_INT);
    $approverId = (int)filter_var($_POST['approver_id'] ?? null,FILTER_VALIDATE_INT);
    $currentApprover = $edit ? ($context['people'][(int)$request['approver_id']] ?? null) : null;
    if ($currentApprover && $method!=='POST') {
        $approvalOfficeId = (int)$currentApprover['office_id'];
        $approverId = (int)$currentApprover['id'];
    }
    $groups = [];
    foreach ($offices as $office) {
        $officeGroups = requisition_authority_groups($context,$maker,(int)$office['id'],$minRank);
        if ($edit && $minRank && (int)$request['approval_level']===1) {
            // A previous regional approval is already on file.
            unset($officeGroups[2]);
        }
        $groups[(int)$office['id']] = $edit ? $officeGroups : requisition_preferred_authorities($officeGroups);
    }

    if ($method==='POST') {
        verify_csrf();
        try {
            if (!isset($offices[$officeId])) {
                throw new DomainException('Select an active requesting office in your assigned scope.');
            }
            if (!$edit && !$maker['rank']) {
                throw new DomainException('Your user account needs an active designation in the approval hierarchy. Ask an administrator to update User management.');
            }
            $stage = requisition_select_authority($groups[$officeId],$approvalOfficeId,$approverId);
            $regionalApprover = $stage===2 ? $approverId : null;
            $headApprover = $stage===1 ? $approverId : null;
            if (!$edit) {
                if (mb_strlen($title)<4 || mb_strlen($title)>180) {
                    throw new DomainException('Enter a request title between 4 and 180 characters.');
                }
                if (mb_strlen($description)>2000) {
                    throw new DomainException('Keep the business justification to 2,000 characters.');
                }
                if (!valid_iso_date($requiredDate) || $requiredDate<date('Y-m-d')) {
                    throw new DomainException('Select a required-by date of today or later.');
                }
                [$lines,$sum] = requisition_validate_lines($_POST,$products);
            }
            $pdo->beginTransaction();
            if ($edit) {
                $lockedQuery->execute([$request['id']]);
                $locked = $lockedQuery->fetch();
                $revision = requisition_form_text($_POST,'revision');
                if (!$locked || !hash_equals(requisition_route_revision($locked),$revision)) {
                    throw new DomainException('The requisition changed while you were editing. Reopen it and review the current route.');
                }
                $id = (int)$request['id'];
                $pdo->prepare('UPDATE requisitions SET approver_id=?,approval_level=?,regional_approver_id=?,head_approver_id=? WHERE id=?')
                    ->execute([$approverId,$stage,$regionalApprover,$headApprover,$id]);
            } else {
                $first = $lines[0];
                $query = $pdo->prepare("INSERT INTO requisitions(office_id,created_by,department_id,approver_id,approval_level,
                    regional_approver_id,head_approver_id,product_id,title,description,quantity,required_date,estimated_amount,status)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')");
                $query->execute([$officeId,$maker['id'],user()['department_id'] ?? null,$approverId,$stage,$regionalApprover,
                    $headApprover,$first['product'],$title,$description ?: null,$first['quantity'],$requiredDate,$sum]);
                $id = (int)$pdo->lastInsertId();
                $insert = $pdo->prepare('INSERT INTO requisition_items(requisition_id,product_id,line_number,quantity,estimated_amount,unit_rate)
                    VALUES(?,?,?,?,?,?)');
                foreach ($lines as $position=>$line) {
                    $insert->execute([$id,$line['product'],$position+1,$line['quantity'],$line['amount'],$line['rate']]);
                }
            }
            $notice = 'Sent to '.requisition_approver_label($context['people'][$approverId]).' for '.requisition_stage($stage).' approval.';
            $pdo->prepare('INSERT INTO requisition_events(requisition_id,user_id,event,comment) VALUES(?,?,?,?)')
                ->execute([$id,$viewer['id'],$edit ? 'reassigned' : 'submitted',$notice]);
            audit($pdo,$edit ? 'reassign_approval' : 'submit','requisition',$id,['office_id'=>$officeId,'approval_level'=>$stage,
                'approver_ids'=>[$stage=>$approverId],'approval_office_id'=>$approvalOfficeId]);
            $pdo->commit();
            flash($notice);
            go('requisitions');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (!$error instanceof DomainException) {
                error_log($error->getMessage());
            }
            http_response_code(422);
            flash($error instanceof DomainException ? $error->getMessage() : 'The requisition could not be saved.','error');
        }
    }

    $sections = [];
    foreach ($groups as $key=>$officeGroups) {
        $sections[$key] = [];
        foreach ($officeGroups as $level=>$group) {
            $sections[$key][] = ['id'=>$group['id'],'level'=>$level,'name'=>$group['office'],'code'=>$group['code'],
                'people'=>array_values(array_map(static fn(array $person): array => [
                    'id'=>(int)$person['id'],'label'=>requisition_approver_label($person),
                    'role'=>$person['role_name'],'email'=>$person['email'],
                ],$group['people']))];
        }
    }
    $directory = [];
    if (requisition_global_authorities($viewer)) {
        foreach ([3,2,1] as $level) {
            foreach ($context['people'] as $person) {
                $office = $context['offices'][(int)$person['office_id']] ?? null;
                if ($office && office_level($office['type'])===$level &&
                    requisition_eligible_person($context,$maker,$person,$level,(int)$office['id'],0)) {
                    $directory[$level][] = $office['name'].' · '.requisition_approver_label($person);
                }
            }
        }
    }
    $postedLines = [];
    foreach (array_slice(is_array($_POST['product_id'] ?? null) ? $_POST['product_id'] : [],0,50) as $key=>$product) {
        $postedLines[] = [is_scalar($product) ? (string)$product : '',
            is_scalar($_POST['quantity'][$key] ?? null) ? (string)$_POST['quantity'][$key] : '',
            is_scalar($_POST['estimated_amount'][$key] ?? null) ? (string)$_POST['estimated_amount'][$key] : ''];
    }
    $reportingLines = [];
    foreach ($offices as $office) {
        $reportingLines[$office['id']] = array_values(array_column(requisition_chain($context['offices'],(int)$office['id']),'name'));
    }
    $data = ['reportingLines'=>$reportingLines,'routes'=>$sections,'approvalOffice'=>$approvalOfficeId,'approver'=>$approverId,'products'=>array_values(array_map(static fn(array $p): array =>
        ['id'=>$p['id'],'label'=>$p['sku'].' · '.$p['name']],$products)), 'items'=>$postedLines];
    $pageTitle = $edit ? 'Change approval route' : 'New requisition';
    layout($pageTitle,function () use ($edit,$offices,$officeId,$title,$description,$requiredDate,$request,$currentApprover,$directory,$data,$pageTitle) {
        ?>
        <div class="card requisition-form-card">
            <div class="requisition-intro">
                <h3><?=e($edit ? $pageTitle : 'Purchase requisition')?></h3>
                <?php if ($edit): ?>
                    <p><?=e($request['title'])?></p>
                    <p>Choose a higher office on the reporting line and an eligible official from that office.</p>
                    <?php if ($currentApprover): ?>
                        <p>Current approver: <?=e(requisition_approver_label($currentApprover).' · '.$currentApprover['office_name'])?></p>
                    <?php endif; ?>
                <?php else: ?>
                    <p>For a DPC request, select an eligible Regional Manager at its reporting RO. If none is available, select a Deputy Manager or above at Head Office.</p>
                <?php endif; ?>
            </div>
            <?php if (!$offices): ?><p class="notice error">No active requesting office is available in your scope.</p><?php endif; ?>
            <form method="post" id="requisition-form">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <?php if ($edit): ?><input type="hidden" name="revision" value="<?=e(requisition_route_revision($request))?>"><?php endif; ?>
                <div class="requisition-fields">
                    <label>Requesting office
                        <select id="requisition-office" name="office_id" required>
                            <option value="">Select an office</option>
                            <?php foreach ($offices as $office): ?>
                                <option value="<?=(int)$office['id']?>" <?=((int)$office['id']===$officeId?' selected':'')?>><?=e($office['code'].' · '.$office['name'])?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if (!$edit): ?>
                        <label>Required by<input type="date" name="required_date" min="<?=date('Y-m-d')?>" value="<?=e($requiredDate)?>" required></label>
                        <label class="requisition-title-field">Request title<input name="title" required minlength="4" maxlength="180" value="<?=e($title)?>"></label>
                        <label class="requisition-justification">Business justification<textarea name="description" maxlength="2000"><?=e($description)?></textarea></label>
                    <?php endif; ?>
                    <fieldset class="requisition-items" id="requisition-authorities">
                        <legend>Approving authorities</legend>
                        <p id="requisition-route-note" aria-live="polite">Select the requesting office to see its approving authorities.</p>
                        <label>Approving office
                            <select id="requisition-approval-office" name="approval_office_id" required disabled>
                                <option value="">Select an approving office</option>
                            </select>
                        </label>
                        <label>Approving authority
                            <select id="requisition-approver" name="approver_id" required disabled>
                                <option value="">Select an approving authority</option>
                            </select>
                        </label>
                        <p id="requisition-approver-details" aria-live="polite" hidden></p>
                        <?php if ($edit): ?><div id="requisition-higher-offices"></div><?php endif; ?>
                        <?php if ($directory): ?>
                            <details>
                                <summary>All approving authorities</summary>
                                <?php foreach ($directory as $level=>$people): ?>
                                    <strong><?=e(requisition_stage($level))?></strong>
                                    <ul><?php foreach ($people as $label): ?><li><?=e($label)?></li><?php endforeach; ?></ul>
                                <?php endforeach; ?>
                            </details>
                        <?php endif; ?>
                    </fieldset>
                    <?php if (!$edit): ?>
                        <div class="requisition-items">
                            <div class="requisition-add"><button class="btn" type="button" id="add-requisition-item">＋ Add product</button></div>
                            <div class="scroll"><table class="requisition-item-table">
                                <thead><tr><th>SL</th><th>Product</th><th>Quantity</th><th>Unit estimate (₹)</th><th>Line estimate (₹)</th><th></th></tr></thead>
                                <tbody id="requisition-items"></tbody>
                                <tfoot><tr><th colspan="4">Total estimate</th><th colspan="2" id="requisition-total">₹ 0.00</th></tr></tfoot>
                            </table></div>
                        </div>
                    <?php endif; ?>
                    <div class="requisition-actions">
                        <a href="<?=e(url('requisitions'))?>">Cancel</a>
                        <button id="submit-requisition" class="btn" type="submit" disabled><?=$edit ? 'Save approval route' : 'Submit for approval →'?></button>
                    </div>
                </div>
            </form>
        </div>
        <script type="application/json" id="requisition-data"><?=json_encode($data,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)?></script>
        <script src="<?=e(url('assets/requisition-form.js?v=regional-fallback'))?>" defer></script>
        <?php
    },['requisitions','Procurement']);
    exit;
}
