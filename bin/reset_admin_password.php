<?php
declare(strict_types=1);

require dirname(__DIR__).'/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 2 || !filter_var($argv[1], FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, 'Usage: php bin/reset_admin_password.php user@example.com'.PHP_EOL);
    exit(1);
}

$email = strtolower(trim($argv[1]));
$query = $pdo->prepare('SELECT id,name FROM users WHERE email=? AND is_active=1');
$query->execute([$email]);
$admin = $query->fetch();
if (!$admin) {
    fwrite(STDERR, "No active user found for that email. Nothing changed.".PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'New password (14+ characters): ');
$password = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($password) < 14 || strlen($password) > 4096) {
    fwrite(STDERR, "Password must be between 14 and 4096 characters. Nothing changed.".PHP_EOL);
    exit(1);
}

$update = $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?');
$update->execute([password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
$password = '';
fwrite(STDOUT, 'Password updated for '.$admin['name'].' ('.$email.').'.PHP_EOL);
