<?php
declare(strict_types=1);

require_once __DIR__.'/Auth.php';
require_once __DIR__.'/Mailer.php';

function validEmail(mixed $email): string
{
    if (!is_string($email) || str_contains($email,"\0")) {
        throw new RuntimeException('กรุณากรอกอีเมลที่ถูกต้อง',422);
    }
    $clean = strtolower(trim($email));
    if ($clean === '' || strlen($clean) > 254 || !filter_var($clean,FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('กรุณากรอกอีเมลที่ถูกต้อง',422);
    }
    return $clean;
}

function sendEmailOtp(string $purpose, string $email, ?int $userId = null): array
{
    if (!in_array($purpose,['register','email_change'],true)) {
        throw new InvalidArgumentException('Invalid OTP purpose');
    }
    $db = db();
    $db->exec('DELETE FROM email_otps WHERE created_at <= UTC_TIMESTAMP() - INTERVAL 1 DAY');

    $ip = substr(hash('sha256',$_SERVER['REMOTE_ADDR'] ?? ''),0,40);
    $ipCheck = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at>UTC_TIMESTAMP()-INTERVAL 15 MINUTE');
    $ipCheck->execute([$ip]);
    if ((int)$ipCheck->fetchColumn() >= 20) {
        throw new RuntimeException('ลองหลายครั้งเกินไป กรุณาลองใหม่ใน 15 นาที',429);
    }

    $recent = $db->prepare('SELECT COUNT(*) cnt, MAX(created_at) latest FROM email_otps
        WHERE purpose=? AND email=? AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE');
    $recent->execute([$purpose,$email]);
    $stats = $recent->fetch();
    if ((int)$stats['cnt'] >= 5) {
        throw new RuntimeException('ขอรหัส OTP บ่อยเกินไป กรุณาลองใหม่ใน 15 นาที',429);
    }
    if ($stats['latest'] !== null) {
        $age = $db->prepare('SELECT TIMESTAMPDIFF(SECOND, ?, UTC_TIMESTAMP())');
        $age->execute([$stats['latest']]);
        if ((int)$age->fetchColumn() < 60) {
            throw new RuntimeException('กรุณารอ 60 วินาทีก่อนขอรหัส OTP ใหม่',429);
        }
    }

    $code = str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
    $hash = hash('sha256',$code);
    $id = transaction(function() use ($db,$purpose,$userId,$email,$hash) {
        if ($userId !== null) {
            $db->prepare('UPDATE email_otps SET used_at=UTC_TIMESTAMP() WHERE purpose=? AND user_id=? AND used_at IS NULL')
                ->execute([$purpose,$userId]);
        } else {
            $db->prepare('UPDATE email_otps SET used_at=UTC_TIMESTAMP() WHERE purpose=? AND email=? AND used_at IS NULL')
                ->execute([$purpose,$email]);
        }
        $db->prepare('INSERT INTO email_otps (purpose,user_id,email,code_hash,expires_at)
            VALUES (?,?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)')->execute([$purpose,$userId,$email,$hash]);
        return (int)$db->lastInsertId();
    });

    try {
        [$subject,$text,$html] = otpMailContent($code,$purpose);
        $send = otpSender();
        if ($send($email,$subject,$text,$html) === false) {
            throw new RuntimeException('Send failed');
        }
    } catch (Throwable) {
        $db->prepare('DELETE FROM email_otps WHERE id=?')->execute([$id]);
        throw new RuntimeException('ไม่สามารถส่งรหัส OTP ทางอีเมลได้ กรุณาตรวจสอบการตั้งค่าอีเมลหรือลองใหม่',503);
    }

    return ['sent'=>true,'email'=>$email,'expires_in'=>600];
}

function verifyEmailOtpId(string $purpose, string $email, mixed $code, ?int $userId = null): int
{
    if (!is_string($code) || preg_match('/^\d{6}$/D',trim($code)) !== 1) {
        throw new RuntimeException('กรุณากรอกรหัส OTP 6 หลัก',422);
    }
    $clean = trim($code);
    $db = db();
    if ($userId !== null) {
        $stmt = $db->prepare('SELECT id,code_hash,attempts,expires_at<=UTC_TIMESTAMP() expired FROM email_otps
            WHERE purpose=? AND user_id=? AND email=? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$purpose,$userId,$email]);
    } else {
        $stmt = $db->prepare('SELECT id,code_hash,attempts,expires_at<=UTC_TIMESTAMP() expired FROM email_otps
            WHERE purpose=? AND user_id IS NULL AND email=? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$purpose,$email]);
    }
    $row = $stmt->fetch();
    if (!$row || $row['expired']) {
        throw new RuntimeException('รหัส OTP หมดอายุหรือไม่ถูกต้อง กรุณาขอรหัสใหม่',422);
    }
    if ((int)$row['attempts'] >= 5) {
        throw new RuntimeException('กรอกรหัส OTP ผิดเกินกำหนด กรุณาขอรหัสใหม่',429);
    }
    if (!hash_equals($row['code_hash'],hash('sha256',$clean))) {
        $db->prepare('UPDATE email_otps SET attempts=attempts+1 WHERE id=?')->execute([$row['id']]);
        throw new RuntimeException('รหัส OTP ไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง',422);
    }
    return (int)$row['id'];
}

function consumeEmailOtpInTx(int $otpId): void
{
    $stmt = db()->prepare('UPDATE email_otps SET used_at=UTC_TIMESTAMP()
        WHERE id=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()');
    $stmt->execute([$otpId]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('รหัส OTP ถูกใช้งานแล้วหรือหมดอายุ กรุณาขอรหัสใหม่',422);
    }
}

function updateProfile(array $actor, array $input): array
{
    if (array_diff(array_keys($input),['display_name'])) {
        throw new RuntimeException('ข้อมูลไม่ถูกต้อง',422);
    }
    $name = $input['display_name'] ?? null;
    if (!is_string($name) || str_contains($name,"\0")) {
        throw new RuntimeException('กรุณากรอกชื่อ-นามสกุล',422);
    }
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 150) {
        throw new RuntimeException('กรุณากรอกชื่อ-นามสกุลไม่เกิน 150 ตัวอักษร',422);
    }
    transaction(function() use ($actor,$name) {
        db()->prepare('UPDATE users SET display_name=? WHERE id=?')->execute([$name,$actor['id']]);
        audit($actor['id'],'profile.update',$actor['id']);
    });
    return sessionData();
}

function requestProfileEmailOtp(array $actor, array $input): array
{
    if (array_diff(array_keys($input),['email'])) {
        throw new RuntimeException('ข้อมูลไม่ถูกต้อง',422);
    }
    $email = validEmail($input['email'] ?? null);
    $stmt = db()->prepare('SELECT email,email_verified FROM users WHERE id=?');
    $stmt->execute([$actor['id']]);
    $current = $stmt->fetch();
    if ($current && $current['email_verified'] && strtolower((string)$current['email']) === $email) {
        throw new RuntimeException('อีเมลนี้ใช้งานอยู่แล้ว',422);
    }
    return sendEmailOtp('email_change',$email,$actor['id']);
}

function verifyProfileEmailOtp(array $actor, array $input): array
{
    if (array_diff(array_keys($input),['email','otp'])) {
        throw new RuntimeException('ข้อมูลไม่ถูกต้อง',422);
    }
    $email = validEmail($input['email'] ?? null);
    $otpId = verifyEmailOtpId('email_change',$email,$input['otp'] ?? null,$actor['id']);
    transaction(function() use ($actor,$email,$otpId) {
        consumeEmailOtpInTx($otpId);
        db()->prepare('UPDATE users SET email=?,email_verified=1 WHERE id=?')->execute([$email,$actor['id']]);
        audit($actor['id'],'profile.email',$actor['id']);
    });
    return sessionData();
}
