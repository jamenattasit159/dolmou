<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__.'/../src/Database.php';

$rows = agencyRegistry();
$districts = array_filter($rows, fn($r) => $r['type'] === 'district' && $r['active'] === '1');
if (count($districts) !== 7 || array_diff(ANG_THONG_DISTRICTS, array_column($districts, 'district'))) {
    throw new RuntimeException('Incomplete district registry');
}
installSchema();
printf("%s: %d agencies\n", databaseName(), importAgencies(db(), $rows));
