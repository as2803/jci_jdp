<?php
declare(strict_types=1);

function enterprise_setting(PDO $pdo, string $key, string $default = ''): string
{
    $query = $pdo->prepare('SELECT setting_value FROM enterprise_settings WHERE setting_key=?');
    $query->execute([$key]);
    $value = $query->fetchColumn();
    return $value === false ? $default : $value;
}

function set_enterprise_setting(PDO $pdo, string $key, string $value): void
{
    $pdo->prepare('INSERT INTO enterprise_settings(setting_key,setting_value) VALUES(?,?)
                   ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key,$value]);
}

function save_workflow_rule(PDO $pdo, array $input): void
{
    $kind = $input['kind'] ?? '';
    $sources = workflow_sources();
    $sla = filter_var($input['sla_hours'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>8760]]);
    $interval = filter_var($input['interval_hours'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>8760]]);
    if (!is_string($kind) || !isset($sources[$kind]) || !$sla || !$interval) {
        throw new DomainException('Choose a valid workflow and enter the SLA and escalation interval in hours.');
    }
    $roleIds = $pdo->query('SELECT id FROM roles')->fetchAll(PDO::FETCH_COLUMN);
    $columns = ['required_role_id','level_1_role','level_2_role','level_3_role','level_4_role'];
    $selected = [];
    foreach ($columns as $column) {
        $raw = $input[$column] ?? '';
        $role = $raw === '' ? null : filter_var($raw,FILTER_VALIDATE_INT);
        if ($role !== null && (!$role || !in_array($role,array_map('intval',$roleIds),true))) {
            throw new DomainException('Choose an existing role for each selected rule.');
        }
        $selected[] = $role;
    }
    if ($selected[0]) {
        $check = $pdo->prepare("SELECT r.id FROM roles r LEFT JOIN role_permissions p ON p.role_id=r.id AND p.module_code=?
                                WHERE r.id=? AND (r.code='ADMIN' OR (p.can_view=1 AND p.can_approve=1))");
        $check->execute([$sources[$kind][1],$selected[0]]);
        if (!$check->fetchColumn()) {
            throw new DomainException('The approval role requires view and approve access to this module.');
        }
        $eligibleRoles = match ($kind) {
            'pr_region'=>['RO_MANAGER','APPROVER'],
            'pr_head'=>['HO_MANAGER','ADMIN','APPROVER'],
            'delegation'=>['ADMIN','HO_MANAGER','RO_MANAGER','PROCUREMENT_HEAD','DIRECTOR'],
            default=>null
        };
        if ($eligibleRoles !== null) {
            $roleCode = $pdo->prepare('SELECT code FROM roles WHERE id=?');
            $roleCode->execute([$selected[0]]);
            if (!in_array($roleCode->fetchColumn(),$eligibleRoles,true)) {
                throw new DomainException('This role cannot approve the selected workflow stage.');
            }
        }
        $source = $sources[$kind][3];
        $assigned = $pdo->prepare("SELECT 1 FROM ($source) q JOIN users u ON u.id=q.approver_id WHERE u.role_id<>? LIMIT 1");
        $assigned->execute([$selected[0]]);
        if ($assigned->fetchColumn()) {
            throw new DomainException('Pending assignments use another role. Resolve those approvals before changing the required role.');
        }
    }
    $notify = isset($input['notify_enabled']);
    if ($notify && !array_filter(array_slice($selected,1))) {
        throw new DomainException('Select at least one escalation recipient role.');
    }
    $pdo->beginTransaction();
    try {
        $before = $pdo->prepare('SELECT sla_hours FROM workflow_rules WHERE kind=? FOR UPDATE');
        $before->execute([$kind]);
        $priorSla = (int)($before->fetchColumn() ?: 24);
        $baseline = $pdo->prepare('SELECT id FROM workflow_rule_versions WHERE kind=? LIMIT 1');
        $baseline->execute([$kind]);
        if (!$baseline->fetchColumn()) {
            $pdo->prepare("INSERT INTO workflow_rule_versions(kind,sla_hours,effective_at) VALUES(?,?,'1000-01-01')")
                ->execute([$kind,$priorSla]);
        }
        if ($priorSla !== $sla) {
            $pdo->prepare('INSERT INTO workflow_rule_versions(kind,sla_hours,effective_at) VALUES(?,?,NOW(6))')
                ->execute([$kind,$sla]);
        }
        $pdo->prepare('INSERT INTO workflow_rules(kind,sla_hours,interval_hours,notify_enabled,required_role_id,
                       level_1_role,level_2_role,level_3_role,level_4_role) VALUES(?,?,?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE sla_hours=VALUES(sla_hours),interval_hours=VALUES(interval_hours),
                       notify_enabled=VALUES(notify_enabled),required_role_id=VALUES(required_role_id),
                       level_1_role=VALUES(level_1_role),level_2_role=VALUES(level_2_role),
                       level_3_role=VALUES(level_3_role),level_4_role=VALUES(level_4_role)')
            ->execute([$kind,$sla,$interval,(int)$notify,...$selected]);
        audit($pdo,'workflow_rule_saved','workflow_rule',null,
            ['kind'=>$kind,'sla_hours'=>$sla,'interval_hours'=>$interval,'enabled'=>$notify,'roles'=>array_combine($columns,$selected)]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function handle_workflow_pages(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['workflow-monitor','workflow-settings','workflow-inbox'],true)) {
        return;
    }
    auth();
    if ($path === 'workflow-settings') {
        role('ADMIN');
        if ($method === 'POST') {
            verify_csrf();
            try {
                if (($_POST['action'] ?? '') === 'retry_email') {
                    $id = filter_var($_POST['id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
                    if (empty($GLOBALS['config']['workflow_smtp_enabled']) || enterprise_setting($pdo,'workflow_email','0')!=='1') {
                        throw new DomainException('Enable workflow email delivery to retry failed notifications.');
                    }
                    $pdo->beginTransaction();
                    try {
                        $query=$pdo->prepare("UPDATE workflow_alerts SET email_state='pending',email_attempts=0,email_next_at=NOW()
                                              WHERE id=? AND email_state='failed'");
                        $query->execute([$id]);
                        if ($query->rowCount()!==1) { throw new DomainException('The failed notification could not be found.'); }
                        audit($pdo,'email_retry_queued','workflow_notification',$id);
                        $pdo->commit();
                    } catch (Throwable $error) {
                        $pdo->rollBack();
                        throw $error;
                    }
                    flash('Notification queued for the next automation run.');
                    go('workflow-settings');
                }
                if (($_POST['action'] ?? '') === 'notification_channels') {
                    $enabled = isset($_POST['enable_email']) ? '1' : '0';
                    $smsEnabled = isset($_POST['enable_sms']) ? '1' : '0';
                    if ($smsEnabled === '1' && !workflow_sms_configured($GLOBALS['config'])) {
                        throw new DomainException('Configure the Twilio SMS integration first.');
                    }
                    if ($enabled === '1' && empty($GLOBALS['config']['workflow_smtp_enabled'])) {
                        throw new DomainException('Enable workflow SMTP in local configuration first.');
                    }
                    $pdo->beginTransaction();
                    try {
                        set_enterprise_setting($pdo,'workflow_email',$enabled);
                        set_enterprise_setting($pdo,'workflow_sms',$smsEnabled);
                        audit($pdo,'notification_channels_saved','workflow_notification',null,['email_enabled'=>$enabled==='1','sms_enabled'=>$smsEnabled==='1']);
                        $pdo->commit();
                    } catch (Throwable $error) {
                        $pdo->rollBack();
                        throw $error;
                    }
                    flash('Notification channel settings saved.');
                    go('workflow-settings');
                }
                save_workflow_rule($pdo,$_POST);
                flash('Workflow rule saved.');
            } catch (DomainException $error) {
                flash($error->getMessage(),'error');
            }
            go('workflow-settings');
        }
        $roles = $pdo->query('SELECT id,name FROM roles ORDER BY name')->fetchAll();
        $failed = $pdo->query("SELECT a.id,e.kind,e.record_id,u.name AS recipient,e.created_at
                                FROM workflow_alerts a JOIN workflow_escalations e ON e.id=a.escalation_id
                                JOIN users u ON u.id=a.user_id WHERE a.email_state='failed' ORDER BY a.id DESC LIMIT 50")->fetchAll();
        $smsCounts = $pdo->query("SELECT sms_state,COUNT(*) AS total FROM workflow_alerts WHERE sms_state<>'disabled'
                                  GROUP BY sms_state")->fetchAll(PDO::FETCH_KEY_PAIR);
        render_workflow_settings(workflow_rules($pdo),$roles,enterprise_setting($pdo,'workflow_last_run'),
            enterprise_setting($pdo,'workflow_email','0')==='1',enterprise_setting($pdo,'workflow_sms','0')==='1',$failed,$smsCounts);
        exit;
    }

    if ($path === 'workflow-inbox') {
        $userId = (int)user()['id'];
        if ($method === 'POST') {
            verify_csrf();
            if (($_POST['action'] ?? '') === 'sms_preference') {
                try {
                    save_workflow_sms_preference($pdo,$userId,$_POST);
                    flash('SMS preference saved.');
                } catch (DomainException $error) {
                    flash($error->getMessage(),'error');
                }
                go('workflow-inbox');
            }
            $id = filter_var($_POST['id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
            if (($_POST['action'] ?? '')==='read_vendor_compliance') {
                require_access('vendors');
                $pdo->prepare('UPDATE vendor_compliance_alerts SET read_at=NOW() WHERE id=? AND user_id=? AND read_at IS NULL')->execute([$id,$userId]);
                go('workflow-inbox');
            }
            $pdo->prepare('UPDATE workflow_alerts SET read_at=NOW() WHERE id=? AND user_id=? AND read_at IS NULL')->execute([$id,$userId]);
            go('workflow-inbox');
        }
        $query = $pdo->prepare('SELECT a.id,a.read_at,e.kind,e.record_id,e.level_no,e.created_at,o.name AS office
                                FROM workflow_alerts a JOIN workflow_escalations e ON e.id=a.escalation_id
                                JOIN offices o ON o.id=e.office_id WHERE a.user_id=?
                                ORDER BY (a.read_at IS NULL) DESC,a.id DESC LIMIT 250');
        $query->execute([$userId]);
        $rows = $query->fetchAll();
        $query = $pdo->prepare('SELECT phone_number,opted_in FROM workflow_sms_preferences WHERE user_id=?');
        $query->execute([$userId]);
        $smsPreference = $query->fetch();
        $complianceAlerts=vendor_compliance_inbox($pdo,$userId);
        layout('Workflow inbox',function () use ($rows,$smsPreference,$complianceAlerts) {
            ?><div class="procurement-shortcuts">
                <a href="<?=e(url('workflow-monitor'))?>">Workflow monitor</a>
                <?php if (can_view_credit_limit_requests()): ?><a href="<?=e(url('credit-limit-requests'))?>">Credit limit approvals</a><?php endif; ?>
            </div>
            <div class="card formcard"><div class="section"><div><h3>SMS preference</h3><p>Receive workflow reminders at your own mobile number when SMS delivery is enabled.</p></div></div>
                <form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="action" value="sms_preference">
                    <label>Mobile with country code<input type="tel" name="sms_number" maxlength="16" value="<?=e($smsPreference['phone_number'] ?? '')?>"></label>
                    <label class="check"><input type="checkbox" name="sms_opt_in" value="1" <?=!empty($smsPreference['opted_in']) ? 'checked' : ''?>> Send workflow SMS to my number</label>
                    <div class="actions wide"><button class="btn btn-light">Save SMS preference</button></div>
                </form>
            </div>
            <?php if (can_access('vendors')) { render_vendor_compliance_inbox($complianceAlerts); } ?>
            <div class="card"><div class="section"><h3>Workflow notifications</h3></div>
                <?php if (!$rows): ?><p class="notice">You have no workflow notifications.</p><?php else: ?>
                <div class="scroll"><table>
                    <thead><tr><th>WHEN</th><th>WORKFLOW</th><th>OFFICE</th><th>LEVEL</th><th>ACTION</th></tr></thead>
                    <tbody><?php foreach ($rows as $row): $source = workflow_sources()[$row['kind']] ?? null; ?><tr>
                        <td><?=e($row['created_at'])?></td>
                        <td><?php if ($source && can_access($source[1])): ?>
                            <a href="<?=e(url(workflow_link($row['kind'],(int)$row['record_id'])))?>"><?=e($source[0].' #'.$row['record_id'])?></a>
                        <?php else: ?>Workflow notification<?php endif; ?></td>
                        <td><?=e($row['office'])?></td><td><?=e($row['level_no'])?></td><td>
                            <?php if ($row['read_at']): ?>Read<?php else: ?>
                            <form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                                <input type="hidden" name="id" value="<?=e($row['id'])?>"><button class="btn btn-light">Mark read</button></form>
                            <?php endif; ?>
                        </td>
                    </tr><?php endforeach; ?></tbody>
                </table></div><?php endif; ?>
            </div><?php
        });
        exit;
    }

    if (!can_view_workflow()) {
        http_response_code(403);
        exit('Workflow viewing access is required.');
    }
    $kind = $_GET['kind'] ?? '';
    if (!is_string($kind) || ($kind !== '' && !isset(workflow_sources()[$kind]))) {
        go('workflow-monitor');
    }
    $rows = workflow_pending($pdo,$kind ?: null);
    $kinds = array_keys(array_filter(workflow_sources(),static fn($source)=>can_access($source[1])));
    if ($kind !== '') {
        $kinds = array_values(array_intersect($kinds,[$kind]));
    }
    $history = [];
    if ($kinds) {
        $marks = implode(',',array_fill(0,count($kinds),'?'));
        $args = $kinds;
        $sql = 'SELECT e.kind,e.record_id,e.level_no,e.created_at,o.name AS office
                FROM workflow_escalations e JOIN offices o ON o.id=e.office_id WHERE e.kind IN ('.$marks.')';
        $sql .= workflow_scope_filter('e.office_id','o.region_id',$args);
        $query = $pdo->prepare($sql.' ORDER BY e.id DESC LIMIT 100');
        $query->execute($args);
        $history = $query->fetchAll();
    }
    layout('Workflow monitor',function () use ($kind,$rows,$history) {
        $overdue = count(array_filter($rows,static fn($row)=>$row['overdue']));
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('workflow-inbox'))?>">Notification inbox</a>
            <?php if (can_access('reports')): ?><a href="<?=e(url('enterprise-reports?dataset=workflow-sla'))?>">Completed approval SLA report</a><?php endif; ?>
            <?php if (can('ADMIN')): ?><a href="<?=e(url('workflow-settings'))?>">Approval and SLA settings</a><?php endif; ?>
        </div>
        <div class="card">
            <div class="section"><div><h3>Pending approvals</h3><p><?=e(count($rows))?> pending · <?=e($overdue)?> overdue</p></div></div>
            <form class="procurement-shortcuts" method="get">
                <label>Workflow <select name="kind"><option value="">All workflows</option>
                    <?php foreach (workflow_sources() as $key=>$source): if (!can_access($source[1])) continue; ?>
                        <option value="<?=e($key)?>" <?=$key === $kind ? 'selected' : ''?>><?=e($source[0])?></option>
                    <?php endforeach; ?>
                </select></label><button class="btn btn-light">Apply</button>
            </form>
            <div class="scroll"><table>
                <thead><tr><th>WORKFLOW</th><th>OFFICE</th><th>ASSIGNED APPROVER</th><th>ENTERED</th><th>ELAPSED HOURS</th><th>SLA HOURS</th><th>STATUS</th></tr></thead>
                <tbody><?php if (!$rows): ?><tr><td colspan="7">No pending approvals in your scope.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $row): ?><tr>
                        <td><a href="<?=e(url(workflow_link($row['kind'],(int)$row['id'])))?>"><?=e($row['label'].' #'.$row['id'])?></a></td>
                        <td><?=e($row['office_name'])?></td><td><?=e($row['approver'] ?? 'Approval queue')?></td>
                        <td><?=e($row['entered_at'])?></td><td><?=number_format(max(0,(int)$row['elapsed_minutes'])/60,1)?></td>
                        <td><?=e($row['sla_hours'])?></td><td><?=$row['overdue'] ? 'Overdue' : 'Within SLA'?></td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
        <div class="card"><div class="section"><h3>Recent escalations</h3></div>
            <div class="scroll"><table><thead><tr><th>TIME</th><th>WORKFLOW</th><th>OFFICE</th><th>LEVEL</th></tr></thead>
                <tbody><?php if (!$history): ?><tr><td colspan="4">No escalations recorded in your scope.</td></tr><?php endif; ?>
                    <?php foreach ($history as $event): ?><tr>
                        <td><?=e($event['created_at'])?></td>
                        <td><a href="<?=e(url(workflow_link($event['kind'],(int)$event['record_id'])))?>"><?=e(workflow_sources()[$event['kind']][0].' #'.$event['record_id'])?></a></td>
                        <td><?=e($event['office'])?></td><td><?=e($event['level_no'])?></td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
        </div><?php
    });
    exit;
}

function render_workflow_settings(array $rules, array $roles, string $lastRun, bool $emailEnabled, bool $smsEnabled, array $failed, array $smsCounts): void
{
    $fields = ['required_role_id'=>'Required approval role','level_1_role'=>'Level 1 · Immediate manager',
        'level_2_role'=>'Level 2 · Functional head','level_3_role'=>'Level 3 · Director','level_4_role'=>'Level 4 · Steering committee'];
    $last = json_decode($lastRun,true);
    layout('Workflow and notification settings',function () use ($rules,$roles,$fields,$last,$emailEnabled,$smsEnabled,$failed,$smsCounts) {
        ?><div class="procurement-shortcuts"><a href="<?=e(url('workflow-monitor'))?>">Workflow monitor</a>
          <a href="<?=e(url('audit-controls'))?>">Audit controls</a></div>
        <div class="card"><div class="section"><div>
            <h3>Approval and escalation rules</h3>
            <p>The approval role supplements the existing assignment, office and value checks. Leave it blank to use the current approval rules.</p>
            <p>In-app alerts are sent at the SLA deadline, then at the selected interval for each later level. New SLA timings apply to stages opened after the change.</p>
            <p><?=$last ? 'Last successful automation run '.e($last['at']).' · '.e($last['alerts']).' notifications created.' : 'No successful automation run recorded yet.'?></p>
        </div></div></div>
        <div class="card formcard"><div class="section"><div><h3>Notification channels</h3><p>Escalations appear in workflow inboxes. Email and SMS use the configured providers.</p>
            <?php if ($smsCounts): ?><p>SMS delivery: <?php foreach ($smsCounts as $state=>$count): ?><?=e(ucfirst($state).' '.$count)?> &nbsp;<?php endforeach; ?></p><?php endif; ?></div></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="action" value="notification_channels">
                <label class="check"><input type="checkbox" name="enable_email" value="1" <?=$emailEnabled ? 'checked' : ''?>> Email new workflow alerts</label>
                <label class="check"><input type="checkbox" name="enable_sms" value="1" <?=$smsEnabled ? 'checked' : ''?>> Send SMS to opted-in recipients</label>
                <div class="actions"><button class="btn">Save channels</button></div>
            </form>
        </div>
        <?php if ($failed): ?><div class="card"><div class="section"><h3>Failed email deliveries</h3></div>
            <div class="scroll"><table><thead><tr><th>WORKFLOW</th><th>RECIPIENT</th><th>CREATED</th><th>ACTION</th></tr></thead>
                <tbody><?php foreach ($failed as $alert): ?><tr>
                    <td><?=e((workflow_sources()[$alert['kind']][0] ?? $alert['kind']).' #'.$alert['record_id'])?></td>
                    <td><?=e($alert['recipient'])?></td><td><?=e($alert['created_at'])?></td>
                    <td><form method="post">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="action" value="retry_email">
                        <input type="hidden" name="id" value="<?=e($alert['id'])?>">
                        <button class="btn btn-light" <?=$emailEnabled ? '' : 'disabled'?>>Queue retry</button>
                    </form></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
        </div><?php endif; ?>
        <?php foreach (workflow_sources() as $kind=>$source): $rule=$rules[$kind] ?? []; ?>
            <div class="card formcard"><div class="section"><h3><?=e($source[0])?></h3></div>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="kind" value="<?=e($kind)?>">
                    <label>SLA hours<input type="number" name="sla_hours" min="1" max="8760" value="<?=e($rule['sla_hours'] ?? 24)?>" required></label>
                    <label>Hours between levels<input type="number" name="interval_hours" min="1" max="8760" value="<?=e($rule['interval_hours'] ?? 24)?>" required></label>
                    <?php foreach ($fields as $name=>$label): ?><label><?=e($label)?><select name="<?=e($name)?>">
                        <option value=""><?=$name === 'required_role_id' ? 'Use existing approval rules' : 'No recipients'?></option>
                        <?php foreach ($roles as $role): ?>
                            <option value="<?=e($role['id'])?>" <?=(int)($rule[$name] ?? 0)===(int)$role['id'] ? 'selected' : ''?>><?=e($role['name'])?></option>
                        <?php endforeach; ?>
                    </select></label><?php endforeach; ?>
                    <label class="check wide"><input type="checkbox" name="notify_enabled" value="1" <?=!empty($rule['notify_enabled']) ? 'checked' : ''?>> Enable in-app SLA notifications</label>
                    <div class="actions wide"><button class="btn">Save rule</button></div>
                </form>
            </div>
        <?php endforeach;
    });
}

function handle_audit_controls(PDO $pdo, string $path, string $method): void
{
    if ($path !== 'audit-controls') { return; }
    require_access('audit');
    if ($method === 'POST') {
        role('ADMIN');
        verify_csrf();
        if (($_POST['action'] ?? '') === 'record_review') {
            $notes = $_POST['review_notes'] ?? '';
            if (!is_string($notes) || trim($notes)==='' || mb_strlen(trim($notes))>1000) {
                flash('Record the audit findings in up to 1,000 characters.','error');
                go('audit-controls');
            }
            $pdo->beginTransaction();
            try {
                $date=date('Y-m-d');
                set_enterprise_setting($pdo,'audit_last_review',$date);
                audit($pdo,'audit_review_recorded','audit_configuration',null,['reviewed_on'=>$date,'findings'=>trim($notes)]);
                $pdo->commit();
                flash('Quarterly audit review recorded.');
            } catch (Throwable $error) {
                $pdo->rollBack();
                throw $error;
            }
            go('audit-controls');
        }
        $years = filter_var($_POST['retention_years'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>10,'max_range'=>50]]);
        if (!$years) {
            flash('Audit retention must be at least 10 years.','error');
        } else {
            $pdo->beginTransaction();
            try {
                $old = enterprise_setting($pdo,'audit_retention_years','10');
                set_enterprise_setting($pdo,'audit_retention_years',(string)$years);
                audit($pdo,'audit_policy_saved','audit_configuration',null,['old_retention_years'=>(int)$old,'retention_years'=>$years]);
                $pdo->commit();
                flash('Audit retention policy saved.');
            } catch (Throwable $error) {
                $pdo->rollBack();
                throw $error;
            }
        }
        go('audit-controls');
    }
    $from = $_GET['from'] ?? date('Y-m-01');
    $to = $_GET['to'] ?? date('Y-m-d');
    $entity = $_GET['entity'] ?? '';
    $actor = $_GET['actor'] ?? '';
    $record = $_GET['record'] ?? '';
    if (!is_string($from) || !is_string($to) || str_contains($from.$to,"\0")
        || !valid_iso_date($from) || !valid_iso_date($to) || $from > $to
        || !is_string($entity) || mb_strlen($entity)>80 || !is_string($actor) || mb_strlen($actor)>120
        || !is_string($record) || ($record!=='' && !ctype_digit($record))) {
        flash('Enter valid dates and audit filters.','error');
        go('audit-controls');
    }
    $args = [$from.' 00:00:00',$to.' 23:59:59'];
    $sql = "SELECT a.created_at,COALESCE(u.name,'System') AS actor,o.name AS office,a.action,a.entity_type,a.entity_id
            FROM audit_logs a LEFT JOIN offices o ON o.id=a.office_id LEFT JOIN users u ON u.id=a.user_id
            WHERE a.created_at BETWEEN ? AND ?";
    $sql .= workflow_scope_filter('a.office_id','o.region_id',$args);
    if ($entity !== '') { $sql .= ' AND a.entity_type=?'; $args[]=$entity; }
    if ($actor !== '') { $sql .= " AND COALESCE(u.name,'System') LIKE ?"; $args[]='%'.$actor.'%'; }
    if ($record !== '') { $sql .= ' AND a.entity_id=?'; $args[]=$record; }
    $sql .= ' ORDER BY a.id DESC';
    if (($_GET['format'] ?? '')==='csv') {
        $query=$pdo->prepare($sql);
        $query->execute($args);
        download_quality_report($query,'audit-trail',['Timestamp','Actor','Office','Action','Record type','Record ID']);
    }
    $query=$pdo->prepare($sql.' LIMIT 500');
    $query->execute($args);
    $rows=$query->fetchAll();
    $retention=enterprise_setting($pdo,'audit_retention_years','10');
    $archive = can('ADMIN') ? audit_archive_check($pdo) : null;
    $archiveRun = json_decode(enterprise_setting($pdo,'workflow_last_run'),true);
    $lastReview=enterprise_setting($pdo,'audit_last_review');
    $quarterMonth=1+3*intdiv((int)date('n')-1,3);
    $quarterStart=new DateTimeImmutable(sprintf('%s-%02d-01',date('Y'),$quarterMonth));
    $quarterEnd=$quarterStart->modify('+3 months -1 day')->format('Y-m-d');
    $reviewRecorded=$lastReview >= $quarterStart->format('Y-m-d');
    layout('Audit controls',function () use ($rows,$retention,$from,$to,$entity,$actor,$record,$lastReview,$quarterEnd,$reviewRecorded,$archive,$archiveRun) {
        ?><div class="card formcard">
            <div class="section"><div><h3>Audit retention policy</h3><p>Keep audit records for at least <?=e($retention)?> years. No automatic deletion is configured.</p></div></div>
            <?php if (can('ADMIN')): ?><form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label>Retention years<input type="number" name="retention_years" min="10" max="50" value="<?=e($retention)?>" required></label>
                <div class="actions"><button class="btn">Save audit policy</button></div>
            </form><?php endif; ?>
        </div>
        <?php if ($archive): ?><div class="card"><div class="section"><div><h3>Audit archive integrity</h3>
            <p><?=e($archive['archived'])?> archived events · <?=e($archive['mismatched'])?> integrity mismatches</p>
            <?php if (!empty($archiveRun['audit_backup_error'])): ?><p>The last encrypted backup run reported an error. Check the PHP log.</p><?php endif; ?>
        </div></div></div><?php endif; ?>
        <div class="card formcard"><div class="section"><div><h3>Quarterly audit review</h3>
            <p><?=$reviewRecorded ? 'Current quarter reviewed.' : 'Review due by '.e($quarterEnd).'.'?> <?= $lastReview ? 'Last recorded '.e($lastReview).'.' : '' ?></p>
        </div></div>
        <?php if (can('ADMIN')): ?><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="record_review">
            <label class="wide">Review findings<textarea name="review_notes" maxlength="1000" required></textarea></label>
            <div class="actions"><button class="btn">Record audit review</button></div>
        </form><?php endif; ?></div>
        <div class="card formcard"><div class="section"><h3>Search audit history</h3></div>
            <form method="get">
                <label>From<input type="date" name="from" value="<?=e($from)?>" required></label>
                <label>Through<input type="date" name="to" value="<?=e($to)?>" required></label>
                <label>User<input name="actor" value="<?=e($actor)?>" maxlength="120"></label>
                <label>Record type<input name="entity" value="<?=e($entity)?>" maxlength="80"></label>
                <label>Transaction ID<input name="record" value="<?=e($record)?>" inputmode="numeric"></label>
                <div class="actions"><button class="btn">Apply filters</button></div>
            </form>
        </div>
        <div class="card">
            <div class="section"><div><h3>Audit events</h3><p>Up to 500 recent matches. Export includes all matches.</p></div>
                <a class="btn btn-light" href="<?=e(url('audit-controls?'.http_build_query(compact('from','to','entity','actor','record')+['format'=>'csv'])))?>">Export CSV</a>
            </div>
            <div class="scroll"><table>
                <thead><tr><th>TIME</th><th>USER</th><th>OFFICE</th><th>ACTION</th><th>RECORD TYPE</th><th>TRANSACTION</th></tr></thead>
                <tbody><?php if (!$rows): ?><tr><td colspan="6">No audit events match.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $row): ?><tr>
                        <?php foreach ($row as $value): ?><td><?=e($value ?? '—')?></td><?php endforeach; ?>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
        </div><?php
    });
    exit;
}
