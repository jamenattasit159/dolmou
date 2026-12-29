<?php
declare(strict_types=1);

require_once __DIR__.'/Tickets.php';

function changes(array $actor,int $cursor): array
{
    ticketInput($cursor>=0);
    $stmt = db()->prepare('SELECT e.id,e.ticket_id,t.public_id,IF(u.agency_id<>?,e.kind,NULL) AS incoming
        FROM events e JOIN tickets t ON e.ticket_id=t.id JOIN memberships u ON u.id=e.membership_id
        WHERE '.ticketScope($actor).' AND e.id>? ORDER BY e.id LIMIT 100');
    $stmt->execute([$actor['agency'],$actor['agency'],$cursor]);
    return $stmt->fetchAll();
}

function eventStream(int $cursor): Generator
{
    $until = microtime(true)+15;
    $initial = actor(false);
    session_write_close();
    // Re-read the original session after logout or rotation without sending fresh cookies.
    ini_set('session.use_cookies','0');
    session_cache_limiter('');
    do {
        $events = changes($initial,$cursor);
        if (!session_start(['read_and_close'=>true]) || actor(false)!==$initial) {
            throw new RuntimeException('กรุณาเข้าสู่ระบบ',401);
        }
        yield $events;
        if ($events) {
            $cursor = end($events)['id'];
        }
        if (count($events)<100) {
            sleep(1);
        }
    } while (!connection_aborted() && microtime(true)<$until);
}
