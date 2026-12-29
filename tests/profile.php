<?php
declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../public/api.php';
require_once __DIR__.'/../src/Mailer.php';

session_save_path(sys_get_temp_dir());
startMouSession();
$users = fixture();
$db = db();

$sentOtps = [];
otpSender(function(string $to,string $subject,string $text) use (&$sentOtps): bool {
    preg_match('/(\d{6})/',$subject,$m);
    $sentOtps[$to] = $m[1] ?? '';
    return true;
});

// 1. Profile display name update
same(422,api('profile.update','receiver',['display_name'=>'   '])->status);
$updated = api('profile.update','receiver',['display_name'=>'นายทดสอบ ใหม่'])->data;
same('นายทดสอบ ใหม่',$updated['user']['display_name']);

// 2. Profile email change with OTP
same(422,api('profile.emailOtp','receiver',['email'=>'bad-email'])->status);
same(200,api('profile.emailOtp','receiver',['email'=>'staff1@example.test'])->status);
same(429,api('profile.emailOtp','receiver',['email'=>'staff1@example.test'])->status);
same(422,api('profile.emailVerify','receiver',['email'=>'staff1@example.test','otp'=>'000000'])->status);
$verified = api('profile.emailVerify','receiver',['email'=>'staff1@example.test','otp'=>$sentOtps['staff1@example.test']])->data;
same('staff1@example.test',$verified['user']['email']);
same(true,$verified['user']['email_verified']);
// Cannot reuse same OTP or request same verified email again
same(422,api('profile.emailVerify','receiver',['email'=>'staff1@example.test','otp'=>$sentOtps['staff1@example.test']])->status);
same(422,api('profile.emailOtp','receiver',['email'=>'staff1@example.test'])->status);

// 3. Multi-recipient mail delivery (agency email + all verified staff emails, deduplicated)
// Add second staff member in receiver agency with same email as agency to verify deduplication
$staff2 = api('admin.createUser','admin',[
    'role'=>'receiver','agency'=>$users['receiver']['agency'],
    'username'=>'receiver2','display_name'=>'เจ้าหน้าที่คนที่ 2',
])->data;
$db->prepare("UPDATE users SET email='receiver@example.test', email_verified=1, must_change=0 WHERE id=?")->execute([$staff2['id']]);
putenv('MOU_BASE_URL=https://example.test/mou/');
$ticketId = api('tickets.create','sender',[
    'applicant'=>'นายสมศักดิ์ ปิดลับ','subject'=>'ขอหนังสือรับรอง','note'=>'','visit_date'=>'2099-01-10',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'multi-mail-1',
])->data['id'];
$delivered = [];
same(1,deliverBatch($db,function(string $to,string $subject) use (&$delivered): bool {
    $delivered[] = $to;
    return true;
}));
sort($delivered);
same(['receiver@example.test','staff1@example.test'],$delivered);

// 4. PDPA 7-day applicant anonymization after ticket is closed
// Ticket 1: closed 8 days ago -> should become 'xxxx'
same(200,api('tickets.transition','receiver',['id'=>$ticketId,'version'=>1,'request_id'=>'acc1','action'=>'accept'])->status);
same(200,api('tickets.transition','receiver',['id'=>$ticketId,'version'=>2,'request_id'=>'cls1','action'=>'close','received'=>true])->status);
$db->prepare("UPDATE tickets SET closed_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE id=?")->execute([$ticketId]);

// Ticket 2: closed 3 days ago -> should keep applicant name
$ticketId2 = api('tickets.create','sender',[
    'applicant'=>'นางสาวสดใหม่','subject'=>'งานล่าสุด','note'=>'','visit_date'=>'2099-01-11',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'pdpa-keep-1',
])->data['id'];
same(200,api('tickets.transition','receiver',['id'=>$ticketId2,'version'=>1,'request_id'=>'acc2','action'=>'accept'])->status);
same(200,api('tickets.transition','receiver',['id'=>$ticketId2,'version'=>2,'request_id'=>'cls2','action'=>'close','received'=>true])->status);
$db->prepare("UPDATE tickets SET closed_at = UTC_TIMESTAMP() - INTERVAL 3 DAY WHERE id=?")->execute([$ticketId2]);

// Ticket 3: open for 20 days -> should keep applicant name because not closed
$ticketId3 = api('tickets.create','sender',[
    'applicant'=>'นายยังไม่ปิด','subject'=>'งานค้าง','note'=>'','visit_date'=>'2099-01-12',
    'receiver_id'=>$users['receiver']['agency'],'request_id'=>'pdpa-open-1',
])->data['id'];
$db->prepare("UPDATE tickets SET created_at = UTC_TIMESTAMP() - INTERVAL 20 DAY WHERE id=?")->execute([$ticketId3]);

$detail1 = api('tickets.get','receiver',['id'=>$ticketId])->data;
same('xxxx',$detail1['applicant']);
$detail2 = api('tickets.get','receiver',['id'=>$ticketId2])->data;
same('นางสาวสดใหม่',$detail2['applicant']);
$detail3 = api('tickets.get','receiver',['id'=>$ticketId3])->data;
same('นายยังไม่ปิด',$detail3['applicant']);

// Reports/statistics remain intact
$report = api('reports.summary','sender',[])->data;
same(3,$report['total']);
same(2,$report['closed']);

// 5. Type-based invite with custom agency name not in CSV creates new agency automatically
$customInv = api('admin.issueInvite','admin',['agency_type'=>'sao'])->data;
$customReq = [
    'invite_code'=>$customInv['code'],'agency_type'=>'sao','agency_name'=>'บ้านใหม่ทดสอบ',
    'display_name'=>'เจ้าหน้าที่ใหม่','email'=>'custom@example.test','username'=>'customsao',
];
same(200,api('register.otp',null,$customReq)->status);
$customRes = api('register',null,$customReq+['password'=>'Custom-Pass-1234!','otp'=>$sentOtps['custom@example.test']]);
same(200,$customRes->status);
same('องค์การบริหารส่วนตำบลบ้านใหม่ทดสอบ',$customRes->data['user']['agency_name']);
same('receiver',$customRes->data['user']['role']);

session_destroy();
echo "PASS profile\n";
