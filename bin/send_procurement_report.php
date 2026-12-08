<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/app/bootstrap.php';
require ROOT.'/app/enterprise_admin.php';
require ROOT.'/app/procurement_digest.php';
if ($argc>2 || ($argc===2 && $argv[1]!=='--dry-run')) {
    fwrite(STDERR,"Usage: php bin/send_procurement_report.php [--dry-run]".PHP_EOL);
    exit(2);
}
try {
    if ($argc===2) {
        $files=procurement_digest_reports($pdo,new DateTimeImmutable());
        $result=['status'=>'dry_run','report_rows'=>array_map(static fn(array $file)=>$file['rows'],$files)];
    } else {
        $result=run_procurement_digest($pdo,$config,true);
    }
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL);
    exit(match ($result['status']) {'needs_recipients'=>2,'pending','failed'=>1,default=>0});
} catch (Throwable $error) {
    error_log('JCI procurement report failed: '.$error->getMessage());
    fwrite(STDERR,'Procurement report failed. See the PHP log.'.PHP_EOL);
    exit(1);
}
