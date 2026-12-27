<?php
// Penyeimbang panjang & posisi kunci soal Learn. SQLite di memori; tanpa jaringan kecuali --live-gemini.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
class DB {
    static PDO $pdo;
    static function run($sql, $p = []) { $q = self::$pdo->prepare($sql); $q->execute($p); return $q; }
    static function all($sql, $p = []) { return self::run($sql, $p)->fetchAll(PDO::FETCH_ASSOC); }
    static function one($sql, $p = []) { return self::all($sql, $p)[0] ?? null; }
    static function execute($sql, $p = []) { return self::run($sql, $p)->rowCount(); }
}
DB::$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
DB::$pdo->exec("CREATE TABLE learn_slides (id INTEGER PRIMARY KEY, material_id INT, slide_no INT, title TEXT, body TEXT, notes TEXT, images TEXT, slide_image TEXT, is_selected INT DEFAULT 1, question_count INT);
CREATE TABLE learn_question_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, material_id INT, slide_id INT, question_text TEXT, options_json TEXT, correct_index INT, explanation TEXT, bloom_level TEXT, status TEXT, question_id INT, order_num INT);
INSERT INTO learn_slides VALUES (1, 1, 1, 'Hukum Permintaan', 'Harga naik, jumlah diminta turun, ceteris paribus. Pergeseran kurva disebabkan pendapatan, selera, harga barang substitusi dan komplementer. Perubahan harga barang itu sendiri = pergerakan sepanjang kurva.', '', '[]', NULL, 1, 2);
INSERT INTO learn_slides VALUES (2, 1, 2, 'Aliran Energi', 'Hanya sekitar 10% energi berpindah ke tingkat trofik berikutnya, sisanya hilang sebagai panas dan sisa metabolisme.', '', '[]', NULL, 1, 2);");
require_once __DIR__ . '/../includes/learn.php';
$n = 0;
function check(bool $ok, string $label): void { global $n; if (!$ok) { echo "FAIL $label\n"; exit(1); } $n++; echo "PASS $label\n"; }
$w = fn(int $len, string $c) => str_repeat($c, $len);
$opts = fn(array $l) => array_map($w, $l, ['a', 'b', 'c', 'd', 'e']);

check(learnKeyLengthIssue($opts([50, 40, 41, 42, 43]), 0) === 'longest', 'kunci terpanjang terdeteksi');
check(learnKeyLengthIssue($opts([50, 50, 41, 42, 43]), 0) === 'longest', 'kunci seri terpanjang ikut terdeteksi');
check(learnKeyLengthIssue($opts([30, 40, 41, 42, 43]), 0) === 'shortest', 'kunci terpendek terdeteksi');
check(learnKeyLengthIssue($opts([41, 40, 50, 42, 43]), 0) === null, 'kunci di tengah aman');
check(learnKeyLengthIssue($opts([40, 40, 50, 42, 43]), 0) === null, 'seri terpendek tidak dianggap menonjol');
check(learnKeyLengthIssue(['5 kJ', '50 kJ', '500 kJ', '5.000 kJ', '50.000.000 kJ'], 4) === null, 'pilihan angka dikecualikan');
check(learnKeyLengthIssue(['Daif', 'Hasan', 'Sahih', 'Palsu', 'Mutawatir'], 4) === null, 'istilah pendek dikecualikan');

$q = ['question_text' => 'Q', 'options' => $opts([20, 21, 60, 22, 23]), 'correct_index' => 2, 'explanation' => '', 'bloom_level' => 'C4'];
$v = array_map(fn($c) => ['longer' => $w(65, $c), 'shorter' => $w(55, $c)], ['a', 'b', 'd', 'e']);
$p = learnPickBalancedOptions($q, $v);
check($p !== null && $p[2] === $q['options'][2] && learnKeyLengthIssue($p, 2) === null, 'pengecoh diganti, kunci tidak berubah');
check($p[0][0] === 'a' && $p[1][0] === 'b' && $p[3][0] === 'd' && $p[4][0] === 'e', 'tiap pengecoh hanya diganti versinya sendiri');
check(max(array_map('mb_strlen', $p)) - min(array_map('mb_strlen', $p)) <= 10, 'rentang panjang terkecil dipilih');
check(learnPickBalancedOptions($q, array_slice($v, 0, 3)) === null, 'jumlah versi yang salah ditolak');
check(learnPickBalancedOptions($q, array_fill(0, 4, 'rusak')) === null, 'bentuk jawaban rusak ditolak');

$calls = 0;
$down = function () use (&$calls) { $calls++; throw new GeminiException('sibuk'); };
check(learnBalanceLengths([$q], $down, fn() => 60) === [$q] && $calls === 1, 'Gemini sibuk: soal asli dipertahankan');
check(learnBalanceLengths([$q], $down, fn() => 5) === [$q] && $calls === 1, 'waktu habis: tidak memanggil Gemini');

$many = array_fill(0, 20, $q);
$spread = learnSpreadKeys($many, [0, 0, 0, 0, 0]);
$pos = array_count_values(array_column($spread, 'correct_index'));
ksort($pos);
check(array_values($pos) === [4, 4, 4, 4, 4], '20 soal: kunci merata 4 per posisi');
$same = true;
foreach ($spread as $s) { $o = $s['options']; sort($o); $e = $q['options']; sort($e); $same = $same && $s['options'][$s['correct_index']] === $q['options'][2] && $o === $e; }
check($same, 'pengacakan mempertahankan isi dan kunci');
check(learnSpreadKeys([['explanation' => 'Pilihan ketiga benar.'] + $q], [0, 0, 9, 0, 0])[0]['correct_index'] === 2, 'pembahasan yang menyebut posisi tidak diacak');

$gen = fn() => ['model' => 'stub', 'text' => json_encode(['questions' => [
    ['question' => 'Soal satu', 'options' => $q['options'], 'correct_index' => 2, 'explanation' => 'x', 'bloom_level' => 'C4'],
    ['question' => 'Soal dua', 'options' => $opts([41, 40, 50, 42, 43]), 'correct_index' => 0, 'explanation' => 'y', 'bloom_level' => 'C5'],
]])];
$seen = '';
$rew = function (array $parts) use (&$seen, $v) { $seen = $parts[0]['text']; return ['text' => json_encode(['items' => [['no' => 0, 'distractors' => $v]]])]; };
$r = learnGenerateForSlide(['id' => 1, 'title' => 'Uji'], 1, 2, $gen, $rew);
check($r['generated'] === 2 && $r['unbalanced'] === 0 && count($r['drafts']) === 2, 'alur lengkap: dua draf tersimpan seimbang');
check(str_contains($seen, 'Soal satu') && !str_contains($seen, 'Soal dua'), 'hanya soal bermasalah yang ditulis ulang');
$row = DB::one('SELECT * FROM learn_question_drafts ORDER BY id LIMIT 1');
check(json_decode($row['options_json'], true)[$row['correct_index']] === $q['options'][2], 'kunci di database menunjuk jawaban yang benar');

if (in_array('--live-gemini', $argv, true)) {
    foreach ([1, 2] as $sid) {
        $t = microtime(true);
        try { $r = learnGenerateForSlide(['id' => 1, 'title' => 'Uji'], $sid, 4); } catch (Throwable $e) { echo "LIVE slide $sid: " . $e->getMessage() . "\n"; continue; }
        printf("LIVE slide %d %s: %d soal, %d belum seimbang, %.1f dtk\n", $sid, $r['model'], $r['generated'], $r['unbalanced'], microtime(true) - $t);
        foreach (DB::all('SELECT * FROM learn_question_drafts WHERE slide_id = ?', [$sid]) as $d) {
            $o = json_decode($d['options_json'], true);
            echo json_encode(array_map('mb_strlen', $o)) . ' kunci=' . $d['correct_index'] . ' ' . $d['question_text'] . "\n";
            foreach ($o as $k => $x) echo '  ' . ($k === (int)$d['correct_index'] ? '*' : '-') . " $x\n";
        }
    }
}
echo "TOTAL $n PASS\n";
