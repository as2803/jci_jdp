<?php
declare(strict_types=1);

const JDP_DATABASE_BACKUP_LIMIT = 64 * 1024 * 1024;

function database_recovery_pdo(array $db,?string $database=null): PDO
{
    $name=$database===null ? '' : ';dbname='.$database;
    return new PDO("mysql:host={$db['host']};port={$db['port']};charset={$db['charset']}".$name,
        $db['user'],$db['password'],[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,
        ]);
}

function database_recovery_tables(PDO $pdo,string $database): array
{
    $query=$pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");
    $query->execute([$database]);
    return $query->fetchAll(PDO::FETCH_COLUMN);
}

function database_recovery_client(array $config,string $tool,array $args,?string $input=null): string
{
    $directory=$config['database_recovery']['mysql_bin'] ?? dirname(PHP_BINARY,2).DIRECTORY_SEPARATOR.'mysql'.DIRECTORY_SEPARATOR.'bin';
    $executable=realpath(rtrim($directory,'\\/').DIRECTORY_SEPARATOR.$tool.(PHP_OS_FAMILY==='Windows' ? '.exe' : ''));
    if (!$executable || !is_file($executable)) { throw new RuntimeException("MariaDB $tool executable unavailable."); }
    $db=$config['db'];
    $command=[$executable,'--no-defaults','--protocol=tcp','--host='.$db['host'],'--port='.$db['port'],
        '--user='.$db['user'],'--default-character-set='.$db['charset'],...$args];
    $environment=getenv();
    $environment['MYSQL_PWD']=(string)$db['password'];
    $discard=PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
    $process=proc_open($command,[
        0=>$input===null ? ['file',$discard,'r'] : ['pipe','r'],
        1=>$input===null ? ['pipe','w'] : ['file',$discard,'w'],
        2=>['file',$discard,'w'],
    ],$pipes,null,$environment,['bypass_shell'=>true]);
    if (!is_resource($process)) { throw new RuntimeException("Could not start MariaDB $tool."); }
    $result='';
    try {
        if ($input===null) {
            while (!feof($pipes[1])) {
                $chunk=fread($pipes[1],65536);
                if ($chunk===false) { throw new RuntimeException('Could not read MariaDB backup output.'); }
                $result.=$chunk;
                if (strlen($result)>JDP_DATABASE_BACKUP_LIMIT) {
                    throw new RuntimeException('The database dump exceeds the 64 MiB limit for this backup tool.');
                }
            }
            fclose($pipes[1]);
        } else {
            $offset=0;
            while ($offset<strlen($input)) {
                $written=@fwrite($pipes[0],substr($input,$offset,65536));
                if (!$written) { throw new RuntimeException('MariaDB stopped reading the restore input.'); }
                $offset+=$written;
            }
            fclose($pipes[0]);
        }
    } catch (Throwable $error) {
        proc_terminate($process);
        throw $error;
    } finally {
        foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        $status=proc_close($process);
    }
    if ($status!==0 || ($input===null && $result==='')) {
        throw new RuntimeException("MariaDB $tool exited unsuccessfully. Check database privileges and connectivity.");
    }
    return $result;
}

function database_recovery_key(string $file,bool $private): OpenSSLAsymmetricKey
{
    $path=realpath($file);
    $pem=$path && is_file($path) ? file_get_contents($path,false,null,0,1024*1024) : false;
    $key=$pem ? ($private ? openssl_pkey_get_private($pem) : openssl_pkey_get_public($pem)) : false;
    $info=$key ? openssl_pkey_get_details($key) : false;
    if (!$info || $info['type']!==OPENSSL_KEYTYPE_RSA || $info['bits']<2048) {
        throw new RuntimeException('Use a readable RSA key of at least 2048 bits.');
    }
    return $key;
}

function create_database_recovery_backup(array $config,string $output,string $publicKey): array
{
    $directory=realpath(dirname($output));
    $webRoot=realpath(dirname(ROOT));
    $normalized=static fn(string $path)=>strtolower(rtrim(str_replace('\\','/',$path),'/')).'/';
    if (!$directory || !$webRoot || !is_dir($directory) || !is_writable($directory)
        || str_starts_with($normalized($directory),$normalized($webRoot))
        || !str_ends_with(strtolower($output),'.jdp-db')) {
        throw new RuntimeException('Choose a writable .jdp-db file outside the web root.');
    }
    $key=database_recovery_key($publicKey,false);
    $database=$config['db']['name'];
    $pdo=database_recovery_pdo($config['db'],$database);
    $tables=database_recovery_tables($pdo,$database);
    if (!$tables) { throw new RuntimeException('The source database has no tables to back up.'); }
    $dump=database_recovery_client($config,'mysqldump',[
        '--single-transaction','--skip-lock-tables','--skip-add-locks','--skip-add-drop-table',
        '--hex-blob','--triggers','--skip-events','--',$database,
    ]);
    $meta=['version'=>1,'database'=>$database,'created_at'=>date(DATE_ATOM),'tables'=>$tables,'sha256'=>hash('sha256',$dump)];
    $payload=json_encode($meta,JSON_THROW_ON_ERROR)."\n".$dump;
    $authenticated=hash_hmac('sha256',$payload,$config['app_key'])."\n".$payload;
    $envelope=json_encode(seal_audit_backup($authenticated,'JCI JDP database backup',$key),JSON_THROW_ON_ERROR);
    $file=@fopen($directory.DIRECTORY_SEPARATOR.basename($output),'xb');
    if (!$file) { throw new RuntimeException('Could not create the backup file. Choose a new filename.'); }
    $saved=false;
    try {
        $saved=fwrite($file,$envelope)===strlen($envelope) && fflush($file);
    } finally {
        fclose($file);
        if (!$saved) { unlink($directory.DIRECTORY_SEPARATOR.basename($output)); }
    }
    if (!$saved) { throw new RuntimeException('Could not save the full encrypted backup.'); }
    return ['status'=>'backed_up','tables'=>count($tables),'created_at'=>$meta['created_at'],'sql_bytes'=>strlen($dump)];
}

function read_database_recovery_backup(array $config,string $file,string $privateKey): array
{
    if (!is_file($file) || filesize($file)>2*JDP_DATABASE_BACKUP_LIMIT+65536) {
        throw new RuntimeException('The encrypted database backup is missing or too large.');
    }
    $envelope=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    if (!is_array($envelope) || ($envelope['label'] ?? null)!=='JCI JDP database backup') {
        throw new RuntimeException('This file is not a JCI JDP database backup.');
    }
    $plain=open_audit_backup($envelope,database_recovery_key($privateKey,true));
    [$signature,$scope,$dump]=array_pad(explode("\n",$plain,3),3,null);
    if ($dump===null || !hash_equals(hash_hmac('sha256',$scope."\n".$dump,$config['app_key']),$signature)) {
        throw new RuntimeException('The backup signature does not match this installation.');
    }
    $metadata=json_decode($scope,true,512,JSON_THROW_ON_ERROR);
    if (($metadata['version'] ?? null)!==1 || ($metadata['database'] ?? null)!==$config['db']['name']
        || !is_array($metadata['tables'] ?? null) || !$metadata['tables']
        || !hash_equals($metadata['sha256'] ?? '',hash('sha256',$dump))) {
        throw new RuntimeException('The backup inventory or checksum is invalid.');
    }
    return [$metadata,$dump];
}

function drill_database_recovery(array $config,string $file,string $privateKey): array
{
    [$metadata,$dump]=read_database_recovery_backup($config,$file,$privateKey);
    $scratch='jci_drill_'.bin2hex(random_bytes(10));
    $server=database_recovery_pdo($config['db']);
    $server->exec('CREATE DATABASE '.$scratch.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    try {
        database_recovery_client($config,'mysql',['--binary-mode','--database='.$scratch],$dump);
        $tables=database_recovery_tables($server,$scratch);
        if ($tables!==$metadata['tables']) { throw new RuntimeException('Restore table inventory differs from the authenticated backup.'); }
        foreach ($tables as $table) {
            $quoted=chr(96).str_replace(chr(96),str_repeat(chr(96),2),$table).chr(96);
            $check=$server->query('CHECK TABLE '.$scratch.'.'.$quoted)->fetchAll();
            $ok=in_array('OK',array_column($check,'Msg_text'),true);
            if (!$ok || in_array('error',array_column($check,'Msg_type'),true)) {
                throw new RuntimeException('MariaDB integrity check failed for a restored table.');
            }
        }
        if (in_array('audit_archive',$tables,true)) {
            $restored=database_recovery_pdo($config['db'],$scratch);
            if (audit_archive_check($restored)['mismatched']!==0) {
                throw new RuntimeException('The restored audit archive contains mismatched hashes.');
            }
            $restored=null;
        }
        $result=['status'=>'verified','tables'=>count($tables),'backup_created_at'=>$metadata['created_at']];
    } finally {
        // The name was generated above and CREATE DATABASE succeeded before entering this block.
        $server->exec('DROP DATABASE '.$scratch);
    }
    return $result;
}
