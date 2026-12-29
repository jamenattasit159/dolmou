<?php
declare(strict_types=1);

require_once __DIR__.'/Tickets.php';

function sendText(array $actor,int $ticket,string $text,string $requestId): int
{
    $eventId = null;
    $id = transaction(function() use ($actor,$ticket,$text,$requestId,&$eventId) {
        $prior = previousCommand($actor,$requestId,'message',$ticket);
        $row = ticket($actor,$ticket,true);
        if ($prior !== null) {
            return $prior;
        }
        if ($row['status'] === 'closed') {
            throw new RuntimeException('เรื่องปิดแล้ว ไม่สามารถส่งข้อความได้',409);
        }
        db()->prepare('INSERT INTO messages (ticket_id,user_id,body,membership_id) VALUES (?,?,?,(SELECT id FROM memberships WHERE current_user_id=?))')
            ->execute([$ticket,$actor['id'],ticketText($text,4000),$actor['id']]);
        $id = (int)db()->lastInsertId();
        db()->prepare('UPDATE tickets SET updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$ticket]);
        saveCommand($actor,$requestId,'message',$ticket,$id);
        $eventId = emitEvent(db(),$ticket,'message',$actor['id']);
        return $id;
    });
    if ($eventId !== null) {
        sendPushForEvent($eventId,$ticket,'message',$actor['id']);
    }
    return $id;
}

function chatAction(string $action,array $actor,array $input): array
{
    ticketScope($actor);
    $id = $input['id'] ?? null;
    ticketInput(is_int($id));
    if ($action === 'chat.send') {
        ticketInput(count($input)===3 && is_string($input['text'] ?? null) && is_string($input['request_id'] ?? null));
        return ['id'=>sendText($actor,$id,$input['text'],$input['request_id'])];
    }
    $message = $input['message_id'] ?? null;
    ticketInput(count($input)===2 && is_int($message));
    transaction(function() use ($actor,$id,$message) {
        lockTicketActor($actor);
        ticket($actor,$id,true);
        $stmt = db()->prepare('SELECT id FROM messages WHERE ticket_id=? AND id=?');
        $stmt->execute([$id,$message]);
        ticketInput((bool)$stmt->fetchColumn());
        db()->prepare('INSERT INTO ticket_reads (ticket_id,user_id,message_id) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE message_id=GREATEST(message_id,VALUES(message_id))')
            ->execute([$id,$actor['id'],$message]);
    });
    return ['id'=>$id];
}
