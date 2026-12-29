<?php
declare(strict_types=1);

function registrationOffices(): array
{
    return array_values(array_filter(agencyRegistry(),static fn($r) =>
        in_array($r['type'],['municipality','sao'],true) && $r['active']==='1'));
}

function localName(string $type,string $name): string
{
    $name = preg_replace('/\s+/u','',$name);
    return preg_replace($type==='municipality' ? '/^เทศบาล(?:ตำบล|เมือง|นคร)?/u'
        : '/^(องค์การบริหารส่วนตำบล|อบต\.?)/u','',$name);
}

function issueInvite(array $input,int $admin): array
{
    $agency = $input['agency'] ?? null;
    if (isset($input['registry_code'])) {
        $found = array_values(array_filter(registrationOffices(),fn($row)=>$row['code']===$input['registry_code']));
        checkAdminInput(count($found)===1 && $agency===null);
        $row = $found[0];
        $q = db()->prepare('SELECT id FROM agencies WHERE (code=? OR name=?) AND merged_into IS NULL LIMIT 1 FOR UPDATE');
        $q->execute([$row['code'],$row['name']]);
        if ($q->fetchColumn()) throw new RuntimeException('มีหน่วยงานนี้แล้ว กรุณาเลือกจากรายการหน่วยงานที่มีอยู่',409);
        $agency = saveAgency(['active'=>true,'agency_role'=>'receiver']+$row)['id'];
        audit($admin,'admin.saveAgency',$agency);
    }
    checkAdminInput(is_int($agency));
    $office = staffAgency($agency);
    if (!in_array($office['type'],['municipality','sao'],true) || $office['agency_role']!=='receiver') {
        throw new RuntimeException('ออกคำเชิญได้เฉพาะเทศบาลหรือองค์การบริหารส่วนตำบลที่เป็นผู้รับ',422);
    }
    $code = strtoupper(bin2hex(random_bytes(10)));
    db()->prepare('INSERT INTO invitations (agency_id,token_hash,issued_by,expires_at)
        VALUES (?,?,?,UTC_TIMESTAMP()+INTERVAL 7 DAY)')->execute([$agency,hash('sha256',$code),$admin]);
    return ['id'=>(int)db()->lastInsertId(),'code'=>$code];
}

function revokeInvite(array $input): array
{
    $id = $input['id'] ?? null;
    checkAdminInput(is_int($id));
    $q = db()->prepare('UPDATE invitations SET revoked_at=UTC_TIMESTAMP()
        WHERE id=? AND used_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
    $q->execute([$id]);
    checkAdminInput($q->rowCount()===1);
    return ['id'=>$id];
}

function register(array $input): array
{
    $fields = ['invite_code','agency_type','agency_name','display_name','username','password'];
    if (array_diff(array_keys($input),$fields)) throw new RuntimeException('ข้อมูลการสมัครไม่ถูกต้อง',422);
    foreach ($fields as $key) {
        if (!is_string($input[$key] ?? null) || trim($input[$key])==='' || str_contains($input[$key],"\0")) {
            throw new RuntimeException('กรุณากรอกข้อมูลให้ครบถ้วน',422);
        }
    }
    $type = $input['agency_type'];
    $area = localName($type,$input['agency_name']);
    $display = trim($input['display_name']);
    $username = $input['username'];
    $password = $input['password'];
    if (!in_array($type,['municipality','sao'],true) || !validUsername($username)
        || $area==='' || mb_strlen($area)>150 || mb_strlen($display)>150) {
        throw new RuntimeException('กรุณาตรวจสอบชื่อหน่วยงานและข้อมูลเจ้าหน้าที่',422);
    }
    if (mb_strlen($password)<12 || strlen($password)>72) {
        throw new RuntimeException('ใช้รหัสผ่านอย่างน้อย 12 ตัวอักษร สูงสุด 72 ไบต์',422);
    }
    $ip = substr(hash('sha256',$_SERVER['REMOTE_ADDR'] ?? ''),0,40);
    $db = db();
    $q = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at>UTC_TIMESTAMP()-INTERVAL 15 MINUTE');
    $q->execute([$ip]);
    if ((int)$q->fetchColumn()>=20) throw new RuntimeException('ลองหลายครั้งเกินไป กรุณาลองใหม่ใน 15 นาที',429);
    $hash = hash('sha256',strtoupper(trim($input['invite_code'])));
    try {
        $userId = transaction(function() use ($hash,$type,$area,$display,$username,$password) {
            $q = db()->prepare('SELECT id,agency_id FROM invitations WHERE token_hash=? AND revoked_at IS NULL
                AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE');
            $q->execute([$hash]);
            $inv = $q->fetch();
            if (!$inv) throw new RuntimeException('รหัสเชิญไม่ถูกต้อง หมดอายุ หรือถูกใช้แล้ว',403);
            $a = staffAgency($inv['agency_id']);
            if ($a['type']!==$type || $a['agency_role']!=='receiver' || localName($type,$a['name'])!==$area) {
                throw new RuntimeException('ประเภทหรือชื่อหน่วยงานไม่ตรงกับคำเชิญ กรุณาตรวจสอบอีกครั้ง',403);
            }
            db()->prepare("INSERT INTO users (username,display_name,account_type,password_hash,must_change)
                VALUES (?,?,'staff',?,0)")->execute([$username,$display,password_hash($password,PASSWORD_DEFAULT)]);
            $id = (int)db()->lastInsertId();
            joinAgency($id,$a['id']);
            db()->prepare('UPDATE invitations SET used_by=?,used_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id,$inv['id']]);
            audit($id,'register',$id);
            return $id;
        });
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null)===1062) throw new RuntimeException('ชื่อผู้ใช้นี้ถูกใช้งานแล้ว',409);
        throw $e;
    } catch (RuntimeException $e) {
        if ($e->getCode()===403) {
            $db->prepare('INSERT INTO login_attempts (username,ip) VALUES (?,?)')->execute([hash('sha256','#invite'),$ip]);
        }
        throw $e;
    }
    rotateSession(['id'=>$userId,'session_version'=>1]);
    return sessionData();
}
