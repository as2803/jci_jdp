<?php
declare(strict_types=1);

function procurement_digest_reports(PDO $pdo,DateTimeImmutable $day): array
{
    $date=$day->format('Y-m-d');
    $reports=[
        'pending-requisitions'=>['SELECT CONCAT("JDP-PR-",LPAD(r.id,5,"0")) reference,r.title,o.name office,u.name requester,
            r.status,r.estimated_amount,r.created_at FROM requisitions r JOIN offices o ON o.id=r.office_id
            JOIN users u ON u.id=r.created_by WHERE r.status="pending" ORDER BY r.created_at',[]],
        'pending-purchase-orders'=>['SELECT p.po_number,v.name vendor,o.name office,p.total_amount,p.status,p.order_date
            FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id
            WHERE p.status IN ("submitted","approved") ORDER BY p.order_date',[]],
        'released-vendor-spend'=>['SELECT v.vendor_code,v.name vendor,COUNT(p.id) released_orders,SUM(p.subtotal) taxable_spend,
            SUM(p.tax_amount) tax,SUM(p.total_amount) total_spend FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id
            WHERE p.status="released" AND p.order_date BETWEEN ? AND ? GROUP BY v.id,v.vendor_code,v.name
            ORDER BY total_spend DESC',[$day->format('Y-01-01'),$date]],
        'rfq-responses'=>['SELECT f.rfq_number,o.name office,f.response_due_date,COUNT(iv.vendor_id) invited,
            COALESCE(SUM(iv.invitation_status="responded"),0) responded,f.status FROM rfqs f JOIN offices o ON o.id=f.office_id
            LEFT JOIN rfq_vendors iv ON iv.rfq_id=f.id WHERE f.issue_date BETWEEN ? AND ?
            GROUP BY f.id,f.rfq_number,o.name,f.response_due_date,f.status ORDER BY f.issue_date DESC',[$day->format('Y-m-01'),$date]],
    ];
    $files=[];
    foreach ($reports as $name=>[$sql,$arguments]) {
        $query=$pdo->prepare($sql);
        $query->execute($arguments);
        $stream=fopen('php://memory','w+');
        try {
            $headers=[];
            for ($index=0;$index<$query->columnCount();$index++) {
                $headers[]=$query->getColumnMeta($index)['name'];
            }
            fputcsv($stream,$headers,',','"','');
            $count=0;
            while ($row=$query->fetch(PDO::FETCH_NUM)) {
                $row=array_map(static fn($value)=>is_string($value) && preg_match('/^\s*[=+@-]/',$value)
                    && !is_numeric($value) ? "'".$value : $value,$row);
                fputcsv($stream,$row,',','"','');
                ++$count;
            }
            rewind($stream);
            $files[$name.'.csv']=['rows'=>$count,'data'=>stream_get_contents($stream)];
        } finally {
            fclose($stream);
        }
    }
    return $files;
}

function send_procurement_digest_smtp(string $recipient,array $reports,array $config,string $date,string $id): void
{
    foreach (['Exception','PHPMailer','SMTP'] as $class) {
        require_once ROOT.'/vendor/phpmailer/phpmailer/src/'.$class.'.php';
    }
    $smtp=$config['smtp'] ?? [];
    if (empty($smtp['host']) || empty($smtp['username']) || empty($smtp['password'])
        || !filter_var($smtp['from_email'] ?? '',FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('SMTP configuration is incomplete.');
    }
    $mail=new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host=(string)$smtp['host'];
    $mail->Port=(int)($smtp['port'] ?? 587);
    $mail->Timeout=8;
    $mail->SMTPAuth=true;
    $mail->Username=(string)$smtp['username'];
    $mail->Password=(string)$smtp['password'];
    $mail->SMTPSecure=\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->CharSet='UTF-8';
    $mail->setFrom($smtp['from_email'],$smtp['from_name'] ?? 'JCI JDP');
    $mail->addAddress($recipient);
    $mail->MessageID='<jci-proc-report-'.$id.strrchr($smtp['from_email'],'@').'>';
    $mail->Subject='JCI Procurement Reports '.$date;
    $mail->Body='The scheduled procurement reports as of '.$date.' are attached as CSV files.';
    foreach ($reports as $name=>$file) {
        $mail->addStringAttachment($file['data'],$name,'base64','text/csv');
    }
    $mail->send();
}

function run_procurement_digest(PDO $pdo,array $config,bool $manual=false,?DateTimeImmutable $now=null,
    ?callable $transport=null): array
{
    if (!$manual && empty($config['procurement_report_enabled'])) {
        return ['status'=>'disabled','sent'=>0];
    }
    $recipients=[];
    foreach ($config['procurement_report_recipients'] ?? [] as $raw) {
        if (!is_string($raw) || !filter_var(trim($raw),FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A configured procurement report recipient is invalid.');
        }
        $recipients[strtolower(trim($raw))]=trim($raw);
    }
    if (!$recipients) { return ['status'=>'needs_recipients','sent'=>0]; }
    $time=$config['procurement_report_time'] ?? '09:00';
    if (!is_string($time) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/',$time)) {
        throw new RuntimeException('Enter a procurement report time in HH:MM format.');
    }
    $now??=new DateTimeImmutable();
    $day=$now->format('Y-m-d');
    if (!$manual && $now->format('H:i')<$time) { return ['status'=>'scheduled','sent'=>0,'date'=>$day]; }

    $lockName='jdp-digest-'.substr(hash('sha256',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()),0,32);
    $lock=$pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if (!(int)$lock->fetchColumn()) { return ['status'=>'busy','sent'=>0,'date'=>$day]; }
    try {
        $key='procurement_digest_state';
        $state=json_decode(enterprise_setting($pdo,$key,'{}'),true);
        $delivery=($state['date'] ?? null)===$day ? $state['delivery'] : [];
        $transport??='send_procurement_digest_smtp';
        $reports=null;
        $deadline=microtime(true)+30;
        foreach ($recipients as $address=>$recipient) {
            $id=hash('sha256',$address);
            $record=$delivery[$id] ?? ['attempts'=>0,'status'=>'pending','next'=>0];
            if ($record['status']!=='pending' || $record['next']>$now->getTimestamp()) {
                continue;
            }
            $reports??=procurement_digest_reports($pdo,$now);
            ++$record['attempts'];
            try {
                $messageId=substr(hash_hmac('sha256',$day.':'.$id,$config['app_key']),0,30);
                $transport($recipient,$reports,$config,$day,$messageId);
                $record['status']='sent';
                $record['next']=0;
            } catch (Throwable $error) {
                $record['status']=$record['attempts']<5 ? 'pending' : 'failed';
                $record['next']=$now->getTimestamp()+300*2**($record['attempts']-1);
                error_log('JCI procurement digest mail was not accepted for '.$day.' ('.get_class($error).').');
            }
            $delivery[$id]=$record;
            set_enterprise_setting($pdo,$key,json_encode(['date'=>$day,'delivery'=>$delivery],JSON_THROW_ON_ERROR));
            if (microtime(true)>=$deadline) { break; }
        }
        $stats=['date'=>$day,'sent'=>0,'failed'=>0,'pending'=>0];
        foreach (array_keys($recipients) as $address) {
            $status=$delivery[hash('sha256',$address)]['status'] ?? 'pending';
            ++$stats[$status];
        }
        $stats['status']=$stats['pending'] ? 'pending' : ($stats['failed'] ? 'failed' : 'complete');
        return $stats;
    } finally {
        $release=$pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
