<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Stream.php';

ini_set('display_errors','0');
header('Cache-Control: no-store, no-transform');
header('X-Accel-Buffering: no');
header('X-Content-Type-Options: nosniff');
try {
    if ($_SERVER['REQUEST_METHOD']!=='GET') {
        throw new RuntimeException('GET only',405);
    }
    $cursor = filter_var($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['cursor'] ?? 0,
        FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    ticketInput($cursor!==false);
    startMouSession();
    header('Content-Type: text/event-stream; charset=utf-8');
    while (ob_get_level()>0 && ob_end_flush()) {}
    foreach (eventStream($cursor) as $events) {
        echo ": keepalive\n\n";
        foreach ($events as $event) {
            echo 'id: '.$event['id']."\ndata: ".json_encode($event,JSON_THROW_ON_ERROR)."\n\n";
        }
        flush();
    }
} catch (Throwable $e) {
    if (!headers_sent()) {
        $status = $e->getCode();
        http_response_code(in_array($status,[401,403,405,422],true) ? $status : 500);
    }
}
