<?php
declare(strict_types=1);

require_once __DIR__.'/Auth.php';
require_once __DIR__.'/Events.php';
require_once __DIR__.'/Push.php';

function ticketInput(bool $valid): void
{
    if (!$valid) {
        throw new RuntimeException('กรุณาตรวจสอบข้อมูลเรื่องอีกครั้ง',422);
    }
}

function ticketText(mixed $text,int $max): string
{
    ticketInput(is_string($text) && !str_contains($text,"\0"));
    $text = trim($text);
    ticketInput(preg_match('/\S/u',$text) && mb_strlen($text)<=$max);
    return $text;
}

function ticketDate(mixed $date): string
{
    ticketInput(is_string($date) && preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)$/D',$date,$parts)
        && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]));
    return $date;
}

function ticketScope(array $actor): string
{
    return match ($actor['role']) {
        'sender'=>'t.sender_id=?',
        'receiver'=>'t.receiver_id=?',
        default=>throw new RuntimeException('ไม่มีสิทธิ์เข้าถึงเรื่อง',403),
    };
}

const TICKET_SELECT = "SELECT t.*,CONCAT('MOU-',LPAD(t.id,GREATEST(6,LENGTH(t.id)),'0')) case_number,
    s.name sender_name,r.name receiver_name,u.display_name creator_name,
    EXISTS(SELECT 1 FROM ratings x WHERE x.ticket_id=t.id) rated,
    (SELECT COUNT(*) FROM messages m WHERE m.ticket_id=t.id AND m.user_id<>?
        AND m.id>COALESCE(tr.message_id,0)) unread
    FROM tickets t JOIN agencies s ON s.id=t.sender_id JOIN agencies r ON r.id=t.receiver_id
    JOIN users u ON u.id=t.created_by LEFT JOIN ticket_reads tr ON tr.ticket_id=t.id AND tr.user_id=? WHERE ";

function ticket(array $actor,int $id,bool $lock=false): array
{
    // For mutations lock only the ticket, avoiding locks on shared agency and creator rows.
    $sql = ($lock ? 'SELECT t.* FROM tickets t WHERE ' : TICKET_SELECT).ticketScope($actor).' AND t.id=?';
    $stmt = db()->prepare($sql.($lock ? ' FOR UPDATE' : ''));
    $stmt->execute($lock ? [$actor['agency'],$id] : [$actor['id'],$actor['id'],$actor['agency'],$id]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('ไม่พบเรื่อง',404);
    }
    return $row;
}

function anonymizeExpiredApplicants(PDO $db): int
{
    return (int)$db->exec("UPDATE tickets SET applicant='xxxx'
        WHERE status='closed' AND closed_at IS NOT NULL
          AND closed_at <= UTC_TIMESTAMP() - INTERVAL 7 DAY
          AND applicant <> 'xxxx'");
}

function ticketDetail(array $actor,int $id): array
{
    anonymizeExpiredApplicants(db());
    return transaction(function() use ($actor,$id) {
        $row = ticket($actor,$id);
        $history = db()->prepare('SELECT h.status,h.received,h.created_at,h.user_id,u.display_name,a.name agency_name
            FROM status_history h JOIN users u ON h.user_id=u.id JOIN memberships hm ON hm.id=h.membership_id JOIN agencies a ON hm.agency_id=a.id
            WHERE h.ticket_id=? ORDER BY h.id');
        $history->execute([$id]);
        $messages = db()->prepare('SELECT m.id,m.user_id,m.body,m.created_at,u.display_name,a.name agency_name
            FROM messages m JOIN users u ON m.user_id=u.id JOIN memberships mm ON mm.id=m.membership_id JOIN agencies a ON mm.agency_id=a.id
            WHERE m.ticket_id=? ORDER BY m.id');
        $messages->execute([$id]);
        return $row+['history'=>$history->fetchAll(),'messages'=>$messages->fetchAll()];
    });
}

function ticketList(array $actor,array $input): array
{
    anonymizeExpiredApplicants(db());
    $sql = TICKET_SELECT.ticketScope($actor);
    $params = [$actor['id'],$actor['id'],$actor['agency']];
    foreach (['from'=>'>=','to'=>'<='] as $key=>$operator) {
        if (isset($input[$key])) {
            $sql .= " AND t.visit_date $operator ?";
            $params[] = ticketDate($input[$key]);
        }
    }
    if (isset($input['status'])) {
        ticketInput(in_array($input['status'],['pending','processing','blocked','closed'],true));
        $sql .= ' AND t.status=?';
        $params[] = $input['status'];
    }
    if (isset($input['receiver_id'])) {
        ticketInput(is_int($input['receiver_id']));
        $sql .= ' AND t.receiver_id=?';
        $params[] = $input['receiver_id'];
    }
    if (isset($input['q']) && $input['q'] !== '') {
        $sql .= " HAVING LOCATE(?,CONCAT_WS(' ',case_number,applicant,subject,receiver_name,sender_name))>0";
        $params[] = ticketText($input['q'],500);
    }
    $stmt = db()->prepare($sql.' ORDER BY t.updated_at DESC,t.id DESC');
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// Lock the account before the ticket, including writes that reference users through a foreign key.
function lockTicketActor(array $actor): void
{
    $q = db()->prepare('SELECT id FROM account_access WHERE id=? AND active=1 AND agency_id=? AND role=? FOR UPDATE');
    $q->execute([$actor['id'],$actor['agency'],$actor['role']]);
    if (!$q->fetchColumn()) throw new RuntimeException('กรุณาเข้าสู่ระบบใหม่',401);
}

// Call first in the write transaction. Serialize retries per account even before a ticket exists.
function previousCommand(array $actor,mixed $request,string $action,?int $ticket=null): ?int
{
    ticketInput(is_string($request) && preg_match('/^[a-zA-Z0-9._:-]{1,100}$/D',$request));
    lockTicketActor($actor);
    $stmt = db()->prepare('SELECT action,ticket_id,result_id FROM commands WHERE user_id=? AND request_id=?');
    $stmt->execute([$actor['id'],$request]);
    $command = $stmt->fetch();
    if (!$command) {
        return null;
    }
    if ($command['action'] !== $action || ($ticket !== null && $command['ticket_id'] !== $ticket)) {
        throw new RuntimeException('รหัสคำสั่งนี้ถูกใช้แล้ว',409);
    }
    return $command['result_id'];
}

function saveCommand(array $actor,string $request,string $action,int $ticket,int $result): void
{
    db()->prepare('INSERT INTO commands (user_id,request_id,action,ticket_id,result_id) VALUES (?,?,?,?,?)')
        ->execute([$actor['id'],$request,$action,$ticket,$result]);
}

function createTicket(array $actor,array $input): int
{
    $receiver = $input['receiver_id'] ?? null;
    ticketInput(is_int($receiver));
    $stmt = db()->prepare("SELECT a.id FROM agencies a WHERE a.id=? AND a.active=1 AND a.id<>?
        AND EXISTS (SELECT 1 FROM account_access u WHERE u.agency_id=a.id AND u.role='receiver' AND u.active=1) LOCK IN SHARE MODE");
    $stmt->execute([$receiver,$actor['agency']]);
    ticketInput((bool)$stmt->fetchColumn());
    $date = ticketDate($input['visit_date'] ?? null);
    ticketInput($date >= (new DateTimeImmutable('today',new DateTimeZone('Asia/Bangkok')))->format('Y-m-d'));
    $note = $input['note'] ?? '';
    ticketInput(is_string($note) && !str_contains($note,"\0") && strlen($note)<=65535);
    db()->prepare('INSERT INTO tickets (public_id,sender_id,receiver_id,created_by,applicant,subject,note,visit_date,membership_id)
        VALUES (?,?,?,?,?,?,?,?, (SELECT id FROM memberships WHERE current_user_id=?))')->execute([bin2hex(random_bytes(16)),$actor['agency'],$receiver,$actor['id'],
            ticketText($input['applicant'] ?? null,200),ticketText($input['subject'] ?? null,500),trim($note),$date,$actor['id']]);
    return (int)db()->lastInsertId();
}

function transitionTicket(array $actor,array $input,string $action): string
{
    $id = $input['id'];
    $row = ticket($actor,$id,true);
    [$before,$after] = match ($action) {
        'accept'=>['pending','processing'],
        'block'=>['processing','blocked'],
        'resolve'=>['blocked','processing'],
        'close'=>['processing','closed'],
    };
    ticketInput(is_int($input['version'] ?? null));
    if ($row['version'] !== $input['version'] || $row['status'] !== $before) {
        throw new RuntimeException('สถานะเปลี่ยนแล้ว กรุณาโหลดข้อมูลล่าสุด',409);
    }
    if ($action === 'block') {
        $message = ticketText($input['message'] ?? null,4000);
        db()->prepare('INSERT INTO messages (ticket_id,user_id,body) VALUES (?,?,?)')
            ->execute([$id,$actor['id'],$message]);
    }
    if ($action === 'close') {
        ticketInput(($input['received'] ?? null) === true);
    }
    db()->prepare("UPDATE tickets SET status=?,version=version+1,closed_at=IF(?='closed',UTC_TIMESTAMP(),NULL) WHERE id=?")
        ->execute([$after,$after,$id]);
    return $after;
}

function ticketAction(string $route,array $actor,array $input): array
{
    ticketScope($actor);
    if ($route==='tickets.resolve') {
        ticketInput(count($input)===1 && is_string($input['public_id'] ?? null)
            && preg_match('/^[0-9a-f]{32}$/D',$input['public_id'])===1);
        $stmt = db()->prepare('SELECT t.id FROM tickets t WHERE '.ticketScope($actor).' AND t.public_id=?');
        $stmt->execute([$actor['agency'],$input['public_id']]);
        $id = $stmt->fetchColumn();
        if (!$id) throw new RuntimeException('ไม่พบรายการ',404);
        return ['id'=>$id];
    }
    $fields = match ($route) {
        'tickets.destinations'=>[],
        'tickets.list'=>['q','from','to','receiver_id','status'],
        'tickets.get'=>['id'],
        'tickets.create'=>['receiver_id','applicant','subject','note','visit_date','request_id'],
        'tickets.transition'=>['id','version','request_id','action','message','received'],
        default=>throw new RuntimeException('ไม่พบคำสั่ง',404),
    };
    ticketInput(!array_diff(array_keys($input),$fields));
    if ($route === 'tickets.list') {
        return ticketList($actor,$input);
    }
    if ($route === 'tickets.get') {
        ticketInput(is_int($input['id'] ?? null));
        return ticketDetail($actor,$input['id']);
    }
    $create = $route === 'tickets.create';
    if ($actor['role'] !== ($route === 'tickets.transition' ? 'receiver' : 'sender')) {
        throw new RuntimeException('ไม่มีสิทธิ์ดำเนินการ',403);
    }
    if ($route === 'tickets.destinations') {
        $stmt = db()->prepare("SELECT a.id,a.code,a.name,a.type,a.district FROM agencies a
            WHERE a.active=1 AND a.id<>?
            AND EXISTS (SELECT 1 FROM account_access u WHERE u.agency_id=a.id AND u.role='receiver' AND u.active=1)
            ORDER BY a.name,a.district");
        $stmt->execute([$actor['agency']]);
        return $stmt->fetchAll();
    }
    $eventId = null;
    $id = transaction(function() use ($actor,$input,$create,&$eventId) {
        $action = $create ? 'create' : ($input['action'] ?? null);
        if (!$create) {
            ticketInput(is_int($input['id'] ?? null) && in_array($action,['accept','block','resolve','close'],true));
        }
        $request = $input['request_id'] ?? null;
        $prior = previousCommand($actor,$request,$action,$input['id'] ?? null);
        if ($prior !== null) {
            return $prior;
        }
        $id = $create ? createTicket($actor,$input) : $input['id'];
        $status = $create ? 'pending' : transitionTicket($actor,$input,$action);
        db()->prepare('INSERT INTO status_history (ticket_id,user_id,status,received,membership_id) VALUES (?,?,?,?, (SELECT id FROM memberships WHERE current_user_id=?))')
            ->execute([$id,$actor['id'],$status,(int)($status==='closed'),$actor['id']]);
        saveCommand($actor,$request,$action,$id,$id);
        $eventId = emitEvent(db(),$id,$create ? 'created' : 'status',$actor['id']);
        return $id;
    });
    if ($eventId !== null) {
        sendPushForEvent($eventId,$id,$create ? 'created' : 'status',$actor['id']);
    }
    return ticketDetail($actor,$id);
}
