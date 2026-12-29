<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

function hostingerSender(): Closure
{
    require_once __DIR__.'/../vendor/autoload.php';
    $user = getenv('MOU_SMTP_USER');
    $password = getenv('MOU_SMTP_PASSWORD');
    if (!filter_var($user,FILTER_VALIDATE_EMAIL) || $password===false || $password==='') {
        throw new RuntimeException('Missing SMTP configuration');
    }
    return static function(string $to,string $subject,string $body) use ($user,$password): bool {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = 'smtp.hostinger.com';
        $mail->Port = 465;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->SMTPOptions = ['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
        $mail->Timeout = 15;
        $mail->SMTPAuth = true;
        $mail->Username = $user;
        $mail->Password = $password;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom($user,'DOL MOU');
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->Body = $body;
        return $mail->send();
    };
}

function claimMail(PDO $db): ?array
{
    $row = $db->query("SELECT q.id,q.agency_id,q.created_at,q.attempts,q.state,e.ticket_id,e.kind,t.public_id,
        IF(a.active AND a.email_verified,a.email,NULL) recipient
        FROM mail_queue q JOIN events e ON e.id=q.event_id JOIN tickets t ON t.id=e.ticket_id JOIN agencies a ON a.id=q.agency_id
        WHERE q.state IN ('pending','retry') AND q.available_at<=NOW()
          AND (e.kind<>'message' OR q.created_at<=NOW()-INTERVAL 60 SECOND)
        ORDER BY q.id LIMIT 1")->fetch();
    if (!$row) {
        return null;
    }
    $row['token'] = bin2hex(random_bytes(16));
    if ($row['kind']==='message') {
        // The oldest message opens a fixed window for this ticket and direction.
        $db->prepare("UPDATE mail_queue q JOIN events e ON e.id=q.event_id
            SET q.state='sending',q.lock_token=?,q.locked_at=NOW()
            WHERE e.ticket_id=? AND e.kind='message' AND q.agency_id=?
              AND q.state=? AND q.attempts=? AND q.available_at<=NOW()
              AND q.created_at BETWEEN ? AND DATE_ADD(?,INTERVAL 60 SECOND)")
            ->execute([$row['token'],$row['ticket_id'],$row['agency_id'],$row['state'],$row['attempts'],
                       $row['created_at'],$row['created_at']]);
    } else {
        $db->prepare("UPDATE mail_queue SET state='sending',lock_token=?,locked_at=NOW() WHERE id=?")
            ->execute([$row['token'],$row['id']]);
    }
    return $row;
}

function deliverBatch(PDO $db,callable $send): int
{
    $base = getenv('MOU_BASE_URL') ?: '';
    if (!filter_var($base,FILTER_VALIDATE_URL) || !str_starts_with($base,'https://')
        || preg_match('/[?#@]/',$base)) {
        throw new RuntimeException('Invalid HTTPS application URL');
    }
    // One worker per database. Never hold a transaction across SMTP.
    if (!$db->query("SELECT GET_LOCK(CONCAT(DATABASE(),'.mail'),0)")->fetchColumn()) {
        return 0;
    }
    try {
        $db->exec("UPDATE mail_queue SET state='retry',lock_token=NULL,locked_at=NULL
            WHERE state='sending' AND locked_at<NOW()-INTERVAL 10 MINUTE");
        $finish = $db->prepare("UPDATE mail_queue SET state=?,attempts=attempts+1,
            available_at=DATE_ADD(NOW(),INTERVAL ? MINUTE),locked_at=NULL,lock_token=NULL
            WHERE state='sending' AND lock_token=?");
        $sent = 0;
        for ($i=0; $i<50 && ($row=claimMail($db)); $i++) {
            $url = $base.'#ticket-'.$row['public_id'];
            $ok = false;
            if (filter_var($row['recipient'],FILTER_VALIDATE_EMAIL)) {
                try {
                    $ok = $send($row['recipient'],'DOL MOU มีรายการอัปเดต',
                        "กรุณาเข้าสู่ระบบเพื่อตรวจสอบรายการ\n$url\nโปรดอย่าตอบกลับอีเมลนี้") !== false;
                } catch (Throwable) {
                    // Transport errors may contain credentials or addresses.
                    $ok = false;
                }
            }
            $delay = $ok ? 0 : ([1,5,30][$row['attempts']] ?? 0);
            $finish->execute([$ok ? 'sent' : ($delay ? 'retry' : 'failed'),$delay,$row['token']]);
            $sent += (int)$ok;
        }
        return $sent;
    } finally {
        $db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(),'.mail'))")->fetchColumn();
    }
}
