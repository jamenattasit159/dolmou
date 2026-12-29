<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
set_exception_handler(function(Throwable $e): never {
    fwrite(STDERR, $e."\n");
    exit(1);
});
putenv('MOU_ENV=test');
putenv('MOU_DB_HOST=127.0.0.1');
require_once __DIR__.'/../src/Database.php';

function same(mixed $expected, mixed $actual): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Expected '.var_export($expected,true).' got '.var_export($actual,true));
    }
}

function resetTestDatabase(): void
{
    same('dol_mou_test', databaseName());
    installSchema();
    $db = db();
    same('dol_mou_test', $db->query('SELECT DATABASE()')->fetchColumn());
    foreach (['push_subscriptions','mail_queue','events','ratings','status_history','ticket_reads','messages','commands',
              'tickets','email_otps','invitations','memberships','agency_aliases','audit_log','login_attempts','users','agencies','settings'] as $table) {
        $db->exec("DELETE FROM dol_mou_test.$table");
    }
}

function fixture(): array
{
    resetTestDatabase();
    $agencies = [];
    foreach (['DOL15'=>'land','receiver'=>'municipality','other'=>'sao'] as $code=>$type) {
        $agencies[] = ['code'=>$code,'name'=>"ทดสอบ $code",'type'=>$type,'district'=>'ไชโย','active'=>1];
    }
    importAgencies(db(), $agencies);
    $ids = db()->query('SELECT code,id FROM agencies')->fetchAll(PDO::FETCH_KEY_PAIR);
    $ids['sender'] = $ids['DOL15'];
    $insert = db()->prepare('INSERT INTO users (username,display_name,account_type,password_hash,must_change) VALUES (?,?,?,?,0)');
    $hash = password_hash('Demo-Password-123!', PASSWORD_DEFAULT);
    $users = [];
    foreach (['sender','receiver','other','colleague','admin'] as $name) {
        $agency = $ids[$name === 'colleague' ? 'receiver' : $name] ?? null;
        $role = in_array($name, ['admin','sender'], true) ? $name : 'receiver';
        $insert->execute([$name, "ทดสอบ $name", $agency?'staff':'admin', $hash]);
        $users[$name] = ['id'=>(int) db()->lastInsertId(),'agency'=>$agency,'role'=>$role];
        if ($agency) joinAgency($users[$name]['id'],$agency);
    }
    return $users;
}

function loginAs(string $name): void
{
    $user = db()->prepare('SELECT id,session_version FROM users WHERE username=?');
    $user->execute([$name]);
    $row = $user->fetch();
    if (!$row) {
        throw new LogicException('Unknown test user');
    }
    $_SESSION = ['user_id'=>$row['id'],'session_version'=>$row['session_version'],
                 'last_activity'=>time(),'csrf'=>bin2hex(random_bytes(32))];
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $_SESSION['csrf'];
}

function api(string $action, ?string $name = null, array $payload = []): object
{
    if ($name !== null) {
        loginAs($name);
    }
    try {
        return (object)['status'=>200,'data'=>dispatch($action,$payload)];
    } catch (Throwable $e) {
        if ($e->getCode() < 400 || $e->getCode() > 599) {
            throw $e;
        }
        return (object)['status'=>$e->getCode(),'error'=>$e->getMessage()];
    }
}

if (!defined('MOU_TEST_WORKER')) {
    resetTestDatabase();
}
