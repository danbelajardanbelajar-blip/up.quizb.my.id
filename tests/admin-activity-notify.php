<?php
// php tests/admin-activity-notify.php — memastikan secret Tahajjud tidak di-hardcode dan dibaca dari env/file.
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';

$fail = 0;
function check(bool $ok, string $label): void { global $fail; echo ($ok ? 'OK   ' : 'FAIL ') . $label . PHP_EOL; if (!$ok) $fail++; }

$root = dirname(__DIR__);
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = str_replace('\\', '/', $f->getPathname());
    if (!preg_match('/\.(php|js|cjs|sh|py)$/', $p) || preg_match('#/(\.git|node_modules|vendor|tests)/#', $p)) continue;
    if (strpos((string)file_get_contents($p), 'QUIZB_NOTIFY_SECRET_99') !== false) $hits[] = $p;
}
check($hits === [], 'secret lama tidak ada di source' . ($hits ? ': ' . implode(', ', $hits) : ''));

$tmp = tempnam(sys_get_temp_dir(), 'tns');
putenv('TAHAJJUD_NOTIFY_SECRET');
putenv('TAHAJJUD_NOTIFY_SECRET_FILE=' . $tmp);
file_put_contents($tmp, "short\n");
check(tahajjudNotifySecret() === '', 'secret < 32 karakter ditolak');
$good = bin2hex(random_bytes(32));
file_put_contents($tmp, $good . "\n");
check(tahajjudNotifySecret() === $good, 'secret dibaca dari file dan di-trim');
putenv('TAHAJJUD_NOTIFY_SECRET=' . str_repeat('e', 40));
check(tahajjudNotifySecret() === str_repeat('e', 40), 'env TAHAJJUD_NOTIFY_SECRET diutamakan');
putenv('TAHAJJUD_NOTIFY_SECRET');
putenv('TAHAJJUD_NOTIFY_SECRET_FILE=' . $tmp . '.missing');
check(tahajjudNotifySecret() === '', 'file hilang -> kosong (notifikasi dilewati)');
@unlink($tmp);

exit($fail ? 1 : 0);
