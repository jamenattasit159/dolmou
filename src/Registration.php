<?php
declare(strict_types=1);

const INVITE_TYPES = ['land','municipality','sao'];

function registrationOffices(): array
{
    return array_values(array_filter(agencyRegistry(),static fn($r) =>
        in_array($r['type'],INVITE_TYPES,true) && $r['active']==='1'));
}

function localName(string $type,string $name): string
{
    $name = preg_replace('/\s+/u','',$name);
    $pattern = match ($type) {
        'municipality' => '/^เทศบาล(?:ตำบล|เมือง|นคร)?/u',
        'sao' => '/^(องค์การบริหารส่วนตำบล|อบต\.?)/u',
        'land' => '/^สำนักงานที่ดิน(?:จังหวัด|สาขา)?/u',
        default => '/^$/u',
    };
    $stripped = preg_replace($pattern,'',$name);
    return $stripped !== '' ? $stripped : $name;
}

function fullAgencyName(string $type,string $raw): string
{
    $clean = trim(preg_replace('/\s+/u',' ',$raw));
    return match ($type) {
        'municipality' => str_starts_with($clean,'เทศบาล') ? $clean : 'เทศบาล'.$clean,
        'sao' => (str_starts_with($clean,'องค์การบริหารส่วนตำบล') || str_starts_with($clean,'อบต')) ? $clean : 'องค์การบริหารส่วนตำบล'.$clean,
        'land' => str_starts_with($clean,'สำนักงานที่ดิน') ? $clean : 'สำนักงานที่ดิน'.$clean,
        default => $clean,
    };
}

function issueInvite(array $input,int $admin): array
{
    $agency = $input['agency'] ?? null;
    $type = $input['agency_type'] ?? null;

    if (isset($input['agency_type']) && $agency === null && !isset($input['registry_code'])) {
        checkAdminInput(is_string($type) && in_array($type,INVITE_TYPES,true));
        $code = strtoupper(bin2hex(random_bytes(10)));
        db()->prepare('INSERT INTO invitations (agency_id,agency_type,token_hash,issued_by,expires_at)
            VALUES (NULL,?,?,?,UTC_TIMESTAMP()+INTERVAL 7 DAY)')->execute([$type,hash('sha256',$code),$admin]);
        return ['id'=>(int)db()->lastInsertId(),'code'=>$code,'agency_type'=>$type];
    }

    if (isset($input['registry_code'])) {
        $found = array_values(array_filter(registrationOffices(),fn($row)=>$row['code']===$input['registry_code']));
        checkAdminInput(count($found)===1 && $agency===null);
        $row = $found[0];
        $q = db()->prepare('SELECT id FROM agencies WHERE (code=? OR name=?) AND merged_into IS NULL LIMIT 1 FOR UPDATE');
        $q->execute([$row['code'],$row['name']]);
        if ($q->fetchColumn()) throw new RuntimeException('มีหน่วยงานนี้แล้ว กรุณาเลือกจากรายการหน่วยงานที่มีอยู่',409);
        $role = $row['type']==='land' ? 'sender' : 'receiver';
        $agency = saveAgency(['active'=>true,'agency_role'=>$role]+$row)['id'];
        audit($admin,'admin.saveAgency',$agency);
    }
    checkAdminInput(is_int($agency));
    $office = staffAgency($agency);
    if (!in_array($office['type'],INVITE_TYPES,true)) {
        throw new RuntimeException('ออกคำเชิญได้เฉพาะเทศบาล องค์การบริหารส่วนตำบล หรือสำนักงานที่ดิน',422);
    }
    $code = strtoupper(bin2hex(random_bytes(10)));
    db()->prepare('INSERT INTO invitations (agency_id,agency_type,token_hash,issued_by,expires_at)
        VALUES (?,?,?,?,UTC_TIMESTAMP()+INTERVAL 7 DAY)')->execute([$agency,$office['type'],hash('sha256',$code),$admin]);
    return ['id'=>(int)db()->lastInsertId(),'code'=>$code,'agency_type'=>$office['type']];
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

function resolveRegistrationAgency(string $type,string $rawName,string $area): array
{
    $db = db();
    $stmt = $db->prepare('SELECT * FROM agencies WHERE type=? AND merged_into IS NULL FOR UPDATE');
    $stmt->execute([$type]);
    foreach ($stmt->fetchAll() as $existing) {
        if (localName($type,$existing['name']) === $area) {
            if (!$existing['active']) {
                throw new RuntimeException('หน่วยงานนี้ถูกปิดใช้งาน กรุณาติดต่อผู้ดูแลระบบ',403);
            }
            return $existing;
        }
    }
    foreach (registrationOffices() as $row) {
        if ($row['type'] === $type && localName($type,$row['name']) === $area) {
            $role = $type === 'land' ? 'sender' : 'receiver';
            $db->prepare('INSERT INTO agencies (code,name,type,district,active,agency_role) VALUES (?,?,?,?,1,?)')
                ->execute([$row['code'],$row['name'],$type,$row['district'],$role]);
            return staffAgency((int)$db->lastInsertId());
        }
    }
    $role = $type === 'land' ? 'sender' : 'receiver';
    $code = 'REG-'.strtoupper(bin2hex(random_bytes(5)));
    $fullName = fullAgencyName($type,$rawName);
    $db->prepare('INSERT INTO agencies (code,name,type,district,active,agency_role) VALUES (?,?,?,NULL,1,?)')
        ->execute([$code,$fullName,$type,$role]);
    return staffAgency((int)$db->lastInsertId());
}

function validateInviteForRegistration(PDO $db,string $inviteCode,string $type,string $area,bool $lock=false): array
{
    $hash = hash('sha256',strtoupper(trim($inviteCode)));
    $sql = 'SELECT id,agency_id,agency_type FROM invitations WHERE token_hash=? AND revoked_at IS NULL
        AND used_at IS NULL AND expires_at>UTC_TIMESTAMP()'.($lock ? ' FOR UPDATE' : '');
    $q = $db->prepare($sql);
    $q->execute([$hash]);
    $inv = $q->fetch();
    if (!$inv) {
        throw new RuntimeException('รหัสเชิญไม่ถูกต้อง หมดอายุ หรือถูกใช้แล้ว',403);
    }
    if ($inv['agency_type'] !== $type) {
        throw new RuntimeException('ประเภทหน่วยงานไม่ตรงกับคำเชิญ กรุณาตรวจสอบอีกครั้ง',403);
    }
    if ($inv['agency_id'] !== null) {
        $a = staffAgency((int)$inv['agency_id']);
        if (localName($type,$a['name']) !== $area) {
            throw new RuntimeException('ประเภทหรือชื่อหน่วยงานไม่ตรงกับคำเชิญ กรุณาตรวจสอบอีกครั้ง',403);
        }
    }
    return $inv;
}

function requestRegisterOtp(array $input): array
{
    $fields = ['invite_code','agency_type','agency_name','display_name','email','username'];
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
    $email = validEmail($input['email']);
    if (!in_array($type,INVITE_TYPES,true) || !validUsername($username)
        || $area==='' || mb_strlen($area)>150 || mb_strlen($display)>150) {
        throw new RuntimeException('กรุณาตรวจสอบชื่อหน่วยงานและข้อมูลเจ้าหน้าที่',422);
    }
    $db = db();
    $ip = substr(hash('sha256',$_SERVER['REMOTE_ADDR'] ?? ''),0,40);
    $q = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at>UTC_TIMESTAMP()-INTERVAL 15 MINUTE');
    $q->execute([$ip]);
    if ((int)$q->fetchColumn()>=20) throw new RuntimeException('ลองหลายครั้งเกินไป กรุณาลองใหม่ใน 15 นาที',429);

    try {
        validateInviteForRegistration($db,$input['invite_code'],$type,$area,false);
    } catch (RuntimeException $e) {
        if ($e->getCode()===403) {
            $db->prepare('INSERT INTO login_attempts (username,ip) VALUES (?,?)')->execute([hash('sha256','#invite'),$ip]);
        }
        throw $e;
    }

    $dup = $db->prepare('SELECT 1 FROM users WHERE username=? LIMIT 1');
    $dup->execute([$username]);
    if ($dup->fetchColumn()) {
        throw new RuntimeException('ชื่อผู้ใช้นี้ถูกใช้งานแล้ว',409);
    }

    return sendEmailOtp('register',$email);
}

function register(array $input): array
{
    $fields = ['invite_code','agency_type','agency_name','display_name','email','otp','username','password'];
    if (array_diff(array_keys($input),$fields)) throw new RuntimeException('ข้อมูลการสมัครไม่ถูกต้อง',422);
    foreach ($fields as $key) {
        if (!is_string($input[$key] ?? null) || trim($input[$key])==='' || str_contains($input[$key],"\0")) {
            throw new RuntimeException('กรุณากรอกข้อมูลให้ครบถ้วน',422);
        }
    }
    $type = $input['agency_type'];
    $area = localName($type,$input['agency_name']);
    $display = trim($input['display_name']);
    $email = validEmail($input['email']);
    $username = $input['username'];
    $password = $input['password'];
    if (!in_array($type,INVITE_TYPES,true) || !validUsername($username)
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

    $otpId = verifyEmailOtpId('register',$email,$input['otp']);

    try {
        $userId = transaction(function() use ($db,$input,$type,$area,$display,$email,$username,$password,$otpId) {
            $inv = validateInviteForRegistration($db,$input['invite_code'],$type,$area,true);
            $agency = $inv['agency_id'] !== null
                ? staffAgency((int)$inv['agency_id'])
                : resolveRegistrationAgency($type,$input['agency_name'],$area);
            consumeEmailOtpInTx($otpId);
            $db->prepare("INSERT INTO users (username,display_name,email,email_verified,account_type,password_hash,must_change)
                VALUES (?,?,?,1,'staff',?,0)")->execute([$username,$display,$email,password_hash($password,PASSWORD_DEFAULT)]);
            $id = (int)$db->lastInsertId();
            joinAgency($id,(int)$agency['id']);
            $db->prepare('UPDATE invitations SET agency_id=COALESCE(agency_id,?),used_by=?,used_at=UTC_TIMESTAMP() WHERE id=?')
                ->execute([$agency['id'],$id,$inv['id']]);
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
