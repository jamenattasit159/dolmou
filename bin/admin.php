<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../src/Admin.php';

if ($argc !== 3 || !validUsername($argv[1])) {
    fwrite(STDERR,"Usage: php bin/admin.php username \"Display name\"\n");
    exit(1);
}
try {
    $result = transaction(function() use ($argv) {
        if (db()->query("SELECT id FROM users WHERE account_type='admin' LIMIT 1 FOR UPDATE")->fetchColumn()) {
            throw new RuntimeException('Admin exists',409);
        }
        $user = createUser(['role'=>'admin','username'=>$argv[1],'display_name'=>$argv[2]]);
        audit($user['id'],'bootstrap',$user['id']);
        return $user;
    });
    echo "Temporary password: ".$result['password']."\n";
} catch (Throwable $e) {
    fwrite(STDERR,$e->getCode()===409 ? "Admin already exists.\n" : "Could not create admin. Check input and installation.\n");
    exit(1);
}
