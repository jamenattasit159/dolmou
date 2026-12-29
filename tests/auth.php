<?php
declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../public/api.php';

function revokedSessionStatus(): int
{
    loginAs('receiver');
    db()->exec("UPDATE users SET session_version=session_version+1 WHERE username='receiver'");
    return api('admin.users')->status;
}

function repeatedFailureStatus(): int
{
    foreach (range(1,5) as $ip) {
        $_SERVER['REMOTE_ADDR'] = "192.0.2.$ip";
        same(401, api('login',null,['username'=>'Sender','password'=>'wrong'])->status);
    }
    $_SERVER['REMOTE_ADDR'] = '192.0.2.6';
    return api('login',null,['username'=>'sender','password'=>'wrong'])->status;
}

session_save_path(sys_get_temp_dir());
startMouSession();
$users = fixture();
same(403, api('admin.users','receiver')->status);
same(401, revokedSessionStatus());
loginAs('admin');
$_SESSION['last_activity'] -= 1800;
same(401, api('admin.users')->status);
loginAs('admin');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
same(403, api('admin.reset',null,['id'=>$users['receiver']['id']])->status);
same(403, api('login')->status);

$list = api('admin.users','admin')->data;
same(5,count($list));
same(false,array_key_exists('password_hash',$list[0]));
$input = ['username'=>'new','display_name'=>'ทดสอบ','agency'=>$users['receiver']['agency'],'role'=>'sender'];
same(422, api('admin.createUser',null,$input)->status);
$input['role'] = 'receiver';
$new = api('admin.createUser',null,$input)->data;
same(409, api('admin.createUser',null,$input)->status);
$before = session_id();
$session = api('login',null,['username'=>'new','password'=>$new['password']])->data;
same(true,$session['user']['must_change']);
same(false,$before === session_id());
same(403, api('logout')->status);
$_SERVER['HTTP_X_CSRF_TOKEN'] = $session['csrf'];
same(403, api('admin.users')->status);
try {
    actor();
    throw new RuntimeException('Temporary password allowed access');
} catch (RuntimeException $e) {
    same(403,$e->getCode());
}
$change = ['current_password'=>$new['password'],'password'=>'other-password-123'];
same(422, api('password',null,['password'=>'short']+$change)->status);
same(false, api('password',null,$change)->data['user']['must_change']);
same($new['id'],actor()['id']);
$old = $_SESSION;
$reset = api('admin.reset','admin',['id'=>$new['id']])->data;
same(false,$reset['password']===$new['password']);
$_SESSION = $old;
$_SERVER['HTTP_X_CSRF_TOKEN'] = $old['csrf'];
same(401,api('admin.users')->status);
same(200,api('admin.setUserActive','admin',['id'=>$new['id'],'active'=>false])->status);
same(401,api('login',null,['username'=>'new','password'=>$reset['password']])->status);

$agency = ['code'=>'demo','name'=>'ทดสอบ','type'=>'district','district'=>'ไชโย','active'=>true,
           'email'=>'test@example.invalid','email_verified'=>true];
same(422,api('admin.saveAgency','admin',['type'=>'land']+$agency)->status);
db()->exec("INSERT INTO agencies (code,name,type,district,agency_role) VALUES ('extra','ทดสอบ','land','ไชโย','receiver')");
$sender = ['username'=>'new-sender','display_name'=>'ทดสอบ','role'=>'sender'];
same(422,api('admin.createUser',null,['agency'=>(int)db()->lastInsertId()]+$sender)->status);
db()->exec("UPDATE memberships SET agency_id=(SELECT id FROM agencies WHERE code='extra') WHERE current_user_id=(SELECT id FROM users WHERE username='sender')");
same('receiver',api('session','sender')->data['user']['role']);
db()->exec("UPDATE memberships SET agency_id=(SELECT id FROM agencies WHERE code='DOL15') WHERE current_user_id=(SELECT id FROM users WHERE username='sender')");
db()->exec("DELETE FROM agencies WHERE code='extra'");
same(200,api('admin.createUser','admin',['agency'=>$users['sender']['agency']]+$sender)->status);
same(422,api('admin.saveAgency','admin',['email'=>'bad']+$agency)->status);
$id = api('admin.saveAgency',null,$agency)->data['id'];
same(4,count(api('admin.agencies')->data));
same(200,api('admin.saveAgency',null,['id'=>$id,'active'=>false]+$agency)->status);
same(true,in_array('admin.reset',array_column(api('admin.audit')->data,'action'),true));
same(null,api('logout')->data['user']);
$_SERVER['HTTP_X_CSRF_TOKEN'] = $_SESSION['csrf'];
same(429, repeatedFailureStatus());
db()->exec('DELETE FROM login_attempts');
foreach (range(1,20) as $i) {
    same(401,api('login',null,['username'=>"unknown$i",'password'=>'wrong'])->status);
}
same(429,api('login',null,['username'=>'admin','password'=>'wrong'])->status);
db()->exec('DELETE FROM login_attempts');

$sentOtps = [];
otpSender(function(string $to,string $subject,string $text) use (&$sentOtps): bool {
    preg_match('/(\d{6})/',$subject,$m);
    $sentOtps[$to] = $m[1] ?? '';
    return true;
});

$reg = ['agency_type'=>'municipality','agency_name'=>'สามโก้','display_name'=>'สมชาย ทดสอบ','email'=>'somchai@example.test','username'=>'selfreg','password'=>'SelfReg-Pass-123!'];
same(403,api('admin.issueInvite','receiver',['agency_type'=>'municipality'])->status);
same(422,api('admin.issueInvite','admin',['agency_type'=>'other'])->status);
$issued = api('admin.issueInvite','admin',['agency_type'=>'municipality'])->data;
same('municipality',$issued['agency_type']);
same(403,api('register.otp',null,['invite_code'=>'WRONG','agency_type'=>'municipality','agency_name'=>'สามโก้','display_name'=>'สมชาย ทดสอบ','email'=>'somchai@example.test','username'=>'selfreg'])->status);
$reg['invite_code']=$issued['code'];
$otpReq = ['invite_code'=>$reg['invite_code'],'agency_type'=>$reg['agency_type'],'agency_name'=>$reg['agency_name'],'display_name'=>$reg['display_name'],'email'=>$reg['email'],'username'=>$reg['username']];
same(403,api('register.otp',null,['agency_type'=>'sao']+$otpReq)->status);
same(409,api('register.otp',null,['username'=>'sender']+$otpReq)->status);
same(200,api('register.otp',null,$otpReq)->status);
same(429,api('register.otp',null,$otpReq)->status);
$reg['otp'] = $sentOtps['somchai@example.test'];
foreach ([['agency_type'=>'other'],['role'=>'admin'],['agency_name'=>' '],['username'=>'bad user'],['password'=>'short'],['otp'=>'000000']] as $invalid) {
    same(422,api('register',null,$invalid+$reg)->status);
}
same(403,api('register',null,['agency_type'=>'sao']+$reg)->status);
$before = session_id();
$result = api('register',null,$reg);
same(200,$result->status);
same(false,session_id()===$before);
same('receiver',$result->data['user']['role']);
same('เทศบาลตำบลสามโก้',$result->data['user']['agency_name']);
same('somchai@example.test',$result->data['user']['email']);
same(true,$result->data['user']['email_verified']);
$_SERVER['HTTP_X_CSRF_TOKEN']=$result->data['csrf'];
same(422,api('register',null,$reg)->status);

$count = count(api('admin.agencies','admin')->data);
$second = api('admin.issueInvite','admin',['agency_type'=>'municipality'])->data;
$otpReq2 = ['invite_code'=>$second['code'],'username'=>'next','email'=>'next@example.test']+$otpReq;
same(200,api('register.otp',null,$otpReq2)->status);
same(200,api('register',null,['username'=>'next','email'=>'next@example.test','invite_code'=>$second['code'],'otp'=>$sentOtps['next@example.test']]+$reg)->status);
same($count,count(api('admin.agencies','admin')->data));

$third = api('admin.issueInvite','admin',['agency_type'=>'sao'])->data;
$otpReq3 = ['invite_code'=>$third['code'],'agency_type'=>'sao','agency_name'=>'อบทม','display_name'=>'สมชาย ทดสอบ','email'=>'sao1@example.test','username'=>'sao1'];
same(200,api('register.otp',null,$otpReq3)->status);
$sao = ['username'=>'sao1','email'=>'sao1@example.test','agency_name'=>'อบทม','agency_type'=>'sao','invite_code'=>$third['code'],'otp'=>$sentOtps['sao1@example.test']]+$reg;
same('องค์การบริหารส่วนตำบลอบทม',api('register',null,$sao)->data['user']['agency_name']);

$landInvite = api('admin.issueInvite','admin',['agency_type'=>'land'])->data;
$otpReqLand = ['invite_code'=>$landInvite['code'],'agency_type'=>'land','agency_name'=>'จังหวัดอ่างทอง','display_name'=>'เจ้าหน้าที่ที่ดิน','email'=>'land@example.test','username'=>'landstaff'];
same(200,api('register.otp',null,$otpReqLand)->status);
$landReg = api('register',null,$otpReqLand+['password'=>'SelfReg-Pass-123!','otp'=>$sentOtps['land@example.test']]);
same(200,$landReg->status);
same('sender',$landReg->data['user']['role']);

$revoke = api('admin.issueInvite','admin',['agency_type'=>'municipality'])->data;
same(200,api('admin.revokeInvite','admin',['id'=>$revoke['id']])->status);
same(403,api('register.otp',null,['invite_code'=>$revoke['code'],'username'=>'revoked1','email'=>'revoked@example.test']+$otpReq)->status);

$expired = api('admin.issueInvite','admin',['agency_type'=>'municipality'])->data;
db()->exec("UPDATE invitations SET expires_at=UTC_TIMESTAMP() WHERE used_at IS NULL");
same(403,api('register.otp',null,['invite_code'=>$expired['code'],'username'=>'exp1','email'=>'exp@example.test']+$otpReq)->status);
same(false,array_key_exists('token_hash',api('admin.invitations','admin')->data[0]));
same(true,in_array('register',array_column(api('admin.audit','admin')->data,'action'),true));
same(200,api('admin.unlock','admin',['id'=>$users['receiver']['id']])->status);

session_destroy();
echo "PASS auth\n";
