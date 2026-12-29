<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../src/Database.php';
require_once __DIR__.'/../src/Mailer.php';
require_once __DIR__.'/../src/Tickets.php';

try {
    if (getenv('MOU_ENV') !== 'production') {
        throw new RuntimeException('Production only');
    }
    anonymizeExpiredApplicants(db());
    $send = hostingerSender();
    echo 'Sent: '.deliverBatch(db(),$send).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR,"Mail worker unavailable. Check configuration, dependencies and database.\n");
    exit(1);
}
