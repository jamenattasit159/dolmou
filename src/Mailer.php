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
    return static function(string $to,string $subject,string $body,?string $html=null) use ($user,$password): bool {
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
        $mail->setFrom($user,'ระบบแจ้งข้อมูลล่วงหน้า DOL MOU');
        $mail->addAddress($to);
        $mail->Subject = $subject;
        if ($html !== null) {
            $mail->isHTML(true);
            $mail->Body = $html;
            $mail->AltBody = $body;
        } else {
            $mail->Body = $body;
        }
        return $mail->send();
    };
}

function otpSender(?callable $override = null): callable
{
    static $custom = null;
    if (func_num_args() === 1) {
        $custom = $override;
    }
    return $custom ?? hostingerSender();
}

function otpMailContent(string $code, string $purpose): array
{
    $title = $purpose === 'register' ? 'ยืนยันอีเมลสำหรับการสมัครใช้งาน' : 'ยืนยันการเปลี่ยนอีเมล';
    $subject = "รหัส OTP $code — $title (ระบบ DOL MOU)";
    $text = "$title — ระบบแจ้งข้อมูลล่วงหน้า DOL MOU\n\n"
        ."รหัสยืนยัน (OTP) ของท่านคือ: $code\n"
        ."รหัสนี้มีอายุการใช้งาน 10 นาที และใช้ได้เพียงครั้งเดียว\n\n"
        ."หากท่านไม่ได้ทำรายการนี้ กรุณาเพิกเฉยต่ออีเมลฉบับนี้\n"
        ."--\n"
        ."ระบบแจ้งข้อมูลล่วงหน้า (DOL MOU) สำนักงานที่ดินจังหวัดอ่างทอง";

    $e = static fn(string $s): string => htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html = '<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        .'<body style="margin:0;padding:32px 16px;background:#f5f5f5;font-family:\'Noto Sans Thai\',Tahoma,Arial,sans-serif;color:#111111;">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #d4d4d4;">'
        .'<tr><td style="padding:24px 28px 18px;border-top:3px solid #102f61;border-bottom:1px solid #e5e5e5;">'
        .'<div style="font-size:12px;letter-spacing:1.2px;color:#555555;text-transform:uppercase;">Department of Lands</div>'
        .'<div style="font-size:18px;font-weight:700;color:#102f61;margin-top:4px;">ระบบแจ้งข้อมูลล่วงหน้า (DOL MOU)</div>'
        .'</td></tr>'
        .'<tr><td style="padding:26px 28px;">'
        .'<p style="margin:0 0 14px;font-size:15px;font-weight:600;color:#111111;">'.$e($title).'</p>'
        .'<p style="margin:0 0 18px;font-size:14px;line-height:1.7;color:#333333;">กรุณานำรหัส OTP 6 หลักด้านล่างไปกรอกเพื่อยืนยันอีเมลของท่าน รหัสนี้มีอายุ 10 นาที</p>'
        .'<div style="margin:0 0 20px;padding:16px;background:#f4f7fb;border:1px solid #dce3ed;border-radius:8px;text-align:center;font-size:30px;font-weight:700;letter-spacing:8px;color:#102f61;">'.$e($code).'</div>'
        .'<p style="margin:0;font-size:12px;line-height:1.6;color:#666666;">หากท่านไม่ได้ทำรายการนี้ กรุณาเพิกเฉยต่ออีเมลฉบับนี้ โปรดอย่าแจ้งรหัสนี้ให้ผู้อื่นทราบ</p>'
        .'</td></tr></table></body></html>';
    return [$subject,$text,$html];
}

function mailContent(array $row,string $url): array
{
    $case = 'MOU-'.str_pad((string)(int)$row['ticket_id'],max(6,strlen((string)(int)$row['ticket_id'])),'0',STR_PAD_LEFT);
    $agency = (string)($row['agency_name'] ?? '');
    $subject = "แจ้งรายการข้อมูลล่วงหน้าใหม่ เลขที่ $case — ระบบ DOL MOU";
    $text = "เรียน $agency\n\n"
        ."สำนักงานที่ดินจังหวัดอ่างทองได้ส่งรายการแจ้งข้อมูลล่วงหน้าใหม่ถึงหน่วยงานของท่าน\n"
        ."เลขที่รายการ: $case\n\n"
        ."กรุณาเข้าสู่ระบบเพื่อตรวจสอบรายละเอียดและดำเนินการรับเรื่อง:\n"
        ."$url\n\n"
        ."--\n"
        ."ระบบแจ้งข้อมูลล่วงหน้า (DOL MOU) สำนักงานที่ดินจังหวัดอ่างทอง\n"
        ."อีเมลนี้ส่งโดยระบบอัตโนมัติ โปรดอย่าตอบกลับ";

    $e = static fn(string $s): string => htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html = '<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        .'<body style="margin:0;padding:32px 16px;background:#f5f5f5;font-family:\'Noto Sans Thai\',Tahoma,Arial,sans-serif;color:#111111;">'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #d4d4d4;">'
        .'<tr><td style="padding:28px 32px 20px;border-top:3px solid #111111;border-bottom:1px solid #e5e5e5;">'
        .'<div style="font-size:12px;letter-spacing:1.2px;color:#555555;text-transform:uppercase;">Department of Lands</div>'
        .'<div style="font-size:19px;font-weight:700;color:#111111;margin-top:4px;">สำนักงานที่ดินจังหวัดอ่างทอง</div>'
        .'<div style="font-size:13px;color:#555555;margin-top:2px;">ระบบแจ้งข้อมูลล่วงหน้า (DOL MOU)</div>'
        .'</td></tr>'
        .'<tr><td style="padding:28px 32px;">'
        .'<p style="margin:0 0 16px;font-size:15px;line-height:1.7;color:#111111;">เรียน '.$e($agency).'</p>'
        .'<p style="margin:0 0 22px;font-size:15px;line-height:1.7;color:#333333;">สำนักงานที่ดินจังหวัดอ่างทองได้ส่งรายการแจ้งข้อมูลล่วงหน้าใหม่ถึงหน่วยงานของท่าน กรุณาเข้าสู่ระบบเพื่อตรวจสอบรายละเอียดและดำเนินการรับเรื่อง</p>'
        .'<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-top:1px solid #d4d4d4;border-bottom:1px solid #d4d4d4;background:#fafafa;margin-bottom:26px;">'
        .'<tr><td style="padding:14px 16px;width:36%;font-size:13px;color:#555555;">เลขที่รายการ</td>'
        .'<td style="padding:14px 16px;font-size:16px;font-weight:700;color:#111111;letter-spacing:0.3px;">'.$e($case).'</td></tr>'
        .'<tr><td style="padding:12px 16px;border-top:1px solid #e5e5e5;font-size:13px;color:#555555;">หน่วยงานผู้ส่ง</td>'
        .'<td style="padding:12px 16px;border-top:1px solid #e5e5e5;font-size:14px;color:#111111;">สำนักงานที่ดินจังหวัดอ่างทอง</td></tr>'
        .'</table>'
        .'<div style="margin:0 0 24px;">'
        .'<a href="'.$e($url).'" style="display:inline-block;background:#111111;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:12px 24px;border-radius:4px;">เปิดดูรายละเอียดรายการ</a>'
        .'</div>'
        .'<p style="margin:0;font-size:12px;line-height:1.7;color:#666666;word-break:break-all;">หากไม่สามารถกดปุ่มด้านบนได้ กรุณาคัดลอกลิงก์ด้านล่างเพื่อเปิดในเบราว์เซอร์<br>'
        .'<a href="'.$e($url).'" style="color:#111111;text-decoration:underline;">'.$e($url).'</a></p>'
        .'</td></tr>'
        .'<tr><td style="padding:16px 32px;border-top:1px solid #e5e5e5;background:#fafafa;font-size:12px;color:#666666;line-height:1.6;">'
        .'อีเมลนี้ส่งโดยระบบอัตโนมัติ เพื่อคุ้มครองข้อมูลส่วนบุคคล ระบบจะไม่แสดงรายละเอียดผู้ขอในอีเมล<br>'
        .'โปรดอย่าตอบกลับอีเมลนี้'
        .'</td></tr></table></body></html>';
    return [$subject,$text,$html];
}

function agencyMailRecipients(PDO $db,int $agencyId,?string $agencyEmail): array
{
    $list = [];
    if ($agencyEmail !== null && filter_var($agencyEmail,FILTER_VALIDATE_EMAIL)) {
        $list[strtolower($agencyEmail)] = $agencyEmail;
    }
    $stmt = $db->prepare("SELECT DISTINCT email FROM account_access
        WHERE agency_id=? AND active=1 AND email_verified=1 AND email IS NOT NULL AND email<>''");
    $stmt->execute([$agencyId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
        if (filter_var($email,FILTER_VALIDATE_EMAIL)) {
            $key = strtolower($email);
            $list[$key] ??= $email;
        }
    }
    return array_values($list);
}

function claimMail(PDO $db): ?array
{
    $row = $db->query("SELECT q.id,q.agency_id,q.created_at,q.attempts,q.state,e.ticket_id,e.kind,t.public_id,
        a.name agency_name,a.active agency_active,IF(a.active AND a.email_verified,a.email,NULL) recipient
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
            $recipients = $row['agency_active']
                ? agencyMailRecipients($db,(int)$row['agency_id'],$row['recipient'])
                : [];
            $ok = false;
            if ($recipients) {
                [$subject,$text,$html] = mailContent($row,$url);
                $allOk = true;
                foreach ($recipients as $to) {
                    try {
                        if ($send($to,$subject,$text,$html) === false) {
                            $allOk = false;
                        }
                    } catch (Throwable) {
                        // Transport errors may contain credentials or addresses.
                        $allOk = false;
                    }
                }
                $ok = $allOk;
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
