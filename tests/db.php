<?php
declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

function districtCount(): int
{
    return (int) db()->query("SELECT COUNT(DISTINCT district) FROM agencies WHERE type='district' AND active=1")->fetchColumn();
}

function duplicateCodes(): int
{
    return (int) db()->query('SELECT COUNT(*) - COUNT(DISTINCT code) FROM agencies')->fetchColumn();
}

function unverifiedMailTargets(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM agencies WHERE email IS NOT NULL AND email_verified=0')->fetchColumn();
}

same('dol_mou_test', db()->query('SELECT DATABASE()')->fetchColumn());
same('+00:00', db()->query('SELECT @@session.time_zone')->fetchColumn());
$rows = [];
foreach (ANG_THONG_DISTRICTS as $i => $district) {
    $rows[] = ['code'=>"demo$i", 'name'=>"อำเภอทดสอบ$i", 'type'=>'district', 'district'=>$district, 'active'=>1];
}
$rows[] = ['code'=>'a', 'name'=>'อบต.ทดสอบ', 'type'=>'sao', 'district'=>'วิเศษชัยชาญ', 'active'=>1];
$rows[] = array_replace(end($rows), ['code'=>'b', 'district'=>'โพธิ์ทอง']);
same(9, importAgencies(db(), $rows));
same(7, districtCount());
same(0, duplicateCodes());
same(0, unverifiedMailTargets());
same(2, db()->query("SELECT COUNT(*) FROM agencies WHERE name='อบต.ทดสอบ'")->fetchColumn());

db()->exec("UPDATE agencies SET email='demo@example.invalid', email_verified=1 WHERE code='a'");
$rows[7]['name'] = 'ชื่อใหม่';
same(9, importAgencies(db(), $rows));
same(9, db()->query('SELECT COUNT(*) FROM agencies')->fetchColumn());
same('ชื่อใหม่', db()->query("SELECT name FROM agencies WHERE code='a' AND email_verified=1")->fetchColumn());

foreach ([['district'=>'นอกจังหวัด'], ['type'=>'other'], ['active'=>2], ['name'=>''], ['code'=>'new']] as $bad) {
    try {
        importAgencies(db(), [array_replace($rows[0], ['code'=>'new']), array_replace($rows[1], $bad)]);
        throw new RuntimeException('Invalid row accepted');
    } catch (InvalidArgumentException) {}
}
same(9, db()->query('SELECT COUNT(*) FROM agencies')->fetchColumn());

db()->exec("UPDATE agencies SET active=0 WHERE code='a'");
importAgencies(db(), $rows);
same(0, db()->query("SELECT active FROM agencies WHERE code='a'")->fetchColumn());

$users = fixture();
$receiver = ['code'=>'receiver','name'=>'ทดสอบ','type'=>'municipality','district'=>'ไชโย','active'=>0];
foreach ([['type'=>'sao']+$receiver, ['type'=>'land','code'=>'extra']+$receiver] as $invalid) {
    try {
        importAgencies(db(),[$invalid]);
        throw new RuntimeException('Unexpected agency type accepted');
    } catch (InvalidArgumentException) {}
}
importAgencies(db(),[$receiver]);
same(['admin'=>1,'colleague'=>2,'other'=>1,'receiver'=>2,'sender'=>1],
    db()->query('SELECT username,session_version FROM users ORDER BY username')->fetchAll(PDO::FETCH_KEY_PAIR));

resetTestDatabase();
$registry = agencyRegistry();
same(count($registry), importAgencies(db(), $registry));
same(7, districtCount());
same(0, duplicateCodes());
same(0, unverifiedMailTargets());
same(0, db()->query('SELECT COUNT(*) FROM agencies WHERE email IS NOT NULL OR email_verified=1')->fetchColumn());
same(['district'=>7,'land'=>1,'municipality'=>23,'sao'=>42],
    db()->query('SELECT type,COUNT(*) FROM agencies GROUP BY type ORDER BY CAST(type AS CHAR)')->fetchAll(PDO::FETCH_KEY_PAIR));

// Test .env loader with quotes, comments, prefix filtering, and non-overwrite behavior
$tmpEnv = tempnam(sys_get_temp_dir(), 'mou_env_');
file_put_contents($tmpEnv, "# comment\nMOU_TEST_A=hello\nMOU_TEST_B=\"world value\"\nMOU_TEST_C='single'\nOTHER_KEY=ignored\n");
putenv('MOU_TEST_A=preset');
loadMouEnv($tmpEnv);
unlink($tmpEnv);
same('preset', getenv('MOU_TEST_A'));
same('world value', getenv('MOU_TEST_B'));
same('single', getenv('MOU_TEST_C'));
same(false, getenv('OTHER_KEY'));
putenv('MOU_TEST_A');
putenv('MOU_TEST_B');
putenv('MOU_TEST_C');
echo "PASS db\n";
