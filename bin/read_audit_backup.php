<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/app/audit_archive.php';
if ($argc!==3 || !is_file($argv[1]) || !is_file($argv[2])) {
    fwrite(STDERR,"Usage: php bin/read_audit_backup.php backup.jdp-audit private-key.pem\n");
    exit(2);
}
try {
    $private = openssl_pkey_get_private('file://'.str_replace('\\','/',$argv[2]));
    if (!$private) { throw new RuntimeException('The private key could not be read.'); }
    $envelope = json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
    fwrite(STDOUT,open_audit_backup($envelope,$private).PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
