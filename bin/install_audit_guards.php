<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/app/bootstrap.php';
try {
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS audit_logs_block_update BEFORE UPDATE ON audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit history is append-only'");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS audit_logs_block_delete BEFORE DELETE ON audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit history is append-only'");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS audit_archive_block_update BEFORE UPDATE ON audit_archive
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit archive is append-only'");
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS audit_archive_block_delete BEFORE DELETE ON audit_archive
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Audit archive is append-only'");
    fwrite(STDOUT,"Audit log and archive write guards installed.\n");
} catch (Throwable $error) {
    error_log($error->getMessage());
    fwrite(STDERR,"Audit guards could not be installed. Check database trigger privileges.\n");
    exit(1);
}
