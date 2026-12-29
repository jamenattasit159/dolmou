<?php
declare(strict_types=1);

require_once __DIR__.'/Auth.php';

function checkAdminInput(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('กรุณาตรวจสอบข้อมูลอีกครั้ง',422);
    }
}

function adminText(array $input, string $key, int $max): string
{
    $value = $input[$key] ?? null;
    checkAdminInput(is_string($value) && trim($value) !== '' && mb_strlen($value)<=$max);
    return trim($value);
}

function createUser(array $input): array
{
    $role = $input['role'] ?? '';
    $username = $input['username'] ?? null;
    $agency = $input['agency'] ?? null;
    checkAdminInput(validUsername($username));
    if ($role === 'admin') {
        checkAdminInput($agency === null);
    } else {
        checkAdminInput(is_int($agency) && in_array($role,['sender','receiver'],true));
        $stmt = db()->prepare('SELECT code,type,agency_role FROM agencies WHERE id=? AND active=1 FOR UPDATE');
        $stmt->execute([$agency]);
        $office = $stmt->fetch();
        checkAdminInput($office && eligibleAccount(['role'=>$role]+$office));
    }
    $password = bin2hex(random_bytes(12));
    db()->prepare('INSERT INTO users (username,display_name,agency_id,role,password_hash) VALUES (?,?,?,?,?)')
        ->execute([$username,adminText($input,'display_name',150),$agency,$role,password_hash($password,PASSWORD_DEFAULT)]);
    return ['id'=>(int)db()->lastInsertId(),'password'=>$password];
}

function updateUser(string $action, int $actor, array $input): array
{
    $id = $input['id'] ?? null;
    checkAdminInput(is_int($id) && $id !== $actor);
    if ($action === 'admin.reset') {
        $password = bin2hex(random_bytes(12));
        $stmt = db()->prepare('UPDATE users SET password_hash=?,must_change=1,session_version=session_version+1 WHERE id=?');
        $stmt->execute([password_hash($password,PASSWORD_DEFAULT),$id]);
    } else {
        checkAdminInput(is_bool($input['active'] ?? null));
        $stmt = db()->prepare('UPDATE users SET active=?,session_version=session_version+1 WHERE id=?');
        $stmt->execute([(int)$input['active'],$id]);
    }
    checkAdminInput($stmt->rowCount() === 1);
    return isset($password) ? ['id'=>$id,'password'=>$password] : ['id'=>$id];
}

function editStaff(array $input): array
{
    $id = $input['id'] ?? null;
    $agency = $input['agency'] ?? null;
    $role = $input['role'] ?? '';
    checkAdminInput(is_int($id) && is_int($agency) && validUsername($input['username'] ?? null)
        && in_array($role,['sender','receiver'],true));
    $stmt = db()->prepare('SELECT * FROM agencies WHERE id=? FOR UPDATE');
    $stmt->execute([$agency]);
    $office = $stmt->fetch();
    checkAdminInput($office && agencyRole($office)===$role);
    $stmt = db()->prepare("SELECT agency_id FROM users WHERE id=? AND role<>'admin' FOR UPDATE");
    $stmt->execute([$id]);
    $old = $stmt->fetchColumn();
    checkAdminInput($old!==false);
    if ($old!==$agency) {
        checkAdminInput((bool)$office['active']);
        $stmt = db()->prepare('SELECT 1 FROM events WHERE user_id=? LIMIT 1');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn()) {
            throw new RuntimeException('บัญชีมีประวัติงานแล้ว กรุณาแก้บทบาทที่เมนูหน่วยงานเพื่อรักษาสังกัดในประวัติ',409);
        }
        db()->prepare('DELETE FROM push_subscriptions WHERE user_id=?')->execute([$id]);
        db()->prepare('DELETE FROM ticket_reads WHERE user_id=?')->execute([$id]);
    }
    db()->prepare('UPDATE users SET username=?,display_name=?,agency_id=?,role=?,session_version=session_version+1 WHERE id=?')
        ->execute([$input['username'],adminText($input,'display_name',150),$agency,$role,$id]);
    return ['id'=>$id];
}

function saveAgency(array $input): array
{
    $id = $input['id'] ?? null;
    $code = adminText($input,'code',64);
    $name = adminText($input,'name',255);
    $type = $input['type'] ?? null;
    $district = $input['district'] ?? null;
    $email = $input['email'] ?? '';
    $verified = $input['email_verified'] ?? false;
    $role = $input['agency_role'] ?? null;
    $validType = $role===null ? (validAgencyType($code,$type) || ($code!==LAND_OFFICE_CODE && $type==='other'))
        : in_array($type,['land','district','municipality','sao','other'],true) && in_array($role,['sender','receiver'],true);
    $validDistrict = in_array($district,ANG_THONG_DISTRICTS,true) || $district === '';
    checkAdminInput($validDistrict && $validType
        && is_bool($input['active'] ?? null) && is_bool($verified) && is_string($email)
        && (($email === '' && !$verified) || (strlen($email)<=254 && filter_var($email,FILTER_VALIDATE_EMAIL))));
    $values = [$name,$district,(int)$input['active'],$email === '' ? null : $email,(int)$verified];
    if ($id === null) {
        db()->prepare('INSERT INTO agencies (name,district,active,email,email_verified,code,type,agency_role) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([...$values,$code,$type,$role]);
        return ['id'=>(int)db()->lastInsertId()];
    }
    checkAdminInput(is_int($id));
    $stmt = db()->prepare('SELECT * FROM agencies WHERE id=? FOR UPDATE');
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    checkAdminInput((bool)$old);
    $role ??= agencyRole($old);
    if (isset($input['previous_role']) && $input['previous_role']!==agencyRole($old)) {
        throw new RuntimeException('บทบาทถูกแก้ไขแล้ว กรุณารีเฟรชก่อนบันทึก',409);
    }
    db()->prepare('UPDATE agencies SET name=?,district=?,active=?,email=?,email_verified=?,code=?,type=?,agency_role=? WHERE id=?')
        ->execute([...$values,$code,$type,$role,$id]);
    if ($role!==agencyRole($old)) {
        db()->prepare("UPDATE users SET role=?,session_version=session_version+1 WHERE agency_id=? AND role<>'admin'")
            ->execute([$role,$id]);
    } elseif ($old['active'] && !$input['active']) {
        db()->prepare('UPDATE users SET session_version=session_version+1 WHERE agency_id=?')->execute([$id]);
    }
    return ['id'=>$id];
}

function adminAction(string $action,array $actor,array $input): array
{
    if ($actor['role'] !== 'admin') {
        throw new RuntimeException('ไม่มีสิทธิ์จัดการระบบ',403);
    }
    $queries = [
        'admin.users'=>'SELECT id,username,display_name,agency_id agency,role,active,must_change FROM users ORDER BY username',
        'admin.agencies'=>'SELECT * FROM agencies ORDER BY district,name',
        'admin.audit'=>'SELECT * FROM audit_log ORDER BY id DESC LIMIT 500',
        'admin.mail'=>"SELECT q.id,q.agency_id,a.name agency_name,q.state,q.attempts,q.created_at,q.available_at
            FROM mail_queue q JOIN agencies a ON a.id=q.agency_id
            WHERE q.state IN ('retry','failed') ORDER BY q.id DESC LIMIT 500",
    ];
    if (isset($queries[$action])) {
        $rows = db()->query($queries[$action])->fetchAll();
        if ($action==='admin.agencies') {
            foreach ($rows as $i=>$office) $rows[$i]['agency_role'] = agencyRole($office);
        }
        return $rows;
    }
    try {
        return transaction(function() use ($action,$actor,$input) {
            $result = match ($action) {
                'admin.createUser'=>createUser($input),
                'admin.editStaff'=>editStaff($input),
                'admin.reset','admin.setUserActive'=>updateUser($action,$actor['id'],$input),
                'admin.saveAgency'=>saveAgency($input),
                default=>throw new RuntimeException('ไม่พบคำสั่ง',404),
            };
            $event = $action;
            if ($action === 'admin.setUserActive') {
                $event = $input['active'] ? 'admin.activate' : 'admin.suspend';
            }
            audit($actor['id'],$event,$result['id']);
            return $result;
        });
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) === 1062) {
            throw new RuntimeException('ชื่อผู้ใช้หรือรหัสหน่วยงานซ้ำ',409);
        }
        throw $e;
    }
}
