<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/app/bootstrap.php';
require ROOT.'/app/workflow.php';
require ROOT.'/app/tender_controls.php';
require ROOT.'/app/procurement_email.php';
require ROOT.'/app/vendor_compliance.php';
require ROOT.'/app/audit_archive.php';
require ROOT.'/app/siem_syslog.php';
require ROOT.'/app/procurement_digest.php';
require ROOT.'/app/workflow_sms.php';
require ROOT.'/app/enterprise_admin.php';
try {
    $result = run_workflow_automation($pdo,$config);
    fwrite(STDOUT, json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL);
    if (!empty($result['audit_backup_error']) || !empty($result['procurement_emails']['errors'])
        || ($result['siem']['status'] ?? '')==='error'
        || in_array($result['procurement_digest']['status'] ?? '',['error','failed','needs_recipients'],true)) { exit(1); }
} catch (Throwable $error) {
    error_log('JDP workflow automation failed: '.$error->getMessage());
    fwrite(STDERR,"Workflow automation failed. Check the PHP error log.\n");
    exit(1);
}
