<?php
declare(strict_types=1);

function recovery_password_is_valid($password, $confirmation): bool
{
    return is_string($password) && is_string($confirmation)
        && strlen($password)>=14 && strlen($password)<=72 && !str_contains($password,"\0")
        && preg_match('/[A-Z]/',$password) && preg_match('/[a-z]/',$password)
        && preg_match('/[0-9]/',$password) && preg_match('/[^A-Za-z0-9]/',$password)
        && hash_equals($password,$confirmation);
}

function handle_admin_password_reset(PDO $pdo, string $method): void
{
    role('ADMIN');
    $email='';
    $account=false;
    $error='';
    if ($method==='POST') {
        verify_csrf();
        $email=is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $reset=($_POST['action'] ?? '')==='reset';
        $lookup=$pdo->prepare('SELECT id,name,email FROM users WHERE email=? AND is_active=1');
        if (strlen($email)<=190 && filter_var($email,FILTER_VALIDATE_EMAIL)) {
            $lookup->execute([$email]);
            $account=$lookup->fetch();
        }
        if (!$account) {
            $error='No active account matches that work email.';
        } elseif ($reset && (string)$account['id']!==($_POST['account_id'] ?? null)) {
            $account=false;
            $error='The account has changed. Look up the work email again.';
        } elseif ($reset) {
            $password=$_POST['password'] ?? null;
            if (!recovery_password_is_valid($password,$_POST['confirmation'] ?? null)) {
                $error='Enter matching passwords that meet all password requirements.';
            } else {
                $pdo->beginTransaction();
                try {
                    $update=$pdo->prepare('UPDATE users SET password_hash=? WHERE id=? AND email=? AND is_active=1');
                    $update->execute([password_hash($password,PASSWORD_DEFAULT),$account['id'],$account['email']]);
                    if ($update->rowCount()!==1) {
                        $pdo->rollBack();
                        $account=false;
                        $error='The account has changed. Look up the work email again.';
                    } else {
                        $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')
                            ->execute([$account['id']]);
                        audit($pdo,'admin_password_reset','user',$account['id']);
                        $pdo->commit();
                        if ((int)$account['id']===(int)user()['id']) {
                            $_SESSION=[];
                            session_regenerate_id(true);
                            flash('Password reset. Sign in with your new password.');
                            go('login');
                        }
                        flash('Password reset for '.$account['email'].'.');
                        go('admin-password-reset');
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    error_log($exception->getMessage());
                    $error='Could not reset the password. Please try again.';
                }
            }
        }
    }

    layout('Reset user password',function() use ($email,$account,$error) { ?>
        <div class="card formcard change-password-card">
            <h3>Look up a user account</h3>
            <form method="post" action="<?=e(url('admin-password-reset'))?>">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <label class="wide">Work email (username)
                    <input type="email" name="email" required maxlength="190" value="<?=e($email)?>">
                </label>
                <div class="actions wide">

                    <button class="btn">Verify work email</button>
                </div>
            </form>
            <?php if ($error!==''): ?><p class="notice" role="alert"><?=e($error)?></p><?php endif; ?>
            <?php if ($account): ?>
                <h3>Account confirmed</h3>
                <p><?=e($account['name'])?> (<?=e($account['email'])?>)</p>
                <form method="post" action="<?=e(url('admin-password-reset'))?>">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="action" value="reset">
                    <input type="hidden" name="account_id" value="<?=e((string)$account['id'])?>">
                    <input type="hidden" name="email" value="<?=e($account['email'])?>">
                    <label>New password<input type="password" name="password" required minlength="14" maxlength="72" autocomplete="new-password"></label>
                    <label>Confirm new password<input type="password" name="confirmation" required minlength="14" maxlength="72" autocomplete="new-password"></label>
                    <p class="wide">Use at least 14 characters, up to 72 bytes, with an uppercase letter, a lowercase letter, a number, and a symbol.</p>
                    <div class="actions wide"><button class="btn">Reset password</button></div>
                </form>
            <?php endif; ?>
        </div>
    <?php }, ['users', 'User management']);
}

function recovery_smtp_settings(array $config): ?array
{
    if (!($config['recovery_smtp_enabled'] ?? empty($config['demo_mode']))) {
        return null;
    }

    $smtp=$config['smtp'] ?? [];
    $host=trim((string)($smtp['host'] ?? ''));
    $username=trim((string)($smtp['username'] ?? ''));
    $password=(string)($smtp['password'] ?? '');
    $sender=trim((string)($smtp['from_email'] ?? ''));
    $port=filter_var($smtp['port'] ?? 587,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
    $encryption=strtolower((string)($smtp['encryption'] ?? ($port===465 ? 'ssl' : 'tls')));
    if ($host==='' || $username==='' || $password==='' || $password==='SET_IN_LOCAL_CONFIG_ONLY'
        || !filter_var($sender,FILTER_VALIDATE_EMAIL) || !$port || !in_array($encryption,['tls','ssl'],true)) {
        return null;
    }

    return ['host'=>$host,'username'=>$username,'password'=>$password,'from_email'=>$sender,
        'from_name'=>(string)($smtp['from_name'] ?? 'JCI JDP'),'port'=>$port,'encryption'=>$encryption];
}

function send_recovery_code(PDO $pdo, array $config, string $email, ?array $previous=null): array
{
    $smtp=recovery_smtp_settings($config);
    if ($smtp===null) {
        throw new RuntimeException('Password recovery SMTP is unavailable.');
    }

    $nonce=bin2hex(random_bytes(32));
    $emailKey=hash_hmac('sha256','password-recovery:'.$email,$config['app_key']);
    $challenge=['nonce'=>$nonce,'email_key'=>$emailKey,'id'=>0,'attempts'=>0,'expires'=>time()+600];
    if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190) { return $challenge; }

    $code=sprintf('%06d',random_int(0,999999));
    $digest=hash_hmac('sha256',$nonce.$code,$config['app_key']);
    $pdo->beginTransaction();
    try {
        $lookup=$pdo->prepare('SELECT id,email FROM users WHERE email=? AND is_active=1 FOR UPDATE');
        $lookup->execute([$email]);
        $account=$lookup->fetch();
        if (!$account) { $pdo->commit(); return $challenge; }
        $recent=$pdo->prepare('SELECT id FROM password_resets WHERE user_id=? AND created_at>=NOW()-INTERVAL 5 MINUTE
            AND (delivery_failed_at IS NULL OR delivery_failed_at>=NOW()-INTERVAL 30 SECOND) ORDER BY id DESC LIMIT 1');
        $recent->execute([$account['id']]);
        $recentId=$recent->fetchColumn();
        if ($recentId) {
            $pdo->commit();
            if ($previous && (int)$previous['id']===(int)$recentId && $previous['expires']>time()
                && !isset($previous['verified']) && hash_equals($previous['email_key'] ?? '',$emailKey)) {
                return $previous;
            }
            return $challenge;
        }
        $pdo->prepare('INSERT INTO password_resets(user_id,token_hash,expires_at) VALUES(?,?,NOW()+INTERVAL 10 MINUTE)')
            ->execute([$account['id'],$digest]);
        $challenge['id']=(int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }

    $connection=null;
    try {
        foreach (['Exception','PHPMailer','SMTP'] as $class) {
            require_once ROOT.'/vendor/phpmailer/phpmailer/src/'.$class.'.php';
        }
        $connection=new class extends \PHPMailer\PHPMailer\SMTP {
            public int $rejectionCode=0;

            protected function setError($message,$detail='',$smtp_code='',$smtp_code_ex='')
            {
                parent::setError($message,$detail,$smtp_code,$smtp_code_ex);
                $code=(int)$smtp_code;
                if ($code>=400 && $code<600) {
                    $this->rejectionCode=$code;
                }
            }
        };
        $connection->Timelimit=12;
        $mail=new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->setSMTPInstance($connection);
        $mail->Host=$smtp['host'];
        $mail->Port=$smtp['port'];
        $mail->SMTPAuth=true;
        $mail->Username=$smtp['username'];
        $mail->Password=$smtp['password'];
        $mail->SMTPSecure=$smtp['encryption'];
        $mail->Timeout=12;
        $mail->CharSet='UTF-8';
        $mail->setFrom($smtp['from_email'],$smtp['from_name']);
        $mail->addAddress($account['email']);
        $mail->Subject='JCI JDP password verification code';
        $mail->Body="Your JCI JDP verification code is $code. It expires in 10 minutes. If you did not request it, ignore this email.";
        $mail->send();
        error_log('JCI recovery email accepted by SMTP for request '.$challenge['id'].'.');
    } catch (Throwable $error) {
        $pdo->prepare('UPDATE password_resets SET used_at=NOW(),delivery_failed_at=NOW() WHERE id=?')->execute([$challenge['id']]);
        $reason=($connection->rejectionCode ?? 0) ? 'SMTP '.$connection->rejectionCode : 'transport or configuration error';
        error_log('JCI recovery email failed for request '.$challenge['id'].' ('.$reason.').');
        $challenge['id']=0;
    }
    return $challenge;
}


function apply_recovery_code_password(PDO $pdo, array $challenge, string $password): bool
{
    $pdo->beginTransaction();
    try {
        $lookup=$pdo->prepare('SELECT user_id FROM password_resets WHERE id=? AND token_hash=?');
        $lookup->execute([$challenge['id'],$challenge['verified']]);
        $userId=$lookup->fetchColumn();
        if (!$userId) { $pdo->rollBack(); return false; }

        $account=$pdo->prepare('SELECT office_id FROM users WHERE id=? AND is_active=1 FOR UPDATE');
        $account->execute([$userId]);
        $officeId=$account->fetchColumn();
        $claim=$pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE id=? AND used_at IS NULL AND expires_at>NOW()');
        if (!$officeId || !$claim->execute([$challenge['id']]) || $claim->rowCount()!==1) {
            $pdo->rollBack();
            return false;
        }

        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$userId]);
        $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([$userId]);
        $pdo->prepare("INSERT INTO audit_logs(user_id,office_id,action,entity_type,entity_id,ip_address)
                       VALUES(?,?,'password_reset','user',?,?)")
            ->execute([$userId,$officeId,$userId,$_SERVER['REMOTE_ADDR'] ?? null]);
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function handle_account_recovery(PDO $pdo, array $config, string $path, string $method): void
{
    if ($path==='admin-password-reset') {
        handle_admin_password_reset($pdo,$method);
        exit;
    }
    if ($path==='reset-password') {
        header('Referrer-Policy: no-referrer');
        go('forgot-password');
    }
    if ($path!=='forgot-password') { return; }
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');

    $mailAvailable=recovery_smtp_settings($config)!==null;
    $unavailableMessage=!empty($config['demo_mode'])
        ? 'Email recovery is unavailable in this UAT demo. Use your demo sign-in details or contact your demo administrator.'
        : 'Email recovery is temporarily unavailable. Contact your administrator for help signing in.';
    $challenge=$_SESSION['recovery_code'] ?? null;
    if ($challenge && $challenge['expires']<=time()) {
        unset($_SESSION['recovery_code']);
        $challenge=null;
    }

    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? '';
        try {
            if ($action==='start-over') {
                if ($challenge && !isset($challenge['verified'])) {
                    $_SESSION['recovery_previous']=$challenge;
                } else {
                    unset($_SESSION['recovery_previous']);
                }
                unset($_SESSION['recovery_code']);
            } elseif ($action==='request' && !$challenge) {
                if (!$mailAvailable) {
                    flash($unavailableMessage,'error');
                } else {
                    $email=is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
                    $_SESSION['recovery_code']=send_recovery_code($pdo,$config,$email,$_SESSION['recovery_previous'] ?? null);
                    unset($_SESSION['recovery_previous']);
                    flash('If the email matches an active account, a verification code will be sent.');
                }
            } elseif ($action==='verify' && $challenge && !isset($challenge['verified'])) {
                $code=$_POST['code'] ?? '';
                $digest=is_string($code) && preg_match('/\A[0-9]{6}\z/',$code)
                    ? hash_hmac('sha256',$challenge['nonce'].$code,$config['app_key']) : '';
                $challenge['attempts']++;
                $query=$pdo->prepare('SELECT id FROM password_resets WHERE id=? AND token_hash=? AND used_at IS NULL AND expires_at>NOW()');
                $query->execute([$challenge['id'],$digest]);
                if ($query->fetchColumn()) {
                    session_regenerate_id(true);
                    $challenge['verified']=$digest;
                    $_SESSION['recovery_code']=$challenge;
                } elseif ($challenge['attempts']>=5) {
                    $pdo->prepare('UPDATE password_resets SET used_at=NOW() WHERE id=? AND used_at IS NULL')->execute([$challenge['id']]);
                    unset($_SESSION['recovery_code']);
                    flash('Too many attempts. Wait five minutes before requesting another code.','error');
                } else {
                    $_SESSION['recovery_code']=$challenge;
                    flash('The verification code is incorrect or expired.','error');
                }
            } elseif ($action==='reset' && isset($challenge['verified'])) {
                $password=$_POST['password'] ?? null;
                if (!recovery_password_is_valid($password,$_POST['confirmation'] ?? null)) {
                    flash('Enter matching passwords that meet all password requirements.','error');
                } elseif (apply_recovery_code_password($pdo,$challenge,$password)) {
                    $_SESSION=[];
                    session_regenerate_id(true);
                    flash('Password reset. Sign in with your new password.');
                    go('login');
                } else {
                    unset($_SESSION['recovery_code']);
                    flash('The verification expired. Request another code.','error');
                }
            }
        } catch (Throwable $error) {
            error_log('JCI password recovery could not complete the requested action.');
            flash('Password recovery is temporarily unavailable. Try again or contact your administrator.','error');
        }
        go('forgot-password');
    }

    $verified=isset($challenge['verified']);
    $heading=$verified ? 'Set a new password' : ($challenge ? 'Enter verification code' : 'Forgot password?');
    $description=$verified ? 'Use at least 14 characters, up to 72 bytes, with uppercase, lowercase, a number, and a symbol.'
        : ($challenge ? 'Enter the six-digit code from your work email.' : ($mailAvailable ? 'Enter your work email to request a verification code.' : $unavailableMessage));
    auth_layout('Forgot password',$heading,$description,function () use ($challenge,$verified,$mailAvailable) { ?>
        <?php if ($challenge || $mailAvailable): ?>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <?php if ($verified): ?>
                <input type="hidden" name="action" value="reset">
                <label>New password<input type="password" name="password" required minlength="14" maxlength="72" autocomplete="new-password"></label>
                <label>Confirm new password<input type="password" name="confirmation" required minlength="14" maxlength="72" autocomplete="new-password"></label>
                <button class="btn">Reset password</button>
            <?php elseif ($challenge): ?>
                <input type="hidden" name="action" value="verify">
                <label>Verification code<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>
                <button class="btn">Verify code</button>
            <?php else: ?>
                <input type="hidden" name="action" value="request">
                <label>Work email<input type="email" name="email" required maxlength="190" autocomplete="username" placeholder="name@jci.gov.in"></label>
                <button class="btn">Send verification code</button>
            <?php endif; ?>
        </form>
        <?php endif; ?>
        <?php if ($challenge): ?>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <button class="forgot" name="action" value="start-over">Start over</button>
            </form>
        <?php endif; ?>
        <a class="forgot" href="<?=e(url('login'))?>">Back to sign in</a>
    <?php });
    exit;
}
