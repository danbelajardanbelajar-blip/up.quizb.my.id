<?php
// php tests/app-version-gate.php — uji fungsi murni gerbang wajib update Android (tanpa database).
require __DIR__ . '/../includes/app-version.php';

$failures = 0;
function check(bool $ok, string $what): void {
    global $failures;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL $what\n"); }
}
function ua(string $version): string { return 'QuizB-Android/' . $version; }
$on = ['android_min_version' => '1.0.11'];

// Pembacaan versi
check(androidAppVersion(ua('1.0.11')) === '1.0.11', 'baca 1.0.11');
check(androidAppVersion(ua('1.0.9')) === '1.0.9', 'baca 1.0.9');
check(androidAppVersion('Mozilla/5.0 QuizB-Android/2.1 (Linux)') === '2.1', 'baca di tengah UA');
check(androidAppVersion('Mozilla/5.0 Chrome/120') === null, 'web bukan Android');
check(androidAppVersion(ua('abc')) === null, 'versi rusak');
check(androidAppVersion('XQuizB-Android/1.0.11') === null, 'awalan palsu');

// Gerbang nonaktif
check(androidUpdateRequirement(ua('1.0.1'), []) === null, 'nonaktif tanpa config');
check(androidUpdateRequirement(ua('1.0.1'), ['android_min_version' => '']) === null, 'nonaktif string kosong');
check(androidUpdateRequirement(ua('1.0.1'), ['android_min_version' => 'latest']) === null, 'config tidak valid tidak memblokir');

// Perbandingan numerik, bukan teks ("1.0.10" > "1.0.9")
check(androidUpdateRequirement(ua('1.0.11'), $on) === null, '1.0.11 lolos');
check(androidUpdateRequirement(ua('1.0.12'), $on) === null, '1.0.12 lolos');
check(androidUpdateRequirement(ua('1.1'), $on) === null, '1.1 lolos');
check(androidUpdateRequirement(ua('2.0.0'), $on) === null, '2.0.0 lolos');
check(androidUpdateRequirement(ua('1.0.10'), $on) !== null, '1.0.10 diblokir');
check(androidUpdateRequirement(ua('1.0.9'), $on) !== null, '1.0.9 diblokir');
check(androidUpdateRequirement(ua('1.0.1'), $on) !== null, '1.0.1 diblokir');
check(androidUpdateRequirement(ua('abc'), $on) !== null, 'Android versi rusak diblokir');
check(androidUpdateRequirement(ua('1.0.9'), ['android_min_version' => '1.0.10']) !== null, 'min 1.0.10 memblokir 1.0.9');

// Klien web tidak terpengaruh
check(androidUpdateRequirement('Mozilla/5.0 (Windows NT 10.0) Chrome/120', $on) === null, 'web lolos');
check(androidUpdateRequirement(null, $on) === null, 'tanpa UA lolos');
check(androidUpdateRequirement('', $on) === null, 'UA kosong lolos');

// Isi respons
$r = androidUpdateRequirement(ua('1.0.9'), $on);
check($r['min_version'] === '1.0.11' && $r['current_version'] === '1.0.9', 'versi di respons');
check(str_contains($r['message'], '1.0.9') && str_contains($r['message'], '1.0.11'), 'pesan menyebut versi');
check($r['store_url'] === QUIZB_ANDROID_STORE_URL, 'tautan Play Store');
$custom = androidUpdateRequirement(ua('1.0.9'), $on + ['android_update_message' => 'Update dulu ya']);
check($custom['message'] === 'Update dulu ya', 'pesan khusus');

// Environment variable mengalahkan config file
putenv('QUIZB_ANDROID_MIN_VERSION=9.9.9');
check(appVersionConfig()['android_min_version'] === '9.9.9', 'env dipakai');
putenv('QUIZB_ANDROID_MIN_VERSION');

if ($failures > 0) { fwrite(STDERR, "$failures pemeriksaan gagal\n"); exit(1); }
echo "app-version-gate OK (26 pemeriksaan)\n";
