<?php
declare(strict_types=1);

function workflow_sms_configured(array $config): bool
{
    $sms = $config['workflow_sms'] ?? [];
    return !empty($sms['enabled'])
        && preg_match('/\AAC[0-9a-f]{32}\z/i',(string)($sms['account_sid'] ?? '')) === 1
        && preg_match('/\ASK[0-9a-f]{32}\z/i',(string)($sms['api_key_sid'] ?? '')) === 1
        && !empty($sms['api_key_secret'])
        && preg_match('/\AMG[0-9a-f]{32}\z/i',(string)($sms['messaging_service_sid'] ?? '')) === 1;
}

function workflow_sms_request(array $options, string $phone): array
{
    if (!function_exists('curl_init')) {
        return ['state'=>'failed','provider_id'=>null];
    }
    $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/'.$options['account_sid'].'/Messages.json';
    $handle = curl_init($endpoint);
    curl_setopt_array($handle,[
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>http_build_query([
            'To'=>$phone,'MessagingServiceSid'=>$options['messaging_service_sid'],
            'Body'=>'A JCI JDP workflow escalation needs your attention. Sign in to JCI JDP to review it.'
        ]),
        CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
        CURLOPT_USERPWD=>$options['api_key_sid'].':'.$options['api_key_secret'],
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>4,
        CURLOPT_TIMEOUT=>10,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
    ]);
    try {
        $body = curl_exec($handle);
        $status = (int)curl_getinfo($handle,CURLINFO_HTTP_CODE);
        if ($body === false) {
            // An ambiguous timeout after transmission may have submitted a chargeable message.
            return ['state'=>curl_errno($handle)===CURLE_COULDNT_CONNECT ? 'retry' : 'uncertain','provider_id'=>null];
        }
        if ($status===429) {
            return ['state'=>'retry','provider_id'=>null];
        }
        $response = json_decode($body,true);
        $id = is_array($response) ? ($response['sid'] ?? null) : null;
        if ($status===201 && is_string($id) && preg_match('/\ASM[0-9a-f]{32}\z/i',$id)) {
            return ['state'=>'accepted','provider_id'=>$id];
        }
        return ['state'=>$status>=500 || $status===201 ? 'uncertain' : 'failed','provider_id'=>null];
    } finally {
        curl_close($handle);
    }
}

function save_workflow_sms_preference(PDO $pdo, int $userId, array $input): void
{
    $enabled = isset($input['sms_opt_in']);
    $phone = $input['sms_number'] ?? '';
    if ($enabled && (!is_string($phone) || !preg_match('/\A\+[1-9][0-9]{7,14}\z/',trim($phone)))) {
        throw new DomainException('Enter your mobile number with the country code, such as +919876543210.');
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO workflow_sms_preferences(user_id,phone_number,opted_in) VALUES(?,?,?)
                       ON DUPLICATE KEY UPDATE phone_number=VALUES(phone_number),opted_in=VALUES(opted_in)')
            ->execute([$userId,$enabled ? trim($phone) : null,(int)$enabled]);
        if (!$enabled) {
            $pdo->prepare("UPDATE workflow_alerts SET sms_state='disabled',sms_next_at=NULL WHERE user_id=? AND sms_state='pending'")
                ->execute([$userId]);
        }
        audit($pdo,$enabled ? 'workflow_sms_opt_in' : 'workflow_sms_opt_out','workflow_notification',null);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function dispatch_workflow_sms(PDO $pdo, array $config, ?callable $deliver = null): int
{
    if (!workflow_sms_configured($config)) { return 0; }
    $deliver ??= 'workflow_sms_request';
    $rows = $pdo->query("SELECT a.id,a.sms_attempts,p.phone_number
                         FROM workflow_alerts a JOIN users u ON u.id=a.user_id
                         JOIN workflow_sms_preferences p ON p.user_id=a.user_id
                         WHERE a.sms_state='pending' AND a.sms_next_at<=NOW() AND u.is_active=1 AND p.opted_in=1
                         ORDER BY a.sms_next_at,a.id LIMIT 10")->fetchAll();
    $claim = $pdo->prepare("UPDATE workflow_alerts a JOIN workflow_sms_preferences p ON p.user_id=a.user_id
                            JOIN users u ON u.id=a.user_id
                            SET a.sms_state='uncertain',a.sms_attempts=a.sms_attempts+1,a.sms_next_at=NULL
                            WHERE a.id=? AND a.sms_state='pending' AND p.opted_in=1 AND p.phone_number=? AND u.is_active=1");
    $save = $pdo->prepare("UPDATE workflow_alerts SET sms_state=?,sms_next_at=?,sms_provider_id=? WHERE id=?");
    $accepted = 0;
    foreach ($rows as $row) {
        $claim->execute([$row['id'],$row['phone_number']]);
        if ($claim->rowCount()!==1) { continue; }
        $result = $deliver($config['workflow_sms'],$row['phone_number']);
        $state = $result['state'];
        $retry = $state==='retry' && (int)$row['sms_attempts']<4;
        $save->execute([$retry ? 'pending' : ($state==='retry' ? 'failed' : $state),
            $retry ? date('Y-m-d H:i:s',time()+300*2**(int)$row['sms_attempts']) : ($state==='accepted' ? date('Y-m-d H:i:s',time()+300) : null),
            $result['provider_id'],$row['id']]);
        if ($state==='accepted') { $accepted++; }
    }
    return $accepted;
}

function workflow_sms_receipt(array $options, string $providerId): string
{
    if (!function_exists('curl_init') || !preg_match('/\ASM[0-9a-f]{32}\z/i',$providerId)) {
        return 'uncertain';
    }
    $endpoint='https://api.twilio.com/2010-04-01/Accounts/'.$options['account_sid'].'/Messages/'.$providerId.'.json';
    $request=curl_init($endpoint);
    curl_setopt_array($request,[
        CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
        CURLOPT_USERPWD=>$options['api_key_sid'].':'.$options['api_key_secret'],
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>8,
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2
    ]);
    try {
        $body=curl_exec($request);
        if ($body===false || (int)curl_getinfo($request,CURLINFO_HTTP_CODE)!==200) {
            return 'accepted';
        }
        $response=json_decode($body,true);
        return match ($response['status'] ?? '') {
            'delivered'=>'delivered',
            'failed','undelivered','canceled'=>'undelivered',
            default=>'accepted',
        };
    } finally { curl_close($request); }
}

function refresh_workflow_sms_receipts(PDO $pdo, array $config, ?callable $lookup = null): int
{
    if (!workflow_sms_configured($config)) { return 0; }
    $lookup ??= 'workflow_sms_receipt';
    $rows=$pdo->query("SELECT a.id,a.sms_provider_id,TIMESTAMPDIFF(HOUR,e.created_at,NOW()) AS hours_elapsed
                       FROM workflow_alerts a JOIN workflow_escalations e ON e.id=a.escalation_id
                       WHERE a.sms_state='accepted' AND a.sms_next_at<=NOW()
                       ORDER BY a.sms_next_at,a.id LIMIT 10")->fetchAll();
    $write=$pdo->prepare("UPDATE workflow_alerts SET sms_state=?,sms_next_at=? WHERE id=? AND sms_state='accepted'");
    $delivered=0;
    foreach ($rows as $row) {
        $state=$lookup($config['workflow_sms'],(string)$row['sms_provider_id']);
        if ($state==='accepted' && (int)$row['hours_elapsed']>=72) { $state='uncertain'; }
        $write->execute([$state,$state==='accepted' ? date('Y-m-d H:i:s',time()+900) : null,$row['id']]);
        if ($state==='delivered') { $delivered++; }
    }
    return $delivered;
}
