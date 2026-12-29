<?php
declare(strict_types=1);

define('MOU_TEST_WORKER', true);
require __DIR__.'/bootstrap.php';
require __DIR__.'/../public/api.php';
require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

// Run the installed Web Push library through encryption and signing, without network access.
$mock = new MockHandler([new Response(201), new Response(410), new Response(403)]);
$client = new Client(['handler'=>$mock]);
$push = pushClient(generateVapidKeys(),$client);
$sub = [
    'endpoint'=>'https://fcm.googleapis.com/fcm/send/test',
    'p256dh'=>generateVapidKeys()['public'],
    'auth'=>rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'='),
];
same(true,validPushSubscription($sub));
same(false,validPushSubscription(['auth'=>'bad']+$sub));
same(false,validPushSubscription(['endpoint'=>'https://localhost/test']+$sub));
same(201,deliverPush($push,$sub,'{"title":"test"}',60));
$request = $mock->getLastRequest();
same('aes128gcm',$request->getHeaderLine('Content-Encoding'));
same('60',$request->getHeaderLine('TTL'));
same(true,str_starts_with($request->getHeaderLine('Authorization'),'vapid '));
same(false,str_contains((string)$request->getBody(),'"title":"test"'));
same(410,deliverPush($push,$sub,'{}',86400));
same(403,deliverPush($push,$sub,'{}',86400));

$users = fixture();
// Web Push subscription endpoints
same(403,api('push.key','admin')->status);
$pk = api('push.key','sender');
same(200,$pk->status);
same(true,strlen($pk->data['public_key']) > 40);
same($pk->data['public_key'],api('push.key','receiver')->data['public_key']);
same(422,api('push.subscribe','receiver',['endpoint'=>'http://insecure.test/push','p256dh'=>'k','auth'=>'a'])->status);
same(422,api('push.subscribe','receiver',['auth'=>'bad']+$sub)->status);
same(200,api('push.subscribe','receiver',$sub)->status);
same(422,api('push.test','receiver')->status);
same(404,api('push.test','sender',['endpoint'=>$sub['endpoint']])->status);
same(1,(int)db()->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn());
same(200,api('push.unsubscribe','receiver',['endpoint'=>$sub['endpoint']])->status);
same(0,(int)db()->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn());

foreach (['sender','receiver','colleague','other'] as $name) {
    same(200,api('push.subscribe',$name,['endpoint'=>$sub['endpoint'].'-'.$name]+$sub)->status);
}
$ticket = api('tickets.create','sender',[
    'receiver_id'=>$users['receiver']['agency'],'applicant'=>'สมมติ','subject'=>'ทดสอบ',
    'visit_date'=>'2099-01-01','request_id'=>'push-create',
])->data['id'];
$targets = array_column(pushRecipients($ticket,$users['sender']['id']),'endpoint');
sort($targets);
same([$sub['endpoint'].'-colleague',$sub['endpoint'].'-receiver'],$targets);
same([$sub['endpoint'].'-sender'],array_column(pushRecipients($ticket,$users['receiver']['id']),'endpoint'));
same([],pushRecipients($ticket,$users['other']['id']));
db()->exec("UPDATE users SET active=0 WHERE username='colleague'");
same([$sub['endpoint'].'-receiver'],array_column(pushRecipients($ticket,$users['sender']['id']),'endpoint'));
echo "PASS push\n";
