<?php
define('MOU_TEST_WORKER', true);
require __DIR__.'/bootstrap.php';
function loginAssetsAvailable(): bool {
    foreach (['assets/seal.png','assets/river.png','index.html','app.js','ui.js','chat.js','admin.js','styles.css','dist.css'] as $file) {
        if (!is_file(__DIR__.'/../public/'.$file)) return false;
    }
    return true;
}
function webStatus(string $path): int {
    $headers = get_headers((getenv('MOU_UI_TEST_URL') ?: 'http://127.0.0.1/mou/').$path);
    return (int) explode(' ', $headers[0])[1];
}
function privatePathStatus(): int { return webStatus('src/Auth.php'); }
function homeStatus(): int { return webStatus(''); }
same(true, loginAssetsAvailable());
same(403, privatePathStatus());
same(200, homeStatus());
foreach (['setup-admin.cmd','.git/config','tests/bootstrap.php','package.json'] as $path) same(403, webStatus($path));
foreach (['public/app.js','public/push.js','public/dist.css','public/assets/seal.png','public/assets/river.png','sw.js','manifest.webmanifest'] as $path) same(200, webStatus($path));
echo "PASS ui\n";
