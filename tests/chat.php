<?php
declare(strict_types=1);

if (($argv[1] ?? '')==='read') {
    define('MOU_TEST_WORKER',true);
}
require __DIR__.'/bootstrap.php';
require __DIR__.'/../public/api.php';

if (defined('MOU_TEST_WORKER')) {
    loginAs('receiver');
    echo "ready\n";
    echo api('chat.read',null,['id'=>(int)$argv[2],'message_id'=>(int)$argv[3]])->status;
    exit;
}

function readDuringSend(array $actor,array $read): void
{
    db()->beginTransaction();
    try {
        previousCommand($actor,'concurrent','message',$read['id']);
        $proc = proc_open([PHP_BINARY,__FILE__,'read',(string)$read['id'],(string)$read['message_id']],
            [STDIN,['pipe','w'],STDERR],$pipes);
        same('ready',trim(fgets($pipes[1])));
        usleep(200000);
        // A read waiting on this sender's account must leave the ticket available.
        db()->prepare('SELECT id FROM tickets WHERE id=? FOR UPDATE NOWAIT')->execute([$read['id']]);
    } finally {
        db()->rollBack();
        $status = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        same(0,proc_close($proc));
    }
    same('200',$status);
}

$users = fixture();
$create = ['applicant'=>'สมมติ','subject'=>'ทดสอบ','visit_date'=>'2099-01-01',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'new'];
$id = api('tickets.create','sender',$create)->data['id'];
$key = ['id'=>$id];
$send = $key+['text'=>'ข้อความ <b>1</b>','request_id'=>'one'];
$first = api('chat.send','sender',$send);
same(200,$first->status);
same($first->data,api('chat.send','sender',$send)->data);
same(1,db()->query('SELECT COUNT(*) FROM messages')->fetchColumn());
same(2,db()->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn());
same(422,api('chat.send','sender',array_replace($send,['text'=>"\0",'request_id'=>'bad']))->status);
same(404,api('chat.send','other',$send)->status);
same(403,api('chat.send','admin',$send)->status);
same(0,api('tickets.list','sender')->data[0]['unread']);
$detail = api('tickets.get','receiver',$key)->data;
same(1,$detail['unread']);
$message = $detail['messages'][0];
same($send['text'],$message['body']);
same('ทดสอบ sender',$message['display_name']);
same('ทดสอบ DOL15',$message['agency_name']);
$read = $key+['message_id'=>$message['id']];
same(404,api('chat.read','other',$read)->status);
same(422,api('chat.read','receiver',$key+['message_id'=>PHP_INT_MAX])->status);
readDuringSend($users['receiver'],$read);
same(200,api('chat.read','receiver',$read)->status);
same(0,api('tickets.list','receiver')->data[0]['unread']);
same(1,api('tickets.list','colleague')->data[0]['unread']);
same('pending',api('tickets.get','receiver',$key)->data['status']);

same([],api('events.list','other',['cursor'=>0])->data);
same(403,api('events.list','admin',['cursor'=>0])->status);
same(422,api('events.list','sender',['cursor'=>-1])->status);
$activity = $_SESSION['last_activity'] = time()-1200;
$events = api('events.list',null,['cursor'=>0])->data;
same($activity,$_SESSION['last_activity']);
$_SERVER['HTTP_X_MOU_BACKGROUND'] = '1';
same(200,api('tickets.get',null,$key)->status);
same($activity,$_SESSION['last_activity']);
same(200,api('session')->status);
same($activity,$_SESSION['last_activity']);
unset($_SERVER['HTTP_X_MOU_BACKGROUND']);
same(2,count($events));
same(['id','ticket_id','public_id','incoming'],array_keys($events[0]));
same([null,null],array_column($events,'incoming'));
same(['created','message'],array_column(api('events.list','receiver',['cursor'=>0])->data,'incoming'));
$cursor = $events[1]['id'];
api('tickets.create','sender',array_replace($create,['receiver_id'=>$users['other']['agency'],'request_id'=>'second']));
$reply = api('chat.send','receiver',$send)->data;
same(200,api('chat.read','receiver',$key+['message_id'=>$reply['id']])->status);
same(200,api('chat.read','receiver',$read)->status);
same($reply['id'],db()->query('SELECT message_id FROM ticket_reads')->fetchColumn());
foreach (['accept','close'] as $i=>$action) {
    same(200,api('tickets.transition','receiver',$key+['version'=>$i+1,'action'=>$action,
        'request_id'=>$action,'received'=>true])->status);
}
same(409,api('chat.send','sender',array_replace($send,['request_id'=>'late']))->status);
same($first->data,api('chat.send','sender',$send)->data);
$remaining = api('events.list','receiver',['cursor'=>$cursor])->data;
same([$id,$id,$id],array_column($remaining,'ticket_id'));
same([null,null,null],array_column($remaining,'incoming'));
same(['message','status','status'],array_column(array_filter(
    api('events.list','sender',['cursor'=>$cursor])->data,fn($event)=>$event['ticket_id']===$id
),'incoming'));
same(array_slice($remaining,1),api('events.list','receiver',['cursor'=>$remaining[0]['id']])->data);
same([],api('events.list','receiver',['cursor'=>$remaining[2]['id']])->data);

session_save_path(sys_get_temp_dir());
startMouSession();
loginAs('receiver');
$_SESSION['last_activity'] = $activity;
$stream = eventStream($cursor);
same($remaining,$stream->current());
same(PHP_SESSION_NONE,session_status());
same($activity,$_SESSION['last_activity']);
db()->exec("UPDATE users SET session_version=session_version+1 WHERE username='receiver'");
try {
    $stream->next();
    throw new LogicException('Revocation did not stop stream');
} catch (RuntimeException $e) {
    same(401,$e->getCode());
}
same(PHP_SESSION_NONE,session_status());
echo "PASS chat\n";
