<?php
declare(strict_types=1);

require_once __DIR__.'/Auth.php';

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

function generateVapidKeys(): array
{
    $cfg = ['curve_name'=>'prime256v1','private_key_type'=>OPENSSL_KEYTYPE_EC];
    if (is_file('C:\\xampp\\php\\extras\\ssl\\openssl.cnf')) {
        $cfg['config'] = 'C:\\xampp\\php\\extras\\ssl\\openssl.cnf';
    }
    $key = openssl_pkey_new($cfg);
    if ($key === false) {
        require_once __DIR__.'/../vendor/autoload.php';
        $generated = VAPID::createVapidKeys();
        return ['public'=>$generated['publicKey'],'private'=>$generated['privateKey']];
    }
    $det = openssl_pkey_get_details($key);
    $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s),'+/','-_'),'=');
    return [
        'public'=>$b64("\x04".str_pad($det['ec']['x'],32,"\0",STR_PAD_LEFT).str_pad($det['ec']['y'],32,"\0",STR_PAD_LEFT)),
        'private'=>$b64(str_pad($det['ec']['d'],32,"\0",STR_PAD_LEFT)),
    ];
}

function vapidKeys(): array
{
    $pub = getenv('MOU_VAPID_PUBLIC');
    $priv = getenv('MOU_VAPID_PRIVATE');
    if (is_string($pub) && $pub !== '' && is_string($priv) && $priv !== '') {
        return ['public'=>$pub,'private'=>$priv];
    }
    $db = db();
    $rows = $db->query("SELECT k,v FROM settings WHERE k IN ('vapid_public','vapid_private')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!empty($rows['vapid_public']) && !empty($rows['vapid_private'])) {
        return ['public'=>$rows['vapid_public'],'private'=>$rows['vapid_private']];
    }
    $generated = generateVapidKeys();
    // Concurrent first visits must store both halves of the same key pair.
    $db->prepare('INSERT IGNORE INTO settings (k,v) VALUES (?,?),(?,?)')
        ->execute(['vapid_public',$generated['public'],'vapid_private',$generated['private']]);
    $rows = $db->query("SELECT k,v FROM settings WHERE k IN ('vapid_public','vapid_private')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['public'=>$rows['vapid_public'],'private'=>$rows['vapid_private']];
}

function pushAction(string $action,array $actor,array $input): array
{
    if (!in_array($actor['role'],['sender','receiver'],true)) {
        throw new RuntimeException('ไม่มีสิทธิ์ใช้งานการแจ้งเตือน',403);
    }
    if ($action === 'push.key') {
        if ($input !== []) {
            throw new RuntimeException('กรุณาตรวจสอบข้อมูลอีกครั้ง',422);
        }
        return ['public_key'=>vapidKeys()['public']];
    }
    if ($action === 'push.subscribe') {
        if (count($input)!==3 || !validPushSubscription($input)) {
            throw new RuntimeException('ข้อมูลการสมัครแจ้งเตือนไม่ถูกต้อง หรือผู้ให้บริการ Push ยังไม่รองรับ',422);
        }
        ['endpoint'=>$endpoint,'p256dh'=>$p256dh,'auth'=>$auth] = $input;
        db()->prepare('INSERT INTO push_subscriptions (user_id,endpoint,p256dh,auth) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),p256dh=VALUES(p256dh),auth=VALUES(auth)')
            ->execute([$actor['id'],$endpoint,$p256dh,$auth]);
        return ['subscribed'=>true];
    }
    if ($action === 'push.unsubscribe') {
        $endpoint = $input['endpoint'] ?? '';
        if (count($input) !== 1 || !is_string($endpoint) || $endpoint === '' || strlen($endpoint)>500) {
            throw new RuntimeException('ข้อมูลไม่ถูกต้อง',422);
        }
        db()->prepare('DELETE FROM push_subscriptions WHERE user_id=? AND endpoint=?')
            ->execute([$actor['id'],$endpoint]);
        return ['subscribed'=>false];
    }
    if ($action === 'push.test') {
        $endpoint = $input['endpoint'] ?? null;
        if (count($input)!==1 || !is_string($endpoint) || $endpoint==='') {
            throw new RuntimeException('กรุณาเลือกอุปกรณ์ทดสอบ',422);
        }
        $stmt = db()->prepare('SELECT id,endpoint,p256dh,auth FROM push_subscriptions WHERE user_id=? AND endpoint=?');
        $stmt->execute([$actor['id'],$endpoint]);
        $sub = $stmt->fetch();
        if (!$sub) {
            throw new RuntimeException('กรุณาเปิดการแจ้งเตือนบนเครื่องนี้อีกครั้ง',404);
        }
        $payload = json_encode([
            'title'=>'DOL MOU · ทดสอบการแจ้งเตือน',
            'body'=>'อุปกรณ์นี้รับการแจ้งเตือนจากระบบได้แล้ว',
            'url'=>'./',
            'tag'=>'mou-test',
        ],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $status = sendPushBatch([$sub],$payload,60);
        if (in_array($status,[404,410],true)) {
            throw new RuntimeException('การลงทะเบียนหมดอายุ กรุณาเปิดการแจ้งเตือนอีกครั้ง',410);
        }
        if ($status<200 || $status>=300) {
            $reason = match ($status) {
                401,403 => 'ผู้ให้บริการปฏิเสธการยืนยันตัวตน กรุณาตรวจสอบ VAPID และ MOU_BASE_URL',
                0 => 'กรุณาตรวจสอบการเชื่อมต่อและบันทึกข้อผิดพลาดของเซิร์ฟเวอร์',
                default => "ผู้ให้บริการตอบกลับ HTTP $status",
            };
            throw new RuntimeException('ส่ง Push ไม่สำเร็จ · '.$reason,422);
        }
        return ['sent'=>1];
    }
    throw new RuntimeException('ไม่พบคำสั่ง',404);
}

function validPushSubscription(array $sub): bool
{
    $url = $sub['endpoint'] ?? null;
    if (!is_string($url) || strlen($url)>500 || !filter_var($url,FILTER_VALIDATE_URL)
        || !preg_match('~^https://(?:fcm\.googleapis\.com|(?:[a-z0-9-]+\.)*push\.services\.mozilla\.com|(?:[a-z0-9-]+\.)*push\.apple\.com|(?:[a-z0-9-]+\.)*notify\.windows\.com)/~iD',$url)) {
        return false;
    }
    foreach (['p256dh'=>65,'auth'=>16] as $field=>$length) {
        $value = $sub[$field] ?? null;
        if (!is_string($value) || strlen($value)>90) return false;
        $bytes = base64_decode(strtr($value,'-_','+/'),true);
        if ($bytes===false || strlen($bytes)!==$length || ($field==='p256dh' && $bytes[0]!=="\x04")) return false;
    }
    return true;
}

function pushClient(array $keys,?\Psr\Http\Client\ClientInterface $client=null): WebPush
{
    require_once __DIR__.'/../vendor/autoload.php';
    $subject = getenv('MOU_BASE_URL') ?: '';
    if (!str_starts_with($subject,'https://')) {
        $subject = 'mailto:noreply@localhost';
    }
    return new WebPush(['VAPID'=>[
        'subject'=>$subject,'publicKey'=>$keys['public'],'privateKey'=>$keys['private'],
    ]],[], $client ?? new \GuzzleHttp\Client(['timeout'=>5,'connect_timeout'=>5,'allow_redirects'=>false]));
}

function deliverPush(WebPush $push,array $sub,string $payload,int $ttl): int
{
    $device = new Subscription($sub['endpoint'],$sub['p256dh'],$sub['auth'],'aes128gcm');
    $report = $push->sendOneNotification($device,$payload,['TTL'=>$ttl]);
    return $report->getResponse()?->getStatusCode() ?? 0;
}

// Return the status for a single-device test. A bad device must not block other recipients.
function sendPushBatch(array $subs,string $payload,int $ttl): int
{
    $status = 0;
    $push = pushClient(vapidKeys());
    foreach ($subs as $sub) {
        try {
            $status = validPushSubscription($sub) ? deliverPush($push,$sub,$payload,$ttl) : 400;
            if (in_array($status,[404,410],true)) {
                db()->prepare('DELETE FROM push_subscriptions WHERE id=? AND auth=?')->execute([$sub['id'],$sub['auth']]);
            } elseif ($status<200 || $status>=300) {
                error_log('Web Push subscription '.$sub['id'].' failed, HTTP '.$status);
            }
        } catch (Throwable $e) {
            $status = 0;
            error_log('Web Push subscription '.$sub['id'].' failed, '.get_class($e));
        }
    }
    return $status;
}

function pushRecipients(int $ticketId,int $actorId): array
{
    $stmt = db()->prepare('SELECT t.public_id,ps.id,ps.endpoint,ps.p256dh,ps.auth
        FROM tickets t
        JOIN account_access actor ON actor.id=? AND actor.agency_id IN (t.sender_id,t.receiver_id)
        JOIN account_access target ON target.agency_id=IF(actor.agency_id=t.sender_id,t.receiver_id,t.sender_id)
            AND target.active=1 AND target.id<>actor.id
        JOIN agencies dest ON dest.id=target.agency_id AND dest.active=1
        JOIN push_subscriptions ps ON ps.user_id=target.id
        WHERE t.id=?');
    $stmt->execute([$actorId,$ticketId]);
    return $stmt->fetchAll();
}

function sendPushForEvent(int $eventId,int $ticketId,string $kind,int $actorId): void
{
    if (getenv('MOU_ENV') === 'test') {
        return;
    }
    try {
        $subs = pushRecipients($ticketId,$actorId);
        if (!$subs) return;
        $payload = json_encode(['id'=>$eventId,'ticket_id'=>$ticketId,'public_id'=>$subs[0]['public_id'],'kind'=>$kind],JSON_THROW_ON_ERROR);
        sendPushBatch($subs,$payload,86400);
    } catch (Throwable $e) {
        // Never expose endpoint URLs or keys, or fail the originating action.
        error_log('Web Push delivery failed, '.get_class($e));
    }
}
