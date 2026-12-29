<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require __DIR__.'/../public/api.php';

$users = fixture();
$id = $users['receiver']['agency'];
$office = ['id'=>$id,'code'=>'REG-FIX','name'=>'ทดสอบแก้ไข','agency_role'=>'sender',
    'type'=>'land','district'=>'','active'=>true,'previous_role'=>'receiver'];
loginAs('receiver');
$previous = $_SESSION;
same(403,api('admin.saveAgency','receiver',$office)->status);
same(422,api('admin.saveAgency','admin',['agency_role'=>'admin']+$office)->status);
same(409,api('admin.saveAgency','admin',['code'=>'DOL15']+$office)->status);
same(200,api('admin.saveAgency','admin',$office)->status);
same(409,api('admin.saveAgency','admin',$office)->status);
$_SESSION = $previous;
same(401,api('session')->status);
same('sender',api('session','receiver')->data['user']['role']);
same('sender',api('session','colleague')->data['user']['role']);
same([$users['other']['agency']],array_column(api('tickets.destinations','sender')->data,'id'));
$ticket = ['applicant'=>'ทดสอบ','subject'=>'ทดสอบ','visit_date'=>'2099-01-01','request_id'=>'create',
    'receiver_id'=>$users['other']['agency']];
same(422,api('tickets.create','receiver',['receiver_id'=>$id]+$ticket)->status);
same(200,api('tickets.create','receiver',$ticket)->status);
$move = ['id'=>$users['colleague']['id'],'agency'=>$users['other']['agency'],'role'=>'receiver',
    'username'=>'corrected','display_name'=>'แก้ไขแล้ว'];
same(403,api('admin.editStaff','other',$move)->status);
same(422,api('admin.editStaff','admin',['role'=>'admin']+$move)->status);
same(422,api('admin.editStaff','admin',['role'=>'sender']+$move)->status);
same(422,api('admin.editStaff','admin',['id'=>$users['admin']['id']]+$move)->status);
same(409,api('admin.editStaff','admin',['id'=>$users['receiver']['id']]+$move)->status);
same(200,api('admin.editStaff','admin',$move)->status);
same('receiver',api('session','corrected')->data['user']['role']);
same(200,api('admin.saveAgency','admin',['agency_role'=>'receiver','previous_role'=>'sender','type'=>'other']+$office)->status);
same('receiver',api('session','receiver')->data['user']['role']);
same(true,in_array($id,array_column(api('tickets.destinations','sender')->data,'id'),true));
same(1,(int)db()->query('SELECT COUNT(*) FROM tickets')->fetchColumn());
same(true,in_array('admin.editStaff',array_column(api('admin.audit','admin')->data,'action'),true));
echo "PASS agency roles\n";
