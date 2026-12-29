<?php
declare(strict_types=1);

require_once __DIR__.'/Organization.php';

const ANG_THONG_DISTRICTS = ['เมืองอ่างทอง','ไชโย','ป่าโมก','โพธิ์ทอง','แสวงหา','วิเศษชัยชาญ','สามโก้'];

const LAND_OFFICE_CODE = 'DOL15';

function validAgencyType(string $code, mixed $type): bool
{
    return $code === LAND_OFFICE_CODE
        ? $type === 'land'
        : in_array($type,['district','municipality','sao'],true);
}

function loadMouEnv(?string $path = null): void
{
    if ($path === null) {
        static $loaded = false;
        if ($loaded || getenv('MOU_ENV') === 'test') {
            return;
        }
        $loaded = true;
        $path = __DIR__.'/../.env';
    }
    if (!is_file($path) || !is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $trimmed, 2);
        $key = trim($key);
        $value = trim($value);
        if (!preg_match('/^MOU_[A-Z0-9_]+$/D', $key)) {
            continue;
        }
        if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv("$key=$value");
        }
    }
}

loadMouEnv();

function databaseName(): string
{
    if (getenv('MOU_ENV') === 'test') {
        return 'dol_mou_test';
    }
    $name = getenv('MOU_DB_NAME') ?: 'dol_mou';
    if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name)) {
        throw new RuntimeException('Invalid database name');
    }
    return $name;
}

function connectDatabase(bool $select = true): PDO
{
    $host = getenv('MOU_DB_HOST') ?: '127.0.0.1';
    $port = getenv('MOU_DB_PORT') ?: '3306';
    if (!preg_match('/^[a-zA-Z0-9.:-]+$/D', $host) || !ctype_digit($port)) {
        throw new RuntimeException('Invalid database configuration');
    }
    $local = in_array($host, ['127.0.0.1','localhost','::1'], true)
        && (PHP_SAPI === 'cli' || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true))
        && in_array(getenv('MOU_ENV'), [false,'development','test'], true);
    $user = getenv('MOU_DB_USER');
    $password = getenv('MOU_DB_PASSWORD');
    if (!$local && (!$user || $password === false || $password === '')) {
        throw new RuntimeException('Database credentials required');
    }
    $dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
    if ($select) {
        $dsn .= ';dbname='.databaseName();
    }
    $pdo = new PDO($dsn, $user ?: 'root', $password === false ? '' : $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    return $pdo;
}

function db(): PDO
{
    static $connection;
    return $connection ??= connectDatabase();
}

function installSchema(): void
{
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('CLI only');
    }
    connectDatabase(false)->exec('CREATE DATABASE IF NOT EXISTS '.databaseName().' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    initializeTables(db());
}

function initializeTables(PDO $db): void
{
    if (PHP_SAPI !== 'cli') throw new LogicException('CLI only');
    $db->exec(file_get_contents(__DIR__.'/../database/schema.sql'));
    if (!$db->query("SHOW COLUMNS FROM agencies LIKE 'agency_role'")->fetch()) {
        $db->exec("ALTER TABLE agencies ADD agency_role ENUM('sender','receiver') DEFAULT NULL");
    }
    installOrganization($db);
}

function agencyRegistry(): array
{
    $file = fopen(__DIR__.'/../database/agencies.csv', 'rb');
    $columns = ['code','name','type','district','active'];
    try {
        $header = fgetcsv($file, escape: '');
        if ($header) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        }
        if ($header !== $columns) {
            throw new InvalidArgumentException('Invalid registry header');
        }
        $rows = [];
        while (($row = fgetcsv($file, escape: '')) !== false) {
            if (count($row) !== count($columns)) {
                throw new InvalidArgumentException('Invalid registry columns');
            }
            $rows[] = array_combine($columns, $row);
        }
        return $rows;
    } finally {
        fclose($file);
    }
}

function importAgencies(PDO $db, array $rows): int
{
    $existing = $db->prepare('SELECT id,type,active FROM agencies WHERE code=? FOR UPDATE');
    $query = $db->prepare('INSERT INTO agencies (code,name,type,district,active,agency_role) VALUES (?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE name=VALUES(name),district=VALUES(district),active=LEAST(active,VALUES(active))');
    $revoke = $db->prepare('UPDATE users SET session_version=session_version+1 WHERE id IN (SELECT current_user_id FROM memberships WHERE agency_id=?)');
    $db->beginTransaction();
    try {
        $seen = [];
        foreach ($rows as $row) {
            $code = trim($row['code'] ?? '');
            $name = trim($row['name'] ?? '');
            if ($code === '' || isset($seen[$code]) || $name === ''
                || !validAgencyType($code,$row['type'] ?? null)
                || !in_array($row['district'] ?? null, ANG_THONG_DISTRICTS, true)
                || !in_array($row['active'] ?? null, [0,1,'0','1'], true)) {
                throw new InvalidArgumentException('Invalid agency at row '.(count($seen)+1));
            }
            $seen[$code] = true;
            $existing->execute([$code]);
            $agency = $existing->fetch();
            if ($agency && $agency['type'] !== $row['type']) {
                throw new InvalidArgumentException('Agency type cannot change at row '.count($seen));
            }
            if ($agency && $agency['active'] && !$row['active']) {
                $revoke->execute([$agency['id']]);
            }
            $query->execute([$code,$name,$row['type'],$row['district'],$row['active'],$code===LAND_OFFICE_CODE ? 'sender' : 'receiver']);
        }
        $db->commit();
        return count($seen);
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
