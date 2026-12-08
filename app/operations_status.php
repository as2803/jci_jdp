<?php
declare(strict_types=1);

function operations_verification_checks(): array
{
    return [
        'procurement_digest'=>'Procurement report delivery',
        'power_bi'=>'Power BI scheduled refresh',
        'workflow_email'=>'Workflow email delivery',
        'workflow_sms'=>'Workflow SMS delivery',
        'audit_backup'=>'Off-host audit backup and decryption',
        'siem'=>'SIEM event received and searchable',
        'database_restore'=>'Disaster recovery restore drill',
        'enterprise_uat'=>'Enterprise UAT and business sign-off',
    ];
}

function record_operations_verification(PDO $pdo,string $key,string $outcome,string $reference): void
{
    if (!isset(operations_verification_checks()[$key]) || !in_array($outcome,['verified','issue_found'],true)
        || $reference==='' || mb_strlen($reference)>500 || !mb_check_encoding($reference,'UTF-8') || str_contains($reference,"\0")) {
        throw new DomainException('Choose an operations check, its outcome, and an evidence reference up to 500 characters.');
    }
    $record=['outcome'=>$outcome,'evidence'=>$reference,'recorded_at'=>date(DATE_ATOM),'recorder'=>(string)user()['name']];
    set_enterprise_setting($pdo,'operations_verification_'.$key,json_encode($record,JSON_THROW_ON_ERROR));
    audit($pdo,'operations_verification_recorded','operations_configuration',null,['check'=>$key]+$record);
}

function operations_channel_state(array $config,array $settings,array $run): array
{
    $last=$run['at'] ?? null;
    $timestamp=is_string($last) ? strtotime($last) : false;
    $auditProtected=(int)$settings['audit_guards']===4;
    $powerBiMode=$settings['power_bi_auth_mode'] ?? 'config';
    $powerBi=$powerBiMode==='managed' ? !empty($settings['power_bi_password_hash'])
        : ($powerBiMode==='config' && strlen($config['power_bi_key'] ?? '')>=32);
    $stats=[
        'Workflow worker'=>$timestamp && time()-$timestamp<=15*60 ? 'Running' : 'Check scheduler',
        'Procurement report digest'=>empty($config['procurement_report_enabled']) ? 'Disabled'
            : (($run['procurement_digest']['status'] ?? '') ?: 'Awaiting scheduled run'),
        'Power BI feed'=>$powerBi ? 'Credential configured' : 'Credential needed',
        'Workflow email'=>!empty($config['workflow_smtp_enabled']) && ($settings['workflow_email'] ?? '')==='1' ? 'Enabled' : 'Disabled',
        'Workflow SMS'=>workflow_sms_configured($config) && !empty($config['workflow_sms']['enabled'])
            && ($settings['workflow_sms'] ?? '')==='1' ? 'Enabled' : 'Disabled',
        'Audit write guards'=>$auditProtected ? 'All four installed' : 'Guard installation incomplete',
        'Encrypted audit backup'=>empty($config['audit_backup']['enabled']) ? 'Disabled'
            : (!empty($run['audit_backup_error']) ? 'Last run reported an error' : 'Enabled'),
        'SIEM forwarding'=>empty($config['siem_syslog']['enabled']) ? 'Disabled' : ($run['siem']['status'] ?? 'Awaiting worker run'),
    ];
    return ['statuses'=>$stats,'last_run'=>$last];
}

function operations_status_page(PDO $pdo,array $config,string $method): never
{
    role('ADMIN');
    header('Cache-Control: private, no-store');
    if ($method==='POST') {
        verify_csrf();
        $check=is_string($_POST['check'] ?? null) ? $_POST['check'] : '';
        $outcome=is_string($_POST['outcome'] ?? null) ? $_POST['outcome'] : '';
        $evidence=is_string($_POST['evidence'] ?? null) ? trim($_POST['evidence']) : '';
        try {
            $pdo->beginTransaction();
            record_operations_verification($pdo,$check,$outcome,$evidence);
            $pdo->commit();
            flash('Operations verification recorded.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if (!$error instanceof DomainException) { error_log($error->getMessage()); }
            flash($error instanceof DomainException ? $error->getMessage() : 'The verification could not be saved.','error');
        }
        go('operations-status');
    }
    if ($method!=='GET') { http_response_code(405); exit; }

    $settings=$pdo->query("SELECT setting_key,setting_value FROM enterprise_settings
        WHERE setting_key IN ('workflow_last_run','power_bi_auth_mode','power_bi_password_hash','workflow_email','workflow_sms')
           OR setting_key LIKE 'operations_verification_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $settings['audit_guards']=$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
        AND ACTION_TIMING='BEFORE' AND (
            (EVENT_OBJECT_TABLE='audit_logs' AND TRIGGER_NAME IN ('audit_logs_block_update','audit_logs_block_delete'))
            OR (EVENT_OBJECT_TABLE='audit_archive' AND TRIGGER_NAME IN ('audit_archive_block_update','audit_archive_block_delete'))
        )")->fetchColumn();
    $run=json_decode($settings['workflow_last_run'] ?? '{}',true) ?: [];
    $state=operations_channel_state($config,$settings,$run);
    $checks=operations_verification_checks();
    $verification=[];
    foreach ($checks as $key=>$label) {
        $verification[$key]=json_decode($settings['operations_verification_'.$key] ?? '{}',true) ?: [];
    }
    render_operations_status($state,$checks,$verification);
    exit;
}

function render_operations_status(array $state,array $checks,array $verification): void
{
    layout('Reporting and operations status',function () use ($state,$checks,$verification) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('enterprise-reports'))?>">Executive dashboard</a>
            <a href="<?=e(url('workflow-settings'))?>">Workflow settings</a>
            <a href="<?=e(url('audit-controls'))?>">Audit controls</a>
        </div>
        <div class="card"><div class="section"><div><h3>Local service status</h3>
            <p>Last workflow run <?=e($state['last_run'] ?: 'unrecorded')?></p>
        </div></div>
            <div class="scroll"><table>
                <thead><tr><th>Service</th><th>Status</th></tr></thead>
                <tbody><?php foreach ($state['statuses'] as $name=>$status): ?>
                    <tr><td><?=e($name)?></td><td><?=e(ucfirst(str_replace('_',' ',$status)))?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        </div>
        <div class="card formcard"><div class="section"><h3>Production verification</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>Check</th><th>Result</th><th>Evidence</th></tr></thead>
                <tbody><?php foreach ($checks as $key=>$label): $record=$verification[$key]; ?>
                    <tr><td><?=e($label)?></td>
                        <td><?=e(match ($record['outcome'] ?? '') {'verified'=>'Verified','issue_found'=>'Issue found',default=>'Awaiting verification'})?></td>
                        <td><?=e($record['evidence'] ?? '')?>
                            <?php if ($record): ?><small><?=e($record['recorder'].' · '.$record['recorded_at'])?></small><?php endif; ?>
                        </td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label>Check<select name="check" required>
                    <option value="">Select check</option><?php foreach ($checks as $key=>$label): ?>
                        <option value="<?=e($key)?>"><?=e($label)?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>Result<select name="outcome" required><option value="">Select result</option>
                    <option value="verified">Verified</option><option value="issue_found">Issue found</option></select></label>
                <label class="wide">Evidence reference<textarea name="evidence" maxlength="500" required></textarea></label>
                <div class="actions wide"><button class="btn">Record verification</button></div>
            </form>
        </div>
    <?php });
}
