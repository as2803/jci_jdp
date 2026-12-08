<?php
declare(strict_types=1);

function workflow_sources(): array
{
    return [
        'pr_dpc'=>['DPC requisition approval','procurement','requisitions',
            "SELECT r.id,r.office_id,r.approver_id,r.created_by,
                    COALESCE((SELECT MAX(e.created_at) FROM requisition_events e WHERE e.requisition_id=r.id
                              AND e.event='reassigned'),r.created_at) AS entered_at
             FROM requisitions r WHERE r.status='pending' AND r.approval_level=3"],
        'pr_region'=>['Regional requisition approval','procurement','requisitions',
            "SELECT r.id,r.office_id,r.approver_id,r.created_by,
                    COALESCE((SELECT MAX(e.created_at) FROM requisition_events e WHERE e.requisition_id=r.id
                              AND e.event IN ('approved_level_3','reassigned')),r.created_at) AS entered_at
             FROM requisitions r WHERE r.status='pending' AND r.approval_level=2"],
        'pr_head'=>['Head Office requisition approval','procurement','requisitions',
            "SELECT r.id,r.office_id,r.approver_id,r.created_by,
                    COALESCE((SELECT MAX(e.created_at) FROM requisition_events e WHERE e.requisition_id=r.id
                              AND e.event IN ('approved_level_2','reassigned')),r.created_at) AS entered_at
             FROM requisitions r WHERE r.status='pending' AND r.approval_level=1"],
        'purchase_order'=>['Purchase order approval','procurement','purchase-order?id=',
            "SELECT p.id,p.office_id,p.approver_id,p.created_by,
                    COALESCE((SELECT MAX(e.created_at) FROM purchase_order_events e WHERE e.purchase_order_id=p.id
                              AND e.event='submitted'),p.created_at) AS entered_at
             FROM purchase_orders p WHERE p.status='submitted'"],
        'delegation'=>['Procurement delegation approval','procurement','procurement-delegations',
            "SELECT d.id,u.office_id,NULL AS approver_id,d.created_by,d.created_at AS entered_at
             FROM procurement_delegations d JOIN users u ON u.id=d.delegator_id WHERE d.status='pending'"],
        'sales_quotation'=>['Sales quotation approval','sales','sales-quotation?id=',
            "SELECT q.id,q.office_id,NULL AS approver_id,q.created_by,
                    COALESCE((SELECT MAX(a.created_at) FROM audit_logs a WHERE a.entity_type='sales_quotation'
                              AND a.entity_id=q.id AND a.action='quotation_submitted'),q.created_at) AS entered_at
             FROM sales_quotations q WHERE q.status='submitted'"],
        'customer_verification'=>['Customer verification','customers','party-onboarding?kind=customers&id=',
            "SELECT id,office_id,NULL AS approver_id,onboarding_maker_id AS created_by,onboarding_changed_at AS entered_at
             FROM customers WHERE onboarding_status='submitted'"],
        'customer_approval'=>['Customer approval','customers','party-onboarding?kind=customers&id=',
            "SELECT id,office_id,NULL AS approver_id,onboarding_maker_id AS created_by,onboarding_changed_at AS entered_at
             FROM customers WHERE onboarding_status='verified'"],
        'vendor_verification'=>['Vendor verification','vendors','party-onboarding?kind=vendors&id=',
            "SELECT id,office_id,NULL AS approver_id,onboarding_maker_id AS created_by,onboarding_changed_at AS entered_at
             FROM vendors WHERE onboarding_status='submitted'"],
        'vendor_approval'=>['Vendor approval','vendors','party-onboarding?kind=vendors&id=',
            "SELECT id,office_id,NULL AS approver_id,onboarding_maker_id AS created_by,onboarding_changed_at AS entered_at
             FROM vendors WHERE onboarding_status='verified'"],
        'quality_inspection'=>['Incoming quality inspection','quality','goods-receipts',
            "SELECT i.id,p.office_id,NULL AS approver_id,g.created_by,
                    COALESCE((SELECT MAX(q.created_at) FROM goods_receipt_inspections q WHERE q.goods_receipt_item_id=i.id
                              AND q.decision='conditional'),g.created_at) AS entered_at
             FROM goods_receipt_items i JOIN goods_receipts g ON g.id=i.goods_receipt_id
             JOIN purchase_orders p ON p.id=g.purchase_order_id
             WHERE i.quantity_pending>0 AND p.status='released'"],
        'quality_direct_receipt'=>['Direct receipt quality inspection','quality','inventory-quality?id=',
            "SELECT id,office_id,NULL AS approver_id,prepared_by AS created_by,queued_at AS entered_at
             FROM extra_quality_checks WHERE kind='direct_receipt' AND status IN ('pending','conditional')"],
        'quality_sales_dispatch'=>['Outgoing quality inspection','quality','inventory-quality?id=',
            "SELECT c.id,c.office_id,NULL AS approver_id,c.prepared_by AS created_by,c.queued_at AS entered_at
             FROM extra_quality_checks c JOIN sales_order_headers s ON s.id=c.sales_order_id
             WHERE c.kind='sales_dispatch' AND c.status IN ('pending','conditional') AND s.status='confirmed'"],
        'stock_adjustment'=>['Stock adjustment approval','inventory','inventory-adjustments',
            "SELECT id,office_id,NULL AS approver_id,requested_by AS created_by,created_at AS entered_at
             FROM inventory_adjustments WHERE status='pending'"],
        'stock_verification'=>['Stock verification approval','inventory','inventory-verifications',
            "SELECT id,office_id,NULL AS approver_id,requested_by AS created_by,created_at AS entered_at
             FROM inventory_verifications WHERE status='pending'"],
        'cycle_count'=>['Cycle count sign-off','inventory','inventory-cycle-counts?id=',
            "SELECT id,office_id,NULL AS approver_id,counted_by AS created_by,submitted_at AS entered_at
             FROM inventory_cycle_counts WHERE status='submitted'"],
        'cycle_count_due'=>['Cycle count deadline','inventory','inventory-cycle-counts?id=',
            "SELECT c.id,c.office_id,NULL AS approver_id,NULL AS created_by,
                    CAST(c.due_on AS DATETIME) AS entered_at
             FROM inventory_cycle_counts c JOIN offices o ON o.id=c.office_id
             WHERE o.is_active=1 AND c.status IN ('scheduled','counting') AND c.due_on<=CURDATE()"],
        'inventory_age_recovery'=>['Inventory receipt date review','inventory','inventory-age-recovery?id=',
            "SELECT r.id,b.office_id,NULL AS approver_id,r.requested_by AS created_by,r.created_at AS entered_at
             FROM inventory_age_recoveries r JOIN inventory_batches b ON b.id=r.batch_id WHERE r.status='pending'"],
        'supplier_payment_review'=>['Supplier payment review','finance','supplier-payables?payment_id=',
            "SELECT p.id,i.office_id,NULL AS approver_id,p.submitted_by AS created_by,p.submitted_at AS entered_at
             FROM supplier_payments p JOIN supplier_payables v ON v.id=p.payable_id
             JOIN supplier_invoices i ON i.id=v.supplier_invoice_id WHERE p.status='submitted'"],
        'supplier_invoice_review'=>['Supplier invoice approval','finance','supplier-invoice-matching?id=',
            "SELECT i.id,i.office_id,NULL AS approver_id,v.submitted_by AS created_by,v.submitted_at AS entered_at
             FROM supplier_invoices i JOIN supplier_invoice_versions v
             ON v.id=(SELECT MAX(latest.id) FROM supplier_invoice_versions latest WHERE latest.invoice_id=i.id)
             WHERE i.status='submitted'"],
        'inventory_finance_review'=>['Inventory and finance sign-off','finance','inventory-finance-reconciliation?id=',
            "SELECT v.id,v.office_id,NULL AS approver_id,s.submitted_by AS created_by,s.submitted_at AS entered_at
             FROM inventory_finance_reviews v JOIN inventory_finance_submissions s
             ON s.id=(SELECT MAX(rev.id) FROM inventory_finance_submissions rev WHERE rev.review_id=v.id)
             WHERE v.status='submitted'"],
        'stock_transfer'=>['Stock transfer approval','inventory','inventory-transfers',
            "SELECT id,source_office_id AS office_id,NULL AS approver_id,requested_by AS created_by,created_at AS entered_at
             FROM inventory_transfers WHERE status='requested'"],
    ];
}

function can_view_workflow(): bool
{
    foreach (workflow_sources() as $source) {
        if (can_access($source[1])) { return true; }
    }
    return false;
}

function workflow_scope_filter(string $officeColumn, string $regionColumn, array &$args): string
{
    [$office,$region] = scope();
    if ($office !== null) {
        $args[] = $office;
        return ' AND '.$officeColumn.' = ?';
    }
    if ($region !== null) {
        array_push($args,$region,$region);
        return ' AND ('.$officeColumn.' = ? OR '.$regionColumn.' = ?)';
    }
    return '';
}

function workflow_rules(PDO $pdo): array
{
    $configured = $pdo->query('SELECT * FROM workflow_rules')->fetchAll();
    $rules = [];
    foreach ($configured as $row) {
        $rules[$row['kind']] = $row;
    }
    return $rules;
}

function workflow_check_approval_role(PDO $pdo, string $kind): void
{
    $query = $pdo->prepare('SELECT required_role_id FROM workflow_rules WHERE kind=?');
    $query->execute([$kind]);
    $role = (int)$query->fetchColumn();
    if ($role && $role !== (int)user()['role_id']) {
        throw new DomainException('Your role is not authorized by the workflow approval rule.');
    }
}

function workflow_link(string $kind, int $id): string
{
    $path = workflow_sources()[$kind][2] ?? 'workflow-monitor';
    return str_ends_with($path,'=') ? $path.$id : $path;
}

function workflow_stage_sla_sql(string $kind, string $enteredAt, string $fallback): string
{
    return "COALESCE((SELECT h.sla_hours FROM workflow_rule_versions h
                      WHERE h.kind COLLATE utf8mb4_unicode_ci=$kind AND h.effective_at<=$enteredAt
                      ORDER BY h.effective_at DESC,h.id DESC LIMIT 1),$fallback,24)";
}

function workflow_pending(PDO $pdo, ?string $onlyKind = null, bool $scoped = true): array
{
    $pending = [];
    foreach (workflow_sources() as $kind=>[$label,$module,$link,$source]) {
        if (($onlyKind !== null && $onlyKind !== $kind) || ($scoped && !can_access($module))) {
            continue;
        }
        $args = [$kind];
        $slaSql = workflow_stage_sla_sql('w.kind','q.entered_at','w.sla_hours');
        $sql = "SELECT q.*,o.name AS office_name,o.region_id,u.name AS approver,
                       $slaSql AS sla_hours,COALESCE(w.interval_hours,24) AS interval_hours,
                       COALESCE(w.notify_enabled,0) AS notify_enabled,w.level_1_role,w.level_2_role,w.level_3_role,w.level_4_role,
                       TIMESTAMPDIFF(MINUTE,q.entered_at,NOW()) AS elapsed_minutes
                FROM ($source) q JOIN offices o ON o.id=q.office_id
                LEFT JOIN users u ON u.id=q.approver_id LEFT JOIN workflow_rules w ON w.kind=?
                WHERE 1=1";
        if ($scoped) {
            $sql .= workflow_scope_filter('q.office_id','o.region_id',$args);
        }
        $query = $pdo->prepare($sql);
        $query->execute($args);
        foreach ($query->fetchAll() as $row) {
            $row['kind'] = $kind;
            $row['label'] = $label;
            $row['overdue'] = (int)$row['elapsed_minutes'] >= (int)$row['sla_hours'] * 60;
            $pending[] = $row;
        }
    }
    usort($pending, static fn($a,$b) => [$b['overdue'],$b['elapsed_minutes']] <=> [$a['overdue'],$a['elapsed_minutes']]);
    return $pending;
}

function workflow_system_audit(PDO $pdo, int $officeId, string $action, string $entity, int $id, array $details = []): void
{
    $query = $pdo->prepare('INSERT INTO audit_logs(office_id,action,entity_type,entity_id,details_json) VALUES(?,?,?,?,?)');
    $query->execute([$officeId,$action,$entity,$id,json_encode($details,JSON_THROW_ON_ERROR)]);
}

function send_workflow_email(PDO $pdo, array $config): int
{
    $smtp = $config['smtp'] ?? [];
    if (empty($smtp['host']) || empty($smtp['username']) || empty($smtp['password'])
        || !filter_var($smtp['from_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Workflow SMTP needs a host, account and sender address.');
    }
    foreach (['Exception','PHPMailer','SMTP'] as $class) {
        require_once ROOT.'/vendor/phpmailer/phpmailer/src/'.$class.'.php';
    }
    $query = $pdo->query("SELECT a.id,a.email_attempts,u.email,e.kind,e.record_id,e.level_no
                          FROM workflow_alerts a JOIN users u ON u.id=a.user_id
                          JOIN workflow_escalations e ON e.id=a.escalation_id
                          WHERE a.email_state='pending' AND a.email_next_at<=NOW() AND u.is_active=1
                          ORDER BY a.email_next_at,a.id LIMIT 25");
    $pending = $query->fetchAll();
    $update = $pdo->prepare('UPDATE workflow_alerts SET email_attempts=?,email_state=?,email_next_at=?,email_sent_at=? WHERE id=?');
    $sent = 0;
    foreach ($pending as $row) {
        $attempt = (int)$row['email_attempts']+1;
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = (string)$smtp['host'];
            $mail->Port = (int)($smtp['port'] ?? 587);
            $mail->Timeout = 8;
            $mail->SMTPAuth = true;
            $mail->Username = (string)$smtp['username'];
            $mail->Password = (string)$smtp['password'];
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->CharSet = 'UTF-8';
            $mail->setFrom((string)$smtp['from_email'],(string)($smtp['from_name'] ?? 'JCI JDP'));
            $mail->addAddress((string)$row['email']);
            $mail->Subject = 'JCI JDP workflow escalation';
            $mail->Body = (workflow_sources()[$row['kind']][0] ?? 'Workflow').' #'.$row['record_id'].
                ' reached escalation level '.$row['level_no'].'. Open the JCI JDP Workflow inbox to review it.';
            $mail->send();
            $update->execute([$attempt,'sent',null,date('Y-m-d H:i:s'),$row['id']]);
            $sent++;
        } catch (\PHPMailer\PHPMailer\Exception $error) {
            $retry = $attempt < 5;
            $update->execute([$attempt,$retry ? 'pending' : 'failed',
                $retry ? date('Y-m-d H:i:s',time()+300*2**($attempt-1)) : null,null,$row['id']]);
            error_log('Workflow email delivery failed for alert #'.$row['id']);
        }
    }
    return $sent;
}

function run_workflow_automation(PDO $pdo, array $config = []): array
{
    $name = 'jdp-workflow-'.substr(hash('sha256',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $guard = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $guard->execute([$name]);
    if (!(int)$guard->fetchColumn()) {
        return ['skipped'=>true,'alerts'=>0,'expired_delegations'=>0];
    }

    try {
        $procurementEmails = process_procurement_emails($pdo,$config);
        $pdo->beginTransaction();
        $ended = $pdo->query("SELECT d.id,u.office_id FROM procurement_delegations d JOIN users u ON u.id=d.delegator_id
                              WHERE d.status='approved' AND d.end_date<CURDATE() FOR UPDATE")->fetchAll();
        $finish = $pdo->prepare("UPDATE procurement_delegations SET status='expired' WHERE id=? AND status='approved'");
        foreach ($ended as $row) {
            $finish->execute([$row['id']]);
            workflow_system_audit($pdo,(int)$row['office_id'],'expire','procurement_delegation',(int)$row['id']);
        }
        $pdo->commit();

        $emailEnabled = !empty($config['workflow_smtp_enabled']) && enterprise_setting($pdo,'workflow_email','0')==='1';
        $smsEnabled = !empty($config['workflow_sms']['enabled']) && workflow_sms_configured($config)
            && enterprise_setting($pdo,'workflow_sms','0')==='1';
        $alerts = 0;
        $isEscalated = $pdo->prepare('SELECT id FROM workflow_escalations WHERE kind=? AND record_id=? AND cycle_at=? AND level_no=?');
        $insert = $pdo->prepare('INSERT INTO workflow_escalations(kind,record_id,office_id,cycle_at,level_no) VALUES(?,?,?,?,?)');
        $addAlert = $pdo->prepare(
            "INSERT INTO workflow_alerts(escalation_id,user_id,email_state,email_next_at,sms_state,sms_next_at)
             SELECT ?,u.id,?,?,IF(?=1 AND COALESCE(p.opted_in,0)=1,'pending','disabled'),
                    IF(?=1 AND COALESCE(p.opted_in,0)=1,NOW(),NULL)
             FROM users u LEFT JOIN workflow_sms_preferences p ON p.user_id=u.id WHERE u.id=?"
        );
        $roleRecipients = $pdo->prepare(
            "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id JOIN offices o ON o.id=u.office_id
             LEFT JOIN role_permissions rp ON rp.role_id=r.id AND rp.module_code=?
             WHERE u.role_id=? AND u.is_active=1 AND o.is_active=1 AND u.id<>COALESCE(?,0) AND (r.code='ADMIN' OR rp.can_view=1)
               AND (r.code IN ('ADMIN','HO_MANAGER','PROCUREMENT_HEAD','DIRECTOR')
                    OR (o.type='RO' AND o.id IN (?,?)) OR u.office_id=?)"
        );
        foreach (workflow_pending($pdo,null,false) as $row) {
            if (!$row['notify_enabled'] || !$row['overdue']) {
                continue;
            }
            $elapsedAfterSla = (int)$row['elapsed_minutes'] - (int)$row['sla_hours']*60;
            $reached = min(4,1+intdiv($elapsedAfterSla,(int)$row['interval_hours']*60));
            $module = workflow_sources()[$row['kind']][1];
            for ($level=1; $level<=$reached; $level++) {
                $key = [$row['kind'],$row['id'],$row['entered_at'],$level];
                $isEscalated->execute($key);
                if ($isEscalated->fetchColumn()) {
                    continue;
                }
                $roleId = (int)$row['level_'.$level.'_role'];
                if (!$roleId) {
                    continue;
                }
                $roleRecipients->execute([$module,$roleId,$row['created_by'],$row['office_id'],$row['region_id'],$row['office_id']]);
                $recipients = $roleRecipients->fetchAll(PDO::FETCH_COLUMN);
                if (!$recipients) {
                    continue;
                }
                $pdo->beginTransaction();
                $insert->execute([$row['kind'],$row['id'],$row['office_id'],$row['entered_at'],$level]);
                $escalationId = (int)$pdo->lastInsertId();
                foreach ($recipients as $recipient) {
                    $addAlert->execute([$escalationId,$emailEnabled ? 'pending' : 'disabled',$emailEnabled ? date('Y-m-d H:i:s') : null,
                        (int)$smsEnabled,(int)$smsEnabled,$recipient]);
                }
                workflow_system_audit($pdo,(int)$row['office_id'],'sla_escalation',$row['kind'],(int)$row['id'],
                    ['level'=>$level,'recipients'=>count($recipients),'pending_since'=>$row['entered_at']]);
                $pdo->commit();
                $alerts += count($recipients);
            }
        }
        $complianceAlerts = queue_vendor_compliance_alerts($pdo,date('Y-m-d'));
        $archived = copy_audit_archive($pdo);
        try {
            $siem = forward_siem_audit($pdo,$config);
        } catch (Throwable $error) {
            $siem = ['status'=>'error'];
            error_log('JCI SIEM forwarding failed: '.$error->getMessage());
        }
        try {
            $procurementDigest = run_procurement_digest($pdo,$config);
        } catch (Throwable $error) {
            $procurementDigest = ['status'=>'error'];
            error_log('JCI procurement digest failed: '.$error->getMessage());
        }
        $backupRows = 0;
        $backupError = false;
        try {
            $backupRows = export_audit_archive($pdo,$config);
        } catch (Throwable $error) {
            $backupError = true;
            error_log('JCI audit backup failed: '.$error->getMessage());
        }
        $emails = $emailEnabled ? send_workflow_email($pdo,$config) : 0;
        $sms = $smsEnabled ? dispatch_workflow_sms($pdo,$config) : 0;
        $deliveredSms = $smsEnabled ? refresh_workflow_sms_receipts($pdo,$config) : 0;
        $stats = ['skipped'=>false,'alerts'=>$alerts,'expired_delegations'=>count($ended),'emails_sent'=>$emails,'procurement_emails'=>$procurementEmails,'procurement_digest'=>$procurementDigest,'siem'=>$siem,'sms_accepted'=>$sms,'sms_delivered'=>$deliveredSms,'vendor_compliance_alerts'=>$complianceAlerts,'audit_archived'=>$archived,'audit_backed_up'=>$backupRows,'audit_backup_error'=>$backupError];
        $pdo->prepare("INSERT INTO enterprise_settings(setting_key,setting_value) VALUES('workflow_last_run',?)
                       ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
            ->execute([json_encode(['at'=>date(DATE_ATOM)]+$stats,JSON_THROW_ON_ERROR)]);
        return $stats;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$name]);
    }
}
