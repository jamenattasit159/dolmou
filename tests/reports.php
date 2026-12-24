<?php
declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../public/api.php';

$users = fixture();
function reportTicket(string $agency,string $date): int
{
    global $users;
    $result = api('tickets.create','sender',[
        'receiver_id'=>$users[$agency]['agency'],'visit_date'=>$date,'request_id'=>$date,
        'applicant'=>'ชื่อสมมติ','subject'=>'เรื่องสมมติ','note'=>'หมายเหตุสมมติ',
    ]);
    same(200,$result->status);
    return $result->data['id'];
}

$id = reportTicket('receiver','2099-02-01');
$range = ['from'=>'2099-02-01','to'=>'2099-02-28'];
same(200,api('reports.summary','other')->status);
same(0,api('reports.summary','other')->data['total']);
same(403,api('reports.summary','admin')->status);
same(403,api('reports.csv','admin')->status);
same(422,api('reports.csv','sender',['from'=>'2099-02-29'])->status);
same(422,api('reports.summary','sender',['from'=>'2099-03-01']+$range)->status);
same(422,api('reports.summary','receiver',['receiver_id'=>$users['other']['agency']])->status);

$rate = ['id'=>$id,'score'=>5,'request_id'=>'rating'];
same(409,api('tickets.rate','receiver',$rate)->status);
foreach (['accept','close'] as $i=>$action) {
    same(200,api('tickets.transition','receiver',[
        'id'=>$id,'action'=>$action,'version'=>$i+1,'received'=>true,'request_id'=>$action,
    ])->status);
}
same(0,api('tickets.get','receiver',['id'=>$id])->data['rated']);
same(403,api('tickets.rate','sender',$rate)->status);
same(403,api('tickets.rate','admin',$rate)->status);
same(404,api('tickets.rate','other',$rate)->status);
foreach ([0,6,2.5,'4',true,null] as $score) {
    same(422,api('tickets.rate','receiver',['score'=>$score]+$rate)->status);
}
same(['id'=>$id,'rated'=>true],api('tickets.rate','receiver',$rate)->data);
same(200,api('tickets.rate','receiver',$rate)->status);
same(409,api('tickets.rate','colleague',['score'=>1]+$rate)->status);
same(1,db()->query('SELECT COUNT(*) FROM ratings')->fetchColumn());
same(1,api('tickets.list','colleague')->data[0]['rated']);

$otherId = reportTicket('other','2099-02-28');
reportTicket('receiver','2099-01-31');
reportTicket('receiver','2099-03-01');
$local = api('reports.summary','receiver',$range)->data;
same(false,array_key_exists('by_receiver',$local));
same(1,$local['total']);
same(1,$local['closed']);
same(1,$local['rating_count']);
same(5.0,$local['rating_average']);
same(null,api('reports.summary','other',$range)->data['rating_average']);
$all = api('reports.summary','sender',$range)->data;
same(2,$all['total']);
same(1,$all['pending']);
same(1,$all['closed']);
same(2,count($all['by_receiver']));
same(1,array_column($all['by_receiver'],'closed','receiver_id')[$users['receiver']['agency']]);
same(1,api('reports.summary','sender',['from'=>$range['to'],'to'=>$range['to']])->data['total']);

$unsafe = " \t=SUM(1,2)\"";
db()->prepare('UPDATE agencies SET name=? WHERE id=?')->execute([$unsafe,$users['other']['agency']]);
$csv = api('reports.csv','sender',$range)->data;
same(true,str_starts_with($csv,"\xEF\xBB\xBF"));
foreach (['ชื่อสมมติ','เรื่องสมมติ','หมายเหตุสมมติ','ทดสอบ sender','MOU-'] as $private) {
    same(false,str_contains($csv,$private));
}
$lines = explode("\r\n",trim($csv));
same(4,count($lines));
$labels = array_map(fn($line)=>str_getcsv($line,',','"','')[0],$lines);
same(true,in_array("'".$unsafe,$labels,true));
$localCsv = api('reports.csv','receiver',$range)->data;
same(2,count(explode("\r\n",trim($localCsv))));
same(false,str_contains($localCsv,'SUM'));

foreach (['accept','close'] as $i=>$action) {
    same(200,api('tickets.transition','other',[
        'id'=>$otherId,'action'=>$action,'version'=>$i+1,'received'=>true,'request_id'=>$action,
    ])->status);
}
same(200,api('tickets.rate','other',['id'=>$otherId,'score'=>1,'request_id'=>'rating'])->status);
same(3.0,api('reports.summary','sender',$range)->data['rating_average']);
same(1.0,api('reports.summary','other',$range)->data['rating_average']);
echo "PASS reports\n";
