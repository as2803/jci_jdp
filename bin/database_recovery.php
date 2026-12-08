<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
define('ROOT',dirname(__DIR__));
date_default_timezone_set('Asia/Kolkata');
require ROOT.'/app/audit_archive.php';
require ROOT.'/app/database_recovery.php';
if ($argc!==4 || !in_array($argv[1],['backup','drill'],true)) {
    fwrite(STDERR,"Usage: php bin/database_recovery.php backup target.jdp-db public-key.pem\n"
        ."       php bin/database_recovery.php drill backup.jdp-db private-key.pem\n");
    exit(2);
}
try {
    $config=require ROOT.'/config.php';
    if (strlen((string)($config['app_key'] ?? ''))<32 || !preg_match('/\A[A-Za-z0-9_]+\z/',$config['db']['name'] ?? '')) {
        throw new RuntimeException('Valid database and application keys are required.');
    }
    $result=$argv[1]==='backup'
        ? create_database_recovery_backup($config,$argv[2],$argv[3])
        : drill_database_recovery($config,$argv[2],$argv[3]);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR,'Database recovery: '.$error->getMessage().PHP_EOL);
    exit(1);
}
