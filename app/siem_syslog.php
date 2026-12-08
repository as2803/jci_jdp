<?php
declare(strict_types=1);

function siem_syslog_frame(array $event,string $source): string
{
    $timestamp=(new DateTimeImmutable($event['created_at']))->format(DATE_RFC3339);
    $body=json_encode([
        'event_id'=>$source.':'.$event['audit_id'],'audit_id'=>(int)$event['audit_id'],
        'actor_id'=>$event['user_id'],'office_id'=>$event['office_id'],'action'=>$event['action'],
        'entity_type'=>$event['entity_type'],'entity_id'=>$event['entity_id'],'payload_sha256'=>$event['payload_sha256'],
    ],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    // RFC 5425 frames use octet counting, independent of the JSON encoding.
    $message="<134>1 $timestamp $source jci-jdp - audit - $body";
    return strlen($message).' '.$message;
}

function connect_siem_syslog(string $host,int $port,string $caFile)
{
    $options=['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host,'allow_self_signed'=>false];
    if ($caFile!=='') {
        if (!is_file($caFile) || !is_readable($caFile)) {
            throw new RuntimeException('The SIEM CA file could not be read.');
        }
        $options['cafile']=$caFile;
    }
    $context=stream_context_create(['ssl'=>$options]);
    $target=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6) ? '['.$host.']' : $host;
    $socket=@stream_socket_client('tls://'.$target.':'.$port,$errorCode,$error,5,STREAM_CLIENT_CONNECT,$context);
    if (!$socket) { throw new RuntimeException('Could not connect to the authenticated SIEM TLS receiver.'); }
    stream_set_timeout($socket,5);
    return $socket;
}

function send_siem_frame($socket,string $frame): void
{
    $offset=0;
    $length=strlen($frame);
    while ($offset<$length) {
        $written=@fwrite($socket,substr($frame,$offset));
        if (!$written || stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException('The SIEM connection ended while writing an event.');
        }
        $offset+=$written;
    }
    if (!fflush($socket)) { throw new RuntimeException('Could not flush the SIEM event.'); }
}

function forward_siem_audit(PDO $pdo,array $config,?callable $transport=null): array
{
    $options=$config['siem_syslog'] ?? [];
    if (empty($options['enabled'])) { return ['status'=>'disabled','sent'=>0]; }
    $host=(string)($options['host'] ?? '');
    $source=(string)($options['source'] ?? '');
    $port=filter_var($options['port'] ?? 6514,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
    if ((!filter_var($host,FILTER_VALIDATE_IP) && !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))
        || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9.-]{0,62}\z/',$source) || !$port) {
        throw new RuntimeException('Configure the SIEM host, port and a unique installation source name.');
    }

    // The workflow worker serializes delivery for an installation. A new receiver
    // gets its own cursor. Receivers can deduplicate by the stable event_id.
    $key='siem_cursor_'.substr(hash('sha256',strtolower($host).':'.$port.':'.$source),0,24);
    $cursor=(int)enterprise_setting($pdo,$key,'0');
    $query=$pdo->prepare('SELECT archive_seq,audit_id,user_id,office_id,action,entity_type,entity_id,created_at,payload_sha256
        FROM audit_archive WHERE archive_seq>? ORDER BY archive_seq LIMIT 100');
    $query->execute([$cursor]);
    $events=$query->fetchAll();
    if (!$events) { return ['status'=>'ready','sent'=>0,'cursor'=>$cursor]; }
    $socket=null;
    $sent=0;
    $deadline=microtime(true)+20;
    try {
        if ($transport===null) {
            $socket=connect_siem_syslog($host,$port,(string)($options['ca_file'] ?? ''));
            $transport=static fn(string $frame)=>send_siem_frame($socket,$frame);
        }
        foreach ($events as $event) {
            $transport(siem_syslog_frame($event,$source));
            $cursor=(int)$event['archive_seq'];
            ++$sent;
            if (microtime(true)>=$deadline) { break; }
        }
    } finally {
        if (is_resource($socket)) { fclose($socket); }
        if ($sent>0) { set_enterprise_setting($pdo,$key,(string)$cursor); }
    }
    return ['status'=>'sent','sent'=>$sent,'cursor'=>$cursor];
}
