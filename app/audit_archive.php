<?php
declare(strict_types=1);

function audit_archive_payload(string $alias, string $idColumn): string
{
    return "JSON_ARRAY($alias.$idColumn,$alias.user_id,$alias.office_id,$alias.action,$alias.entity_type,$alias.entity_id,
                       CAST($alias.details_json AS CHAR),$alias.ip_address,CAST($alias.created_at AS CHAR))";
}

function copy_audit_archive(PDO $pdo, int $limit = 500): int
{
    $limit = max(1,min(1000,$limit));
    $payload = audit_archive_payload('a','id');
    return $pdo->exec("INSERT INTO audit_archive(audit_id,user_id,office_id,action,entity_type,entity_id,details_json,ip_address,created_at,payload_sha256)
                      SELECT a.id,a.user_id,a.office_id,a.action,a.entity_type,a.entity_id,a.details_json,a.ip_address,a.created_at,SHA2($payload,256)
                      FROM audit_logs a LEFT JOIN audit_archive b ON b.audit_id=a.id
                      WHERE b.audit_id IS NULL ORDER BY a.id LIMIT $limit");
}

function audit_archive_check(PDO $pdo): array
{
    $payload = audit_archive_payload('b','audit_id');
    $row = $pdo->query("SELECT COUNT(*) AS archived,COALESCE(SUM(NOT (b.payload_sha256 <=> SHA2($payload,256))),0) AS mismatched
                       FROM audit_archive b")->fetch();
    return ['archived'=>(int)$row['archived'],'mismatched'=>(int)$row['mismatched']];
}

function seal_audit_backup(string $plain, string $label, OpenSSLAsymmetricKey $publicKey): array
{
    $secret = random_bytes(32);
    $nonce = random_bytes(12);
    $tag = '';
    $sealed = openssl_encrypt($plain,'aes-256-gcm',$secret,OPENSSL_RAW_DATA,$nonce,$tag,$label);
    if ($sealed===false || !openssl_public_encrypt($secret,$wrapped,$publicKey,OPENSSL_PKCS1_OAEP_PADDING)) {
        throw new RuntimeException('Audit backup encryption failed.');
    }
    return ['version'=>1,'label'=>$label,'key'=>base64_encode($wrapped),'nonce'=>base64_encode($nonce),
        'tag'=>base64_encode($tag),'ciphertext'=>base64_encode($sealed)];
}

function open_audit_backup(array $envelope, OpenSSLAsymmetricKey $privateKey): string
{
    if (($envelope['version'] ?? null)!==1 || !is_string($envelope['label'] ?? null)) {
        throw new RuntimeException('Unsupported audit backup format.');
    }
    $bytes = [];
    foreach (['key','nonce','tag','ciphertext'] as $field) {
        $value = $envelope[$field] ?? null;
        if (!is_string($value) || ($bytes[$field]=base64_decode($value,true))===false) {
            throw new RuntimeException('Invalid audit backup encoding.');
        }
    }
    if (strlen($bytes['nonce'])!==12 || strlen($bytes['tag'])!==16
        || !openssl_private_decrypt($bytes['key'],$secret,$privateKey,OPENSSL_PKCS1_OAEP_PADDING) || strlen($secret)!==32) {
        throw new RuntimeException('Could not unlock the audit backup.');
    }
    $plain = openssl_decrypt($bytes['ciphertext'],'aes-256-gcm',$secret,OPENSSL_RAW_DATA,$bytes['nonce'],$bytes['tag'],$envelope['label']);
    if ($plain===false) { throw new RuntimeException('Audit backup authentication failed.'); }
    return $plain;
}

function export_audit_archive(PDO $pdo, array $config): int
{
    $options = $config['audit_backup'] ?? [];
    if (empty($options['enabled'])) { return 0; }
    $directory = realpath((string)($options['directory'] ?? ''));
    $webRoot = realpath(dirname(ROOT));
    if (!$directory || !$webRoot || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('The audit backup directory must exist and be writable.');
    }
    $root = rtrim(str_replace('\\','/',$webRoot),'/').'/';
    $target = rtrim(str_replace('\\','/',$directory),'/').'/';
    if (str_starts_with(strtolower($target),strtolower($root))) {
        throw new RuntimeException('Use an audit backup directory outside the web root.');
    }
    $keyFile = (string)($options['public_key_file'] ?? '');
    $publicKey = is_file($keyFile) ? openssl_pkey_get_public('file://'.str_replace('\\','/',$keyFile)) : false;
    $info = $publicKey ? openssl_pkey_get_details($publicKey) : false;
    if (!$info || $info['type']!==OPENSSL_KEYTYPE_RSA || $info['bits']<2048) {
        throw new RuntimeException('Configure an RSA audit backup public key of at least 2048 bits.');
    }

    $id = substr(hash('sha256',$root.$target.$info['key'].($config['app_key'] ?? '')),0,24);
    $cursorKey = 'audit_backup_cursor_'.$id;
    $cursor = max(0,(int)enterprise_setting($pdo,$cursorKey,'0'));
    $query = $pdo->prepare('SELECT * FROM audit_archive WHERE archive_seq>? ORDER BY archive_seq LIMIT 500');
    $query->execute([$cursor]);
    $rows = $query->fetchAll();
    if (!$rows) { return 0; }
    $first = (int)$rows[0]['archive_seq'];
    $last = (int)$rows[count($rows)-1]['archive_seq'];
    $label = 'JCI JDP audit archive '.$id.' '.$first.'-'.$last;
    $plain = json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $envelope = json_encode(seal_audit_backup($plain,$label,$publicKey),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);

    $stem = $directory.DIRECTORY_SEPARATOR.'jdp-audit-'.$id.'-'.$first.'-'.$last.'-'.bin2hex(random_bytes(5));
    $partial = $stem.'.part';
    $complete = $stem.'.jdp-audit';
    $out = fopen($partial,'xb');
    if (!$out) { throw new RuntimeException('Could not start writing the audit backup.'); }
    try {
        if (fwrite($out,$envelope)!==strlen($envelope) || !fflush($out)) {
            throw new RuntimeException('Could not write the full audit backup.');
        }
        fclose($out);
        $out = null;
        if (!rename($partial,$complete)) { throw new RuntimeException('Could not publish the completed audit backup.'); }
        set_enterprise_setting($pdo,$cursorKey,(string)$last);
        return count($rows);
    } finally {
        if (is_resource($out)) { fclose($out); }
        if (is_file($partial)) { unlink($partial); }
    }
}
