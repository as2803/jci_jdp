<?php
declare(strict_types=1);

const PROCUREMENT_EMAIL_MAX_ATTEMPTS = 5;

final class ProcurementEmailFailure extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}

function procurement_email_po_token(int $poId, int $revision, string $key): string
{
    return hash_hmac('sha256',"jci-po-ack:$poId:$revision",$key);
}

// Call while holding the related RFQ or purchase order lock.
function queue_procurement_email(PDO $pdo,string $kind,int $sourceId,int $vendorId,
    int $revision=0,?string $reason=null,bool $resend=false): bool
{
    $query=$pdo->prepare('SELECT id,status FROM procurement_emails
        WHERE kind=? AND source_id=? AND vendor_id=? AND revision=? FOR UPDATE');
    $query->execute([$kind,$sourceId,$vendorId,$revision]);
    $existing=$query->fetch();
    if (!$existing) {
        $pdo->prepare('INSERT INTO procurement_emails(kind,source_id,vendor_id,revision,reason,next_attempt_at)
            VALUES(?,?,?,?,?,NOW())')->execute([$kind,$sourceId,$vendorId,$revision,$reason]);
        return true;
    }
    if (!in_array($existing['status'],$resend ? ['failed','sent'] : ['failed'],true)) {
        return false;
    }
    return retry_procurement_email($pdo,(int)$existing['id'],$resend);
}

function retry_procurement_email(PDO $pdo,int $id,bool $resend=false): bool
{
    $query=$pdo->prepare("UPDATE procurement_emails SET status='pending',attempts=0,next_attempt_at=NOW(),
        last_error=NULL,sent_at=NULL,send_cycle=send_cycle+1
        WHERE id=? AND (status='failed' OR (?=1 AND status='sent'))");
    $query->execute([$id,(int)$resend]);
    return $query->rowCount()===1;
}

function can_retry_procurement_po_email(string $kind): bool
{
    return can('ADMIN','HO_MANAGER','RO_MANAGER','PROCUREMENT_HEAD','DIRECTOR')
        && can_access('procurement',$kind==='po_release' ? 'approve' : 'create');
}

function retry_procurement_po_email(PDO $pdo,int $poId,string $kind): void
{
    $pdo->beginTransaction();
    try {
        $order=procurement_email_source($pdo,$kind,$poId);
        if (!$order || $order['status']!==($kind==='po_release' ? 'released' : 'cancelled')) {
            throw new DomainException('This purchase order notice is no longer current.');
        }
        $query=$pdo->prepare('SELECT id FROM procurement_emails WHERE kind=? AND source_id=? AND vendor_id=? AND revision=?');
        $query->execute([$kind,$poId,$order['vendor_id'],$order['revision']]);
        $id=(int)$query->fetchColumn();
        if (!$id || !retry_procurement_email($pdo,$id)) {
            throw new DomainException('Only a failed email can be queued again.');
        }
        audit($pdo,'retry_supplier_email','purchase_order',$poId,['kind'=>$kind,'email_id'=>$id]);
        $pdo->commit();
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

function queue_procurement_invitations(PDO $pdo,int $rfqId,bool $resend): int
{
    $pdo->beginTransaction();
    try {
        $rfq=lock_procurement_rfq($pdo,$rfqId);
        if (!rfq_accepts_responses($rfq,date('Y-m-d'))) {
            throw new DomainException('Invitations can be queued until the response deadline.');
        }
        $query=$pdo->prepare("SELECT i.vendor_id FROM rfq_vendors i JOIN vendors v ON v.id=i.vendor_id
            JOIN rfq_vendor_portal_tokens t ON t.rfq_id=i.rfq_id AND t.vendor_id=i.vendor_id
            WHERE i.rfq_id=? AND i.invitation_status='invited' AND t.used_at IS NULL AND v.active=1 AND v.blacklisted=0");
        $query->execute([$rfqId]);
        $queued=0;
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $vendorId) {
            $queued+=(int)queue_procurement_email($pdo,'rfq_invitation',$rfqId,(int)$vendorId,0,null,$resend);
        }
        if ($queued>0) {
            audit($pdo,'queue_supplier_email','rfq',$rfqId,['messages'=>$queued]);
        }
        $pdo->commit();
        return $queued;
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

function procurement_email_source(PDO $pdo,string $kind,int $id): ?array
{
    $table=$kind==='rfq_invitation' ? 'rfqs' : 'purchase_orders';
    $query=$pdo->prepare("SELECT * FROM $table WHERE id=? FOR UPDATE");
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

function procurement_email_message(PDO $pdo,array $row,?array $source,array $config): ?array
{
    $rfq=$row['kind']==='rfq_invitation';
    $release=$row['kind']==='po_release';
    if (!$source || ($rfq && !rfq_accepts_responses($source,date('Y-m-d')))
        || (!$rfq && ((int)$source['revision']!==(int)$row['revision']
            || (int)$source['vendor_id']!==(int)$row['vendor_id']
            || $source['status']!==($release ? 'released' : 'cancelled')))) {
        return null;
    }
    if ($rfq) {
        $query=$pdo->prepare('SELECT t.id,t.created_at,t.used_at,i.invitation_status
            FROM rfq_vendor_portal_tokens t JOIN rfq_vendors i USING(rfq_id,vendor_id)
            WHERE t.rfq_id=? AND t.vendor_id=?');
        $query->execute([$source['id'],$row['vendor_id']]);
        $invitation=$query->fetch();
        if (!$invitation || $invitation['used_at'] || $invitation['invitation_status']!=='invited') {
            return null;
        }
    } elseif ($release) {
        $query=$pdo->prepare("SELECT token_hash FROM purchase_order_supplier_acknowledgements
            WHERE purchase_order_id=? AND status='pending' AND expires_at>NOW() FOR UPDATE");
        $query->execute([$source['id']]);
        $hash=$query->fetchColumn();
        if (!$hash) {
            return null;
        }
        $token=procurement_email_po_token((int)$source['id'],(int)$source['revision'],$config['app_key']);
        if (!hash_equals($hash,hash('sha256',$token))) {
            throw new ProcurementEmailFailure('The acknowledgement link key changed. Contact an administrator.');
        }
    }

    $query=$pdo->prepare('SELECT name,email,active,blacklisted FROM vendors WHERE id=?');
    $query->execute([$row['vendor_id']]);
    $vendor=$query->fetch();
    if (!$vendor || ($rfq && (!$vendor['active'] || $vendor['blacklisted']))) {
        return null;
    }
    if (!filter_var($vendor['email'],FILTER_VALIDATE_EMAIL)) {
        throw new ProcurementEmailFailure('The supplier needs a valid email address.');
    }

    if ($rfq) {
        $identity=implode(':',['jci-rfq-invitation',$source['id'],$row['vendor_id'],$invitation['id'],$invitation['created_at']]);
        $token=hash_hmac('sha256',$identity,$config['app_key']);
        $link=procurement_email_portal_link($config,'supplier-quote',$token);
        $pdo->prepare('UPDATE rfq_vendor_portal_tokens SET token_hash=?,expires_at=? WHERE id=?')
            ->execute([hash('sha256',$token),$source['response_due_date'].' 23:59:59',$invitation['id']]);
        $label=$source['is_tender'] ? 'Tender' : 'Request for Quotation';
        $subject='JCI '.$label.' '.$source['rfq_number'];
        $body="JCI invites {$vendor['name']} to respond to {$source['rfq_number']}.\n"
            ."Response deadline {$source['response_due_date']} at 23:59 IST.\n"
            ."Review the request and submit your quotation: $link\nThis private link accepts one response.";
    } elseif ($release) {
        $link=procurement_email_portal_link($config,'supplier-po-ack',$token);
        $subject='JCI Purchase Order '.$source['po_number'];
        $amount=number_format((float)$source['total_amount'],2);
        $body="JCI has released purchase order {$source['po_number']} (revision {$source['revision']}).\n"
            ."Total: INR $amount\nAcknowledge or decline: $link\n";
    } else {
        $subject='Cancellation of JCI Purchase Order '.$source['po_number'];
        $body="JCI has cancelled purchase order {$source['po_number']}.\nReason: {$row['reason']}";
    }
    return ['email'=>$vendor['email'],'name'=>$vendor['name'],'subject'=>$subject,'body'=>$body];
}

function procurement_email_portal_link(array $config,string $route,string $token): string
{
    $origin=trim($config['procurement_supplier_url'] ?? '') ?: trim($config['base_url'] ?? '');
    $parts=parse_url($origin);
    $host=strtolower($parts['host'] ?? '');
    if (!in_array($parts['scheme'] ?? '',['http','https'],true) || $host===''
        || $host==='localhost' || str_starts_with($host,'127.') || $host==='[::1]'
        || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
        throw new ProcurementEmailFailure('Configure a supplier-accessible portal URL.');
    }
    return rtrim($origin,'/').'/'.$route.'?token='.$token;
}


function send_procurement_email_smtp(array $message,array $config,string $messageId): void
{
    $smtp=$config['smtp'] ?? [];
    if (empty($smtp['host']) || empty($smtp['username']) || empty($smtp['password'])
        || !filter_var($smtp['from_email'] ?? '',FILTER_VALIDATE_EMAIL)) {
        throw new ProcurementEmailFailure('SMTP host, credentials and sender address must be configured.');
    }
    foreach (['Exception','PHPMailer','SMTP'] as $class) {
        require_once ROOT.'/vendor/phpmailer/phpmailer/src/'.$class.'.php';
    }
    // Keep the rejection code when PHPMailer closes or resets the SMTP connection.
    $connection=new class extends \PHPMailer\PHPMailer\SMTP {
        public int $failureCode=0;

        protected function setError($message,$detail='',$smtp_code='',$smtp_code_ex='')
        {
            parent::setError($message,$detail,$smtp_code,$smtp_code_ex);
            if ((int)$smtp_code>=400 && (int)$smtp_code<600) {
                $this->failureCode=(int)$smtp_code;
            }
        }
    };
    $connection->Timelimit=8;
    $mail=new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->setSMTPInstance($connection);
    $mail->Host=(string)$smtp['host'];
    $mail->Port=(int)($smtp['port'] ?? 587);
    $mail->Timeout=8;
    $mail->SMTPAuth=true;
    $mail->Username=(string)$smtp['username'];
    $mail->Password=(string)$smtp['password'];
    $mail->SMTPSecure=\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->CharSet='UTF-8';
    $mail->MessageID='<'.$messageId.strrchr($smtp['from_email'],'@').'>';
    try {
        $mail->setFrom($smtp['from_email'],$smtp['from_name'] ?? 'JCI JDP');
        $mail->addAddress($message['email'],$message['name']);
        $mail->Subject=$message['subject'];
        $mail->Body=$message['body'];
        $mail->send();
    } catch (\PHPMailer\PHPMailer\Exception $error) {
        $code=$connection->failureCode;
        if ($code>=500) {
            throw new ProcurementEmailFailure("The mail server rejected the message (SMTP $code).");
        }
        throw new ProcurementEmailFailure(
            $code ? "The mail server returned a temporary error (SMTP $code)." : 'The mail server could not accept the message. Check SMTP.',
            true);
    }
}

function process_procurement_email(PDO $pdo,array $candidate,array $config,callable $transport): string
{
    $pdo->beginTransaction();
    try {
        // Lock in the same order as queueing and PO state changes. Hold through
        // the bounded send so a worker cannot email a concurrently cancelled PO.
        $source=procurement_email_source($pdo,$candidate['kind'],(int)$candidate['source_id']);
        $query=$pdo->prepare("SELECT * FROM procurement_emails WHERE id=? AND status='pending'
            AND next_attempt_at<=NOW() FOR UPDATE");
        $query->execute([$candidate['id']]);
        $row=$query->fetch();
        if (!$row) {
            $pdo->commit();
            return 'unchanged';
        }

        $status='sent';
        $error=null;
        $delay=null;
        $attempts=(int)$row['attempts'];
        try {
            $message=procurement_email_message($pdo,$row,$source,$config);
            if (!$message) {
                $status='skipped';
                $error='The invitation or order notice is no longer current.';
            } else {
                ++$attempts;
                $identity=hash_hmac('sha256',$row['id'].':'.$row['send_cycle'],$config['app_key']);
                $transport($message,$config,'jci-procurement-'.substr($identity,0,32));
                if ($row['kind']==='po_release') {
                    $pdo->prepare('UPDATE purchase_order_supplier_acknowledgements SET sent_at=NOW()
                        WHERE purchase_order_id=?')->execute([$row['source_id']]);
                }
            }
        } catch (ProcurementEmailFailure $failure) {
            $error=$failure->getMessage();
            $retry=$failure->retryable && $attempts<PROCUREMENT_EMAIL_MAX_ATTEMPTS;
            $status=$retry ? 'pending' : 'failed';
            $delay=$retry ? 300 * 2 ** ($attempts-1) : null;
        }
        $pdo->prepare("UPDATE procurement_emails SET status=?,attempts=?,last_error=?,
            next_attempt_at=TIMESTAMPADD(SECOND,?,NOW()),sent_at=IF(?='sent',NOW(),NULL) WHERE id=?")
            ->execute([$status,$attempts,$error,$delay,$status,$row['id']]);
        $pdo->commit();
        return $status;
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

function process_procurement_emails(PDO $pdo,array $config,?callable $transport=null): array
{
    $transport??='send_procurement_email_smtp';
    $counts=['pending'=>0,'sent'=>0,'failed'=>0,'skipped'=>0,'unchanged'=>0,'errors'=>0];
    $due=$pdo->query("SELECT id,kind,source_id FROM procurement_emails WHERE status='pending'
        AND next_attempt_at<=NOW() ORDER BY next_attempt_at,id LIMIT 25")->fetchAll();
    foreach ($due as $candidate) {
        try {
            $result=process_procurement_email($pdo,$candidate,$config,$transport);
            ++$counts[$result];
        } catch (Throwable $error) {
            ++$counts['errors'];
            error_log('Unable to process procurement email #'.$candidate['id'].' ('.get_class($error).').');
        }
    }
    return $counts;
}
