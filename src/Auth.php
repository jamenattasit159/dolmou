<?php
declare(strict_types=1);

require_once __DIR__.'/Database.php';

function startMouSession(): void
{
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (!$secure && getenv('MOU_ENV') === 'production') {
        throw new RuntimeException('กรุณาใช้ HTTPS',403);
    }
    session_name('DOLMOU2'); // Invalidate pre-migration sessions, even when numeric IDs are reused.
    if (!session_start([
        'use_only_cookies'=>1,'use_strict_mode'=>1,'cookie_secure'=>(int)$secure,
        'cookie_httponly'=>1,'cookie_samesite'=>'Lax','gc_maxlifetime'=>1800,
        'cookie_path'=>rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'])),'/').'/',
    ])) {
        throw new RuntimeException('Session unavailable');
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function requireCsrf(): void
{
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        throw new RuntimeException('กรุณาโหลดหน้าใหม่',403);
    }
}

function rotateSession(?array $user = null): void
{
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session rotation failed');
    }
    $_SESSION = ['csrf'=>bin2hex(random_bytes(32))];
    if ($user) {
        $_SESSION += ['user_id'=>$user['id'],'session_version'=>$user['session_version'],'last_activity'=>time()];
    }
}

function eligibleAccount(array $user): bool
{
    return match ($user['role']) {
        'sender','receiver' => $user['code'] !== null && $user['role'] === agencyRole($user),
        'admin' => $user['code'] === null,
        default => false,
    };
}

function currentUser(bool $touch=true): array
{
    $stmt = db()->prepare('SELECT u.id,u.agency_id agency,u.role,u.display_name,u.email,u.email_verified,u.must_change,a.name agency_name,a.code,a.type,a.agency_role
        FROM account_access u LEFT JOIN agencies a ON a.id=u.agency_id
        WHERE u.id=? AND u.session_version=? AND u.active=1 AND (u.agency_id IS NULL OR a.active=1)');
    $stmt->execute([$_SESSION['user_id'] ?? null,$_SESSION['session_version'] ?? null]);
    $user = $stmt->fetch();
    if (!$user || !eligibleAccount($user) || time()-($_SESSION['last_activity'] ?? 0) >= 1800) {
        unset($_SESSION['user_id'],$_SESSION['session_version'],$_SESSION['last_activity']);
        throw new RuntimeException('กรุณาเข้าสู่ระบบ',401);
    }
    if ($touch) {
        $_SESSION['last_activity'] = time();
    }
    unset($user['code'],$user['type'],$user['agency_role']);
    $user['must_change'] = (bool)$user['must_change'];
    $user['email_verified'] = (bool)$user['email_verified'];
    return $user;
}

function actor(bool $touch=true): array
{
    $user = currentUser($touch);
    if ($user['must_change']) {
        throw new RuntimeException('กรุณาเปลี่ยนรหัสผ่านชั่วคราว',403);
    }
    return ['id'=>$user['id'],'agency'=>(int)$user['agency'],'role'=>$user['role']];
}

function sessionData(bool $touch=true): array
{
    return ['csrf'=>$_SESSION['csrf'],'user'=>isset($_SESSION['user_id']) ? currentUser($touch) : null];
}

function audit(int $actor, string $action, int $target): void
{
    db()->prepare('INSERT INTO audit_log (user_id,action,target_id) VALUES (?,?,?)')->execute([$actor,$action,$target]);
}

function transaction(callable $operation): mixed
{
    db()->beginTransaction();
    try {
        $result = $operation();
        db()->commit();
        return $result;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

// Reserve a slot before password verification so concurrent attempts also count.
function reserveLogin(string $username): int
{
    $account = hash('sha256',strtolower($username));
    $ip = substr(hash('sha256',$_SERVER['REMOTE_ADDR'] ?? ''),0,40);
    $db = db();
    $db->exec('DELETE FROM login_attempts WHERE created_at <= UTC_TIMESTAMP() - INTERVAL 15 MINUTE');
    $db->prepare('INSERT INTO login_attempts (username,ip) VALUES (?,?)')->execute([$account,$ip]);
    $id = (int)$db->lastInsertId();
    $stmt = $db->prepare('SELECT (SELECT COUNT(*) FROM login_attempts WHERE username=?),
                                 (SELECT COUNT(*) FROM login_attempts WHERE ip=?)');
    $stmt->execute([$account,$ip]);
    [$byUser,$byIp] = $stmt->fetch(PDO::FETCH_NUM);
    if ($byUser > 5 || $byIp > 20) {
        $db->prepare('DELETE FROM login_attempts WHERE id=?')->execute([$id]);
        throw new RuntimeException('ลองหลายครั้งเกินไป กรุณาลองใหม่ใน 15 นาที',429);
    }
    return $id;
}

function validUsername(mixed $name): bool
{
    return is_string($name) && preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$name) === 1;
}

function login(array $input): array
{
    $username = validUsername($input['username'] ?? null) ? $input['username'] : '';
    $attempt = reserveLogin($username);
    $stmt = db()->prepare('SELECT u.id,u.session_version,p.password_hash,u.role,a.code,a.type,a.agency_role FROM account_access u JOIN users p ON p.id=u.id
        LEFT JOIN agencies a ON a.id=u.agency_id WHERE u.username=? AND u.active=1
        AND (u.agency_id IS NULL OR a.active=1)');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    $password = $input['password'] ?? '';
    // Equal verification cost for missing accounts.
    $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (!is_string($password) || strlen($password)>72 || str_contains($password,"\0")
        || !password_verify($password,$hash) || !$user || !eligibleAccount($user)) {
        throw new RuntimeException('ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง',401);
    }
    db()->prepare('DELETE FROM login_attempts WHERE id=?')->execute([$attempt]);
    audit($user['id'],'login',$user['id']);
    rotateSession($user);
    return sessionData();
}

function changePassword(array $input): array
{
    $user = currentUser();
    $new = $input['password'] ?? '';
    $current = $input['current_password'] ?? '';
    if (!is_string($new) || mb_strlen($new)<12 || strlen($new)>72 || str_contains($new,"\0")
        || !is_string($current) || $new === $current || strlen($current)>72 || str_contains($current,"\0")) {
        throw new RuntimeException('ใช้รหัสผ่านใหม่อย่างน้อย 12 ตัวอักษร สูงสุด 72 ไบต์',422);
    }
    $version = $_SESSION['session_version'];
    transaction(function() use ($user,$new,$current,$version) {
        $stmt = db()->prepare('SELECT password_hash FROM users WHERE id=? AND session_version=? FOR UPDATE');
        $stmt->execute([$user['id'],$version]);
        if (!password_verify($current,(string)$stmt->fetchColumn())) {
            throw new RuntimeException('รหัสผ่านเดิมไม่ถูกต้อง',403);
        }
        db()->prepare('UPDATE users SET password_hash=?,must_change=0,session_version=session_version+1 WHERE id=?')
            ->execute([password_hash($new,PASSWORD_DEFAULT),$user['id']]);
        audit($user['id'],'password',$user['id']);
    });
    rotateSession(['id'=>$user['id'],'session_version'=>$version+1]);
    return sessionData();
}

require_once __DIR__.'/Profile.php';
require_once __DIR__.'/Registration.php';
