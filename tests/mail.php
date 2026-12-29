<?php
declare(strict_types=1);

require __DIR__.'/bootstrap.php';
require __DIR__.'/../public/api.php';
require __DIR__.'/../src/Mailer.php';

putenv('MOU_BASE_URL=https://example.test/mou/');
$users = fixture();
$db = db();
$db->exec("UPDATE agencies SET email=CONCAT(code,'@example.test'),email_verified=1");
$id = api('tickets.create','sender',[
    'applicant'=>'secret-name','subject'=>'secret-title','note'=>'secret-note','visit_date'=>'2099-01-01',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'new',
])->data['id'];
foreach (['one','two'] as $key) {
    same(200,api('chat.send','sender',['id'=>$id,'text'=>'secret-chat','request_id'=>$key])->status);
}
$out = [];
$send = function(string $to,string $subject,string $body) use (&$out) {
    $out[] = [$to,$subject,$body];
};
same(1,deliverBatch($db,$send)); // New ticket immediately, chat waits for grouping.
same(0,deliverBatch($db,$send));
same('receiver@example.test',$out[0][0]);
$db->exec("UPDATE mail_queue SET created_at=NOW()-INTERVAL 61 SECOND WHERE state='pending'");
same(1,deliverBatch($db,function(...$mail) use ($send) {
    same(0,deliverBatch(connectDatabase(),$send));
    $send(...$mail);
}));
same(2,count($out));
same(3,$db->query("SELECT COUNT(*) FROM mail_queue WHERE state='sent'")->fetchColumn());
$publicId = $db->query('SELECT public_id FROM tickets WHERE id='.(int)$id)->fetchColumn();
foreach ($out as [$to,$subject,$body]) {
    same('receiver@example.test',$to);
    same(false,str_contains($subject.$body,'secret'));
    same(true,str_contains($body,"https://example.test/mou/#ticket-$publicId"));
}

same(200,api('tickets.transition','receiver',[
    'id'=>$id,'version'=>1,'request_id'=>'status','action'=>'accept',
])->status);
$attempts = [];
$fail = function(string $to) use (&$attempts) {
    $attempts[] = $to;
    throw new RuntimeException('secret SMTP diagnostics');
};
foreach ([1,5,30,null] as $i=>$minutes) {
    same(0,deliverBatch($db,$fail));
    $row = $db->query("SELECT state,attempts,TIMESTAMPDIFF(SECOND,NOW(),available_at) delay_seconds
        FROM mail_queue ORDER BY id DESC LIMIT 1")->fetch();
    same($minutes ? 'retry' : 'failed',$row['state']);
    same($i+1,$row['attempts']);
    if ($minutes) {
        same(true,abs($row['delay_seconds']-$minutes*60)<=2);
        same(0,deliverBatch($db,$fail));
        $db->exec("UPDATE mail_queue SET available_at=NOW() WHERE state='retry'");
    }
}
same(array_fill(0,4,'DOL15@example.test'),$attempts);
same(1,$db->query('SELECT COUNT(*) FROM tickets')->fetchColumn());
same(403,api('admin.mail','sender')->status);
$jobs = api('admin.mail','admin')->data;
same('failed',$jobs[0]['state']);
same(false,str_contains(json_encode($jobs),'secret'));

same(200,api('chat.send','receiver',['id'=>$id,'text'=>'secret','request_id'=>'reply'])->status);
$db->exec("UPDATE mail_queue SET created_at=NOW()-INTERVAL 61 SECOND WHERE state='pending'");
$db->exec("UPDATE agencies SET email_verified=0 WHERE code='DOL15'");
same(0,deliverBatch($db,$send));
same(2,count($out));
$db->exec("UPDATE agencies SET email_verified=1 WHERE code='DOL15'");
$db->exec("UPDATE mail_queue SET state='sending',available_at=NOW()-INTERVAL 1 HOUR,locked_at=NOW()-INTERVAL 1 HOUR,lock_token='old' WHERE state='retry'");
same(1,deliverBatch($db,$send));
same('DOL15@example.test',$out[2][0]);
same(0,deliverBatch($db,$send));

putenv('MOU_BASE_URL=http://example.test/');
try {
    deliverBatch($db,$send);
    throw new LogicException('Insecure link accepted');
} catch (RuntimeException $e) {
    same('Invalid HTTPS application URL',$e->getMessage());
}
putenv('MOU_BASE_URL=https://example.test/mou/');
foreach (['early','late'] as $key) {
    same(200,api('chat.send','sender',['id'=>$id,'text'=>'secret','request_id'=>$key])->status);
    if ($key==='early') {
        $db->exec("UPDATE mail_queue SET created_at=NOW()-INTERVAL 90 SECOND WHERE state='pending'");
    }
}
same(1,deliverBatch($db,$send));
same(1,$db->query("SELECT COUNT(*) FROM mail_queue WHERE state='pending'")->fetchColumn());
$db->exec("UPDATE agencies SET active=0 WHERE code='receiver'");
$db->exec("UPDATE mail_queue SET created_at=NOW()-INTERVAL 61 SECOND WHERE state='pending'");
same(0,deliverBatch($db,$send));
same(4,count($out));
echo "PASS mail\n";
