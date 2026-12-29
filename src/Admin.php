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
        checkAdminInput(is_int($agency));
        $office = staffAgency($agency);
        checkAdminInput($role==='staff' || $role===$office['agency_role']);
    }
    $password = bin2hex(random_bytes(12));
    db()->prepare('INSERT INTO users (username,display_name,account_type,password_hash) VALUES (?,?,?,?)')
        ->execute([$username,adminText($input,'display_name',150),$agency===null?'admin':'staff',password_hash($password,PASSWORD_DEFAULT)]);
    $id = (int)db()->lastInsertId();
    if ($agency!==null) joinAgency($id,$agency);
    return ['id'=>$id,'password'=>$password];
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
        && in_array($role,['staff','sender','receiver'],true));
    $office = staffAgency($agency,false);
    checkAdminInput($role==='staff' || $role===$office['agency_role']);
    $stmt = db()->prepare("SELECT agency_id FROM account_access WHERE id=? AND account_type='staff' FOR UPDATE");
    $stmt->execute([$id]);
    $old = $stmt->fetchColumn();
    checkAdminInput(is_int($old));
    if ($old!==$agency) {
        checkAdminInput((bool)$office['active']);
        db()->prepare('UPDATE memberships SET ended_at=UTC_TIMESTAMP(6) WHERE current_user_id=?')->execute([$id]);
        joinAgency($id,$agency);
        db()->prepare('DELETE FROM push_subscriptions WHERE user_id=?')->execute([$id]);
        db()->prepare('DELETE FROM ticket_reads WHERE user_id=?')->execute([$id]);
    }
    db()->prepare('UPDATE users SET username=?,display_name=?,session_version=session_version+1 WHERE id=?')
        ->execute([$input['username'],adminText($input,'display_name',150),$id]);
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
    $dupe = db()->prepare('SELECT id FROM agencies WHERE name=? AND type=? AND district<=>? AND id<>? AND merged_into IS NULL LIMIT 1 FOR UPDATE');
    $dupe->execute([$name,$type,$district==='' ? null : $district,$id??0]);
    if ($dupe->fetchColumn()) throw new RuntimeException('มีหน่วยงานนี้อยู่แล้ว กรุณาเลือกจากทะเบียน',409);
    $values = [$name,$district==='' ? null : $district,(int)$input['active'],$email === '' ? null : $email,(int)$verified];
    if ($id === null) {
        db()->prepare('INSERT INTO agencies (name,district,active,email,email_verified,code,type,agency_role) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([...$values,$code,$type,$role??($type==='land'?'sender':'receiver')]);
        return ['id'=>(int)db()->lastInsertId()];
    }
    checkAdminInput(is_int($id));
    $stmt = db()->prepare('SELECT * FROM agencies WHERE id=? FOR UPDATE');
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    checkAdminInput($old && !$old['merged_into']);
    $role ??= agencyRole($old);
    if (isset($input['previous_role']) && $input['previous_role']!==agencyRole($old)) {
        throw new RuntimeException('บทบาทถูกแก้ไขแล้ว กรุณารีเฟรชก่อนบันทึก',409);
    }
    db()->prepare('UPDATE agencies SET name=?,district=?,active=?,email=?,email_verified=?,code=?,type=?,agency_role=? WHERE id=?')
        ->execute([...$values,$code,$type,$role,$id]);
    if ($role!==agencyRole($old) || ($old['active'] && !$input['active'])) {
        $open = db()->prepare("SELECT 1 FROM tickets WHERE (sender_id=? OR receiver_id=?) AND status<>'closed' LIMIT 1");
        $open->execute([$id,$id]);
        if ($open->fetchColumn()) throw new RuntimeException('กรุณาจัดการงานค้างก่อนเปลี่ยนบทบาทหรือปิดหน่วยงาน',409);
        db()->prepare('UPDATE users SET session_version=session_version+1 WHERE id IN
            (SELECT current_user_id FROM memberships WHERE agency_id=?)')->execute([$id]);
    }
    if (!$input['active'] || $role!==agencyRole($old) || $type!==$old['type'] || $name!==$old['name']) {
        db()->prepare('UPDATE invitations SET revoked_at=UTC_TIMESTAMP() WHERE agency_id=? AND used_at IS NULL AND revoked_at IS NULL')->execute([$id]);
    }
    return ['id'=>$id];
}

function unlockStaff(array $input): array
{
    $id = $input['id'] ?? null;
    checkAdminInput(is_int($id));
    $q = db()->prepare("SELECT username FROM users WHERE id=? AND account_type='staff' FOR UPDATE");
    $q->execute([$id]);
    $name = $q->fetchColumn();
    checkAdminInput($name!==false);
    db()->prepare('DELETE FROM login_attempts WHERE username=?')->execute([hash('sha256',strtolower($name))]);
    return ['id'=>$id];
}

function adminAction(string $action,array $actor,array $input): array
{
    if ($actor['role'] !== 'admin') {
        throw new RuntimeException('ไม่มีสิทธิ์จัดการระบบ',403);
    }
    $queries = [
        'admin.users'=>"SELECT id,username,display_name,email,email_verified,agency_id agency,role,active,must_change,
            (SELECT COUNT(*) FROM login_attempts l WHERE l.username=SHA2(LOWER(u.username),256)
             AND l.created_at>UTC_TIMESTAMP()-INTERVAL 15 MINUTE)>=5 AS locked FROM account_access u ORDER BY username",
        'admin.agencies'=>"SELECT a.*,(SELECT COUNT(*) FROM memberships m WHERE m.agency_id=a.id AND m.ended_at IS NULL) staff_count,
            (SELECT COUNT(*) FROM tickets WHERE (sender_id=a.id OR receiver_id=a.id) AND status<>'closed') open_count
            FROM agencies a WHERE a.merged_into IS NULL ORDER BY district,name",
        'admin.invitations'=>"SELECT i.id,i.agency_type,a.name,i.expires_at,i.used_at,i.revoked_at,i.expires_at<=UTC_TIMESTAMP() expired
            FROM invitations i LEFT JOIN agencies a ON a.id=i.agency_id ORDER BY i.id DESC",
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
                'admin.issueInvite'=>issueInvite($input,$actor['id']),
                'admin.revokeInvite'=>revokeInvite($input),
                'admin.unlock'=>unlockStaff($input),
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
