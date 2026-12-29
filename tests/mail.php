<?php
declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../public/api.php';
require_once __DIR__.'/../src/Mailer.php';

putenv('MOU_BASE_URL=https://example.test/mou/');
$users = fixture();
$db = db();
$db->exec("UPDATE agencies SET email=CONCAT(code,'@example.test'),email_verified=1");
$id = api('tickets.create','sender',[
    'applicant'=>'secret-name','subject'=>'secret-title','note'=>'secret-note','visit_date'=>'2099-01-01',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'new',
])->data['id'];
// Chat messages and status transitions must NOT enqueue emails.
foreach (['one','two'] as $key) {
    same(200,api('chat.send','sender',['id'=>$id,'text'=>'secret-chat','request_id'=>$key])->status);
}
same(200,api('tickets.transition','receiver',[
    'id'=>$id,'version'=>1,'request_id'=>'status','action'=>'accept',
])->status);
same(1,(int)$db->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn());

$out = [];
$send = function(string $to,string $subject,string $body,?string $html=null) use (&$out) {
    $out[] = [$to,$subject,$body,$html];
};
same(1,deliverBatch($db,function(...$mail) use ($send) {
    same(0,deliverBatch(connectDatabase(),$send));
    $send(...$mail);
}));
same(0,deliverBatch($db,$send));
same(1,count($out));
same('receiver@example.test',$out[0][0]);
same(false,str_contains($out[0][1].$out[0][2].$out[0][3],'secret'));
$publicId = $db->query('SELECT public_id FROM tickets WHERE id='.(int)$id)->fetchColumn();
same(true,str_contains($out[0][2],"https://example.test/mou/#ticket-$publicId"));
same(true,str_contains((string)$out[0][3],"https://example.test/mou/#ticket-$publicId"));

// Retry and failure backoff on a second created ticket.
$id2 = api('tickets.create','sender',[
    'applicant'=>'secret-2','subject'=>'secret-2','note'=>'','visit_date'=>'2099-01-02',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'new2',
])->data['id'];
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
same(array_fill(0,4,'receiver@example.test'),$attempts);
same(403,api('admin.mail','sender')->status);
$jobs = api('admin.mail','admin')->data;
same('failed',$jobs[0]['state']);
same(false,str_contains(json_encode($jobs),'secret'));

// Unverified email is not delivered until verified.
$id3 = api('tickets.create','sender',[
    'applicant'=>'secret-3','subject'=>'secret-3','note'=>'','visit_date'=>'2099-01-03',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'new3',
])->data['id'];
$db->exec("UPDATE agencies SET email_verified=0 WHERE code='receiver'");
same(0,deliverBatch($db,$send));
same(1,count($out));
$db->exec("UPDATE agencies SET email_verified=1 WHERE code='receiver'");
$db->exec("UPDATE mail_queue SET state='sending',available_at=NOW()-INTERVAL 1 HOUR,locked_at=NOW()-INTERVAL 1 HOUR,lock_token='old' WHERE state='retry'");
same(1,deliverBatch($db,$send));
same('receiver@example.test',$out[1][0]);
same(0,deliverBatch($db,$send));

// Insecure URL rejected.
putenv('MOU_BASE_URL=http://example.test/');
try {
    deliverBatch($db,$send);
    throw new LogicException('Insecure link accepted');
} catch (RuntimeException $e) {
    same('Invalid HTTPS application URL',$e->getMessage());
}
putenv('MOU_BASE_URL=https://example.test/mou/');
$id4 = api('tickets.create','sender',[
    'applicant'=>'secret-4','subject'=>'secret-4','note'=>'','visit_date'=>'2099-01-04',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'new4',
])->data['id'];
$db->exec("UPDATE agencies SET active=0 WHERE code='receiver'");
same(0,deliverBatch($db,$send));
same(2,count($out));
echo "PASS mail\n";
