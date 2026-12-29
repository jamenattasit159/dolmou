<?php
declare(strict_types=1);

function emitEvent(PDO $db, int $ticket, string $kind, int $actor): int
{
    // Keep publication order identical to commit order for SSE cursors.
    if (!$db->inTransaction() || !$db->query('SELECT id FROM event_lock WHERE id=1 FOR UPDATE')->fetchColumn()) {
        throw new LogicException('Event publication requires a transaction and lock');
    }
    $db->prepare('INSERT INTO events (ticket_id,user_id,kind,membership_id) VALUES (?,?,?,(SELECT id FROM memberships WHERE current_user_id=?))')->execute([$ticket,$actor,$kind,$actor]);
    $id = (int)$db->lastInsertId();
    if ($kind === 'created') {
        $queue = $db->prepare('INSERT INTO mail_queue (event_id,agency_id)
            SELECT ?, IF(u.agency_id=t.sender_id,t.receiver_id,t.sender_id)
            FROM tickets t JOIN account_access u ON u.id=? AND u.agency_id IN (t.sender_id,t.receiver_id)
            WHERE t.id=?');
        $queue->execute([$id,$actor,$ticket]);
        if ($queue->rowCount() !== 1) {
            throw new LogicException('Invalid event participant');
        }
    }
    return $id;
}
