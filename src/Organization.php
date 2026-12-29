<?php
declare(strict_types=1);

// Upgrade in maintenance mode. Keep legacy account columns as a read-only rollback reference.
function installOrganization(PDO $db): void
{
    $db->exec(file_get_contents(__DIR__.'/../database/organization.sql'));
    $has = static fn($table,$col) => (bool)$db->query("SHOW COLUMNS FROM $table LIKE '$col'")->fetch();
    if (!$has('users','account_type')) {
        $db->exec("ALTER TABLE users ADD account_type ENUM('admin','staff') NULL,
            MODIFY role ENUM('admin','sender','receiver') NULL DEFAULT NULL");
    }
    if (!$has('users','email')) {
        $db->exec("ALTER TABLE users ADD email VARCHAR(254) NULL AFTER display_name,
            ADD email_verified BOOLEAN NOT NULL DEFAULT FALSE AFTER email");
    }
    if (!$has('invitations','agency_type')) {
        $db->exec("ALTER TABLE invitations MODIFY agency_id INT UNSIGNED NULL,
            ADD agency_type ENUM('land','municipality','sao') NULL AFTER agency_id");
        $db->exec("UPDATE invitations i JOIN agencies a ON a.id=i.agency_id
            SET i.agency_type=IF(a.type IN ('land','municipality','sao'),a.type,'municipality')
            WHERE i.agency_type IS NULL");
        $db->exec("ALTER TABLE invitations MODIFY agency_type ENUM('land','municipality','sao') NOT NULL");
    }
    if (!$has('agencies','merged_into')) {
        $db->exec("ALTER TABLE agencies ADD merged_into INT UNSIGNED NULL,
            ADD FOREIGN KEY(merged_into) REFERENCES agencies(id)");
    }
    $district = $db->query("SHOW COLUMNS FROM agencies LIKE 'district'")->fetch();
    if ($district['Null']==='NO') {
        $db->exec("ALTER TABLE agencies MODIFY district VARCHAR(80) NULL");
        $db->exec("UPDATE agencies SET district=NULL WHERE district=''");
    }
    $db->exec("UPDATE agencies SET agency_role=IF(code='DOL15' AND type='land','sender','receiver') WHERE agency_role IS NULL");
    if ($has('users','role')) {
        $db->beginTransaction();
        try {
            $db->exec("INSERT INTO memberships(user_id,agency_id)
                SELECT id,agency_id FROM users WHERE account_type IS NULL AND role<>'admin'");
            $db->exec("UPDATE users SET account_type=IF(role='admin','admin','staff') WHERE account_type IS NULL");
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
    $db->exec("CREATE OR REPLACE VIEW account_access AS
        SELECT u.id,u.username,u.display_name,u.email,u.email_verified,u.active,u.must_change,u.session_version,u.account_type,
        m.id membership_id,m.agency_id,IF(u.account_type='admin','admin',a.agency_role) role
        FROM users u LEFT JOIN memberships m ON m.current_user_id=u.id
        LEFT JOIN agencies a ON a.id=m.agency_id");
    if (!$has('tickets','public_id')) {
        $db->exec("ALTER TABLE tickets ADD public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE");
    }
    $add = $db->prepare('UPDATE tickets SET public_id=? WHERE id=? AND public_id IS NULL');
    foreach ($db->query('SELECT id FROM tickets WHERE public_id IS NULL') as $ticket) {
        $add->execute([bin2hex(random_bytes(16)),$ticket['id']]);
    }
    foreach (['tickets','messages','status_history','events','ratings'] as $table) {
        if (!$has($table,'membership_id')) {
            $db->exec("ALTER TABLE $table ADD membership_id BIGINT UNSIGNED NULL,
                ADD FOREIGN KEY(membership_id) REFERENCES memberships(id)");
        }
        $user = $table==='tickets' ? 'created_by' : 'user_id';
        $join = $table==='tickets' ? '' : 'JOIN tickets t ON t.id=x.ticket_id';
        $scope = match ($table) {
            'tickets'=>'m.agency_id=x.sender_id',
            'ratings'=>'m.agency_id=t.receiver_id',
            'status_history'=>"m.agency_id=IF(x.status='pending',t.sender_id,t.receiver_id)",
            default=>'m.agency_id IN (t.sender_id,t.receiver_id)',
        };
        $db->exec("UPDATE $table x $join JOIN memberships m ON m.current_user_id=x.$user
            SET x.membership_id=m.id WHERE x.membership_id IS NULL AND $scope");
        if ($db->query("SELECT 1 FROM $table WHERE membership_id IS NULL LIMIT 1")->fetchColumn()) {
            throw new RuntimeException("Unresolved historical membership in $table");
        }
    }
}

function joinAgency(int $user,int $agency): void
{
    db()->prepare('INSERT INTO memberships(user_id,agency_id,started_at) VALUES (?,?,UTC_TIMESTAMP(6))')
        ->execute([$user,$agency]);
}

function agencyRole(array $office): ?string
{
    return $office['agency_role'] ?? null;
}

function staffAgency(int $id, bool $requireActive=true): array
{
    $q = db()->prepare('SELECT * FROM agencies WHERE id=? AND merged_into IS NULL FOR UPDATE');
    $q->execute([$id]);
    $a = $q->fetch();
    if (!$a || !$a['agency_role'] || ($requireActive && !$a['active'])) {
        throw new RuntimeException('กรุณาเลือกหน่วยงานที่เปิดใช้งานและกำหนดบทบาทแล้ว',422);
    }
    return $a;
}
