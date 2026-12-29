<?php
declare(strict_types=1);

if (($argv[1] ?? '') === 'accept') {
    define('MOU_TEST_WORKER',true);
}
require __DIR__.'/bootstrap.php';
require __DIR__.'/../public/api.php';

if (defined('MOU_TEST_WORKER')) {
    loginAs($argv[2]);
    echo "ready\n";
    fgets(STDIN);
    echo api('tickets.transition',null,['id'=>(int)$argv[3],'action'=>'accept',
        'version'=>1,'request_id'=>'accept-'.$argv[2]])->status;
    exit;
}

function concurrentAcceptStatuses(int $id): array
{
    $workers = [];
    foreach (['receiver','colleague'] as $name) {
        $proc = proc_open([PHP_BINARY,__FILE__,'accept',$name,(string)$id],
            [['pipe','r'],['pipe','w'],STDERR],$pipes);
        $workers[] = [$proc,$pipes[0],$pipes[1]];
        same('ready',trim(fgets($pipes[1])));
    }
    foreach ($workers as [, $in]) {
        fwrite($in,"go\n");
        fclose($in);
    }
    $statuses = [];
    foreach ($workers as [$proc,, $out]) {
        $statuses[] = (int)stream_get_contents($out);
        fclose($out);
        same(0,proc_close($proc));
    }
    sort($statuses);
    return $statuses;
}

$users = fixture();
$receiver = $users['receiver']['agency'];
$sender = $users['sender']['agency'];
$today = new DateTimeImmutable('today',new DateTimeZone('Asia/Bangkok'));
$date = $today->format('Y-m-d');
$new = ['receiver_id'=>$receiver,'applicant'=>'สมมติ','subject'=>'รับรอง','visit_date'=>$date,'request_id'=>'create1'];
same(403,api('tickets.create','receiver',$new)->status);
same(403,api('tickets.list','admin')->status);
$_FILES = ['attachment'=>[]];
try {
    readPayload('tickets.create');
    throw new LogicException('Upload accepted');
} catch (RuntimeException $e) {
    same(415,$e->getCode());
}
$_FILES = [];
foreach ([['receiver_id'=>$sender],['receiver_id'=>[$receiver]],['visit_date'=>'2099-02-29'],
          ['visit_date'=>$today->modify('-1 day')->format('Y-m-d')],['subject'=>' '],
          ['applicant'=>" \0 "],['subject'=>"รับ\0รอง"],['note'=>"ทดสอบ\0"],
          ['sender_id'=>$sender],['request_id'=>'']] as $invalid) {
    same(422,api('tickets.create','sender',$invalid+$new)->status);
}
db()->exec("UPDATE agencies SET active=0 WHERE code='other'");
same([$receiver],array_column(api('tickets.destinations','sender')->data,'id'));
same(422,api('tickets.create','sender',['receiver_id'=>$users['other']['agency']]+$new)->status);
db()->exec("UPDATE agencies SET active=1 WHERE code='other'");

// Agency with no active receiver user must not appear in destinations or accept tickets
db()->exec("INSERT INTO agencies (code,name,type,district,active,agency_role) VALUES ('unreg','หน่วยงานยังไม่สมัคร','sao','ไชโย',1,'receiver')");
$unregId = (int)db()->lastInsertId();
same(false,in_array($unregId,array_column(api('tickets.destinations','sender')->data,'id'),true));
same(422,api('tickets.create','sender',['receiver_id'=>$unregId]+$new)->status);
db()->exec("DELETE FROM agencies WHERE id=$unregId");

$created = api('tickets.create','sender',$new);
same(200,$created->status);
$row = $created->data;
$id = $row['id'];
$key = ['id'=>$id];
same($id,api('tickets.create','sender',$new)->data['id']);
same('pending',$row['status']);
same('ทดสอบ receiver',$row['receiver_name']);
same('ทดสอบ DOL15',$row['sender_name']);
same('ทดสอบ sender',$row['creator_name']);
same(404,api('tickets.get','other',$key)->status);
same([],api('tickets.list','other',['receiver_id'=>$receiver])->data);
same([],api('tickets.list','sender',['status'=>'blocked'])->data);
same([],api('tickets.list','sender',['q'=>'%'])->data);
same([],api('tickets.list','sender',['to'=>'2000-01-01'])->data);
same([$id],array_column(api('tickets.list','receiver',['q'=>$row['case_number'],'from'=>$date,'to'=>$date])->data,'id'));
same([$id],array_column(api('tickets.list','sender',['q'=>'สมมติ'])->data,'id'));

function changeTicket(string $who,string $action,int $version,array $extra=[]): object
{
    global $id;
    return api('tickets.transition',$who,$extra+['id'=>$id,'action'=>$action,'version'=>$version,'request_id'=>$action]);
}

same(404,changeTicket('other','accept',1)->status);
same(409,changeTicket('receiver','close',1,['received'=>true])->status);
same([200,409],concurrentAcceptStatuses($id));
same(403,changeTicket('sender','close',2,['received'=>true])->status);
same(422,changeTicket('receiver','block',2,['message'=>'  '])->status);
same(422,changeTicket('receiver','block',2,['message'=>" \0 "])->status);
same(409,changeTicket('receiver','block',1,['message'=>'ปัญหา'])->status);
same('blocked',changeTicket('receiver','block',2,['message'=>'ปัญหา'])->data['status']);
same(200,changeTicket('receiver','block',2,['message'=>'ปัญหา'])->status);
same(['ปัญหา'],db()->query('SELECT body FROM messages')->fetchAll(PDO::FETCH_COLUMN));
same(409,changeTicket('receiver','close',3,['received'=>true])->status);
same(409,changeTicket('receiver','resolve',3,['request_id'=>'block'])->status);
same('processing',changeTicket('receiver','resolve',3)->data['status']);
same(422,changeTicket('receiver','close',4)->status);
same(422,changeTicket('receiver','close',4,['received'=>1])->status);
same('closed',changeTicket('receiver','close',4,['received'=>true])->data['status']);
same(409,changeTicket('receiver','accept',5)->status);
$detail = api('tickets.get','sender',$key)->data;
same(5,$detail['version']);
same(['pending','processing','blocked','processing','closed'],array_column($detail['history'],'status'));
same(1,$detail['history'][4]['received']);
same([$receiver,$sender,$sender,$sender,$sender],db()->query('SELECT agency_id FROM mail_queue ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
same(5,db()->query('SELECT COUNT(*) FROM events')->fetchColumn());

// Simulate a publication failure after the ticket, command and history writes.
db()->exec('DELETE FROM event_lock WHERE id=1');
try {
    api('tickets.create','sender',['request_id'=>'retry']+$new);
    throw new RuntimeException('Expected publication to fail');
} catch (LogicException $failure) {
    same(false,db()->inTransaction());
} finally {
    db()->exec('INSERT INTO event_lock (id) VALUES (1)');
}
same(1,db()->query('SELECT COUNT(*) FROM tickets')->fetchColumn());
same(5,db()->query('SELECT COUNT(*) FROM status_history')->fetchColumn());
same(5,db()->query('SELECT COUNT(*) FROM commands')->fetchColumn());
same(200,api('tickets.create','sender',['request_id'=>'retry']+$new)->status);
echo "PASS tickets\n";
