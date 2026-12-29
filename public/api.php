<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Admin.php';
require_once __DIR__.'/../src/Chat.php';
require_once __DIR__.'/../src/Push.php';
require_once __DIR__.'/../src/Stream.php';
require_once __DIR__.'/../src/Reports.php';

function dispatch(string $action,array $payload = []): mixed
{
    $touch = $action!=='events.list' && ($_SERVER['HTTP_X_MOU_BACKGROUND'] ?? '')!=='1';
    if ($action === 'session') {
        return sessionData($touch);
    }
    requireCsrf();
    if ($action === 'login') {
        return login($payload);
    }
    if ($action === 'registration.offices') {
        return registrationOffices();
    }
    if ($action === 'register.otp') {
        return requestRegisterOtp($payload);
    }
    if ($action === 'register') {
        return register($payload);
    }
    if ($action === 'password') {
        return changePassword($payload);
    }
    if ($action === 'logout') {
        if (isset($_SESSION['user_id'])) {
            audit($_SESSION['user_id'],'logout',$_SESSION['user_id']);
        }
        rotateSession();
        return sessionData();
    }
    $actor = actor($touch);
    if ($action === 'profile.update') {
        return updateProfile($actor,$payload);
    }
    if ($action === 'profile.emailOtp') {
        return requestProfileEmailOtp($actor,$payload);
    }
    if ($action === 'profile.emailVerify') {
        return verifyProfileEmailOtp($actor,$payload);
    }
    if ($action==='events.list') {
        ticketInput(count($payload)===1 && is_int($payload['cursor'] ?? null));
        return changes($actor,$payload['cursor']);
    }
    if ($action==='chat.send' || $action==='chat.read') {
        return chatAction($action,$actor,$payload);
    }
    if ($action==='reports.summary' || $action==='reports.csv') {
        $report = summary($actor,$payload);
        return $action==='reports.csv' ? reportCsv($report) : $report;
    }
    if ($action==='tickets.rate') {
        return rateTicket($actor,$payload);
    }
    if (str_starts_with($action,'push.')) {
        return pushAction($action,$actor,$payload);
    }
    if (str_starts_with($action,'tickets.')) {
        return ticketAction($action,$actor,$payload);
    }
    if (str_starts_with($action,'admin.')) {
        return adminAction($action,$actor,$payload);
    }
    throw new RuntimeException('ไม่พบคำสั่ง',404);
}

function readPayload(string $action): array
{
    if ($_FILES || $_POST) {
        throw new RuntimeException('ไม่รองรับไฟล์หรือแบบฟอร์ม',415);
    }
    if ($action === 'session' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        return [];
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new RuntimeException('วิธีส่งข้อมูลไม่ถูกต้อง',405);
    }
    if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        throw new RuntimeException('กรุณาส่งข้อมูล JSON',415);
    }
    $body = file_get_contents('php://input',false,null,0,65537);
    if (strlen($body)>65536) {
        throw new RuntimeException('ข้อมูลยาวเกินไป',413);
    }
    $payload = json_decode($body,true,16);
    if (!is_array($payload) || !str_starts_with(ltrim($body),'{')) {
        throw new RuntimeException('ข้อมูลไม่ถูกต้อง',400);
    }
    foreach ($payload as $key=>$value) {
        if (is_array($value) || preg_match('/file|attachment|upload|base64/i',(string)$key)) {
            throw new RuntimeException('ไม่รองรับไฟล์หรือข้อมูลซ้อน',415);
        }
    }
    return $payload;
}

if (PHP_SAPI !== 'cli') {
    ini_set('display_errors','0');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        startMouSession();
        $action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
        echo json_encode(['data'=>dispatch($action,readPayload($action))],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $known = $e instanceof RuntimeException && !$e instanceof PDOException
            && (($e->getCode()>=400 && $e->getCode()<500) || $e->getCode()===503);
        http_response_code($known ? $e->getCode() : 500);
        echo json_encode(['error'=>$known ? $e->getMessage() : 'ระบบขัดข้อง กรุณาลองใหม่'],JSON_UNESCAPED_UNICODE);
    }
}
