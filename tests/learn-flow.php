<?php
// Uji alur Mode Learn terhadap database UJI (jangan arahkan ke produksi).
// Pemakaian: php tests/learn-flow.php <sample.pptx> [--live-gemini]
// Memakai config/db.php di checkout ini; skrip menolak berjalan bila DB_NAME tidak mengandung "test".
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/db.php';
if (!defined('DB_NAME') || stripos(DB_NAME, 'test') === false) { fwrite(STDERR, "Tolak: DB_NAME harus database uji.\n"); exit(2); }
require_once __DIR__ . '/../includes/learn.php';
require_once __DIR__ . '/../includes/pptx.php';

$sample = $argv[1] ?? '';
$live = in_array('--live-gemini', $argv, true);
$pass = 0; $fail = 0;
function check(bool $ok, string $label): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; }
}

echo "[1] Parser PPTX\n";
$slides = pptxExtractSlides($sample);
check(count($slides) === 6, 'enam slide terbaca');
check($slides[4]['hidden'] === true && $slides[5]['hidden'] === false, 'slide tersembunyi terdeteksi');
check($slides[0]['title'] === 'Ekosistem dan Rantai Makanan', 'judul slide 1');
check(str_contains($slides[1]['body'], "  Produsen mengubah energi"), 'poin level 1 diindentasi');
check(str_contains($slides[1]['notes'], 'ketergantungan'), 'catatan pembicara');
check(count($slides[2]['images']) === 1 && $slides[2]['images'][0]['ext'] === 'png', 'gambar slide 3');
check(str_contains($slides[2]['body'], 'Produsen | 10000 kJ'), 'baris tabel');
check($slides[3]['title'] === '' && trim($slides[3]['body']) === '' && !$slides[3]['images'], 'slide kosong');
try { pptxExtractSlides(__FILE__); check(false, 'berkas bukan pptx ditolak'); } catch (PptxException $e) { check(true, 'berkas bukan pptx ditolak'); }

echo "[2] Normalisasi jawaban model\n";
$norm = learnNormalizeGenerated(['questions' => [
    ['question' => 'Q1', 'options' => ['A. satu', 'B. dua', 'C) tiga', 'd. empat', 'E - lima'], 'correct_index' => 'C', 'explanation' => 'x', 'bloom_level' => 'c5'],
    ['question' => 'Q2', 'options' => ['a', 'b', 'c', 'd'], 'correct_index' => 0, 'explanation' => ''],
    ['question' => 'Q3', 'options' => ['a', 'a', 'c', 'd', 'e'], 'correct_index' => 0],
    ['question' => 'Q4', 'options' => ['p', 'q', 'r', 's', 't'], 'correct_index' => 7],
]], 5);
check(count($norm) === 1, 'hanya soal sah (5 opsi unik, kunci 0–4) yang diterima');
check($norm[0]['options'] === ['satu', 'dua', 'tiga', 'empat', 'lima'], 'label A–E di awal opsi dibuang');
check($norm[0]['correct_index'] === 2 && $norm[0]['bloom_level'] === 'C5', 'kunci huruf → indeks; level Bloom');

echo "[2b] Batas soal per slide (tugas Learn)\n";
$qsFake = array_map(fn($id) => ['id' => $id, 'order_num' => $id], [1, 2, 3, 4, 5, 9]);
$slFake = [['question_ids' => [1, 2, 3]], ['question_ids' => [4]], ['question_ids' => [5]]];
$lim = array_map(fn($q) => $q['id'], learnLimitPerSlide($qsFake, $slFake, 1, false));
check($lim === [1, 4, 5, 9], '1 soal/slide berurutan: soal teratas tiap slide + soal tanpa slide');
check(count(learnLimitPerSlide($qsFake, $slFake, 2, true)) === 5, '2 soal/slide acak: slide kecil tetap utuh');
check(count(learnLimitPerSlide($qsFake, $slFake, 10, true)) === 6, 'batas lebih besar dari jumlah soal = semua soal');

echo "[3] Alur DB: materi → generate (stub) → review → publish\n";
learnEnsureTables();
DB::execute("INSERT INTO users (name, email, password_hash, role) VALUES ('Guru Uji', CONCAT('guru', UNIX_TIMESTAMP(), RAND(), '@test.local'), 'x', 'pengajar')");
$uid = (int)DB::lastId();
DB::execute("INSERT INTO categories (name, slug) VALUES ('Kategori Uji', CONCAT('kat-uji-', UNIX_TIMESTAMP(), FLOOR(RAND()*100000)))");
$cid = (int)DB::lastId();
$user = ['id' => $uid, 'role' => 'pengajar'];
DB::execute('INSERT INTO learn_materials (title, category_id, created_by, source_name) VALUES (?, ?, ?, ?)', ['Ekosistem', $cid, $uid, 'sample.pptx']);
$mid = (int)DB::lastId();
$slideIds = [];
foreach ($slides as $s) {
    DB::execute('INSERT INTO learn_slides (material_id, slide_no, title, body, notes, images, source_slide_no, is_selected, question_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 2)',
        [$mid, $s['slide_no'], $s['title'], $s['body'], $s['notes'], '[]', $s['slide_no'], (($s['title'] !== '' || trim($s['body']) !== '' || $s['images']) && !$s['hidden']) ? 1 : 0]);
    $sid = (int)DB::lastId();
    $paths = learnStoreImages($mid, $sid, $s['images']);
    if ($paths) DB::execute('UPDATE learn_slides SET images = ? WHERE id = ?', [json_encode($paths), $sid]);
    $slideIds[] = $sid;
}
$m = learnMaterialFor($user, $mid);
$payload = learnMaterialPayload($m);
check(count($payload['slides']) === 6 && $payload['slides'][3]['is_selected'] === 0 && $payload['slides'][4]['is_selected'] === 0, 'slide kosong & tersembunyi otomatis tidak dicentang');

echo "[3b] Render gambar slide asli (LibreOffice)\n";
if (slideRenderAvailable()) {
    $hiddenMap = [];
    foreach ($slides as $s) $hiddenMap[$s['slide_no']] = $s['hidden'];
    $t = microtime(true);
    $n = learnApplySlideRender($mid, $sample, $hiddenMap, count($slides));
    check($n === 5, sprintf('5 slide terlihat dirender, slide tersembunyi dilewati (%d gambar, %.1f dtk)', $n, microtime(true) - $t));
    $rendered = learnMaterialPayload(learnMaterialFor($user, $mid))['slides'];
    check($rendered[4]['slide_image'] === null && $rendered[5]['slide_image'] !== null, 'halaman PDF dipetakan ke slide setelah slide tersembunyi');
    $info = getimagesize(__DIR__ . '/../' . $rendered[1]['slide_image']);
    check($info && $info[0] === 1600 && $info[2] === IMAGETYPE_JPEG, 'gambar slide JPEG lebar 1600 px');
    $old = $rendered[1]['slide_image'];
    learnApplySlideRender($mid, $sample, $hiddenMap, count($slides));
    check(is_file(__DIR__ . '/../' . learnMaterialPayload(learnMaterialFor($user, $mid))['slides'][1]['slide_image']), 'render ulang tetap menyimpan gambar valid');
    check(count(learnImageParts(DB::one('SELECT * FROM learn_slides WHERE id = ?', [$slideIds[1]]))) === 1, 'gambar slide utuh ikut dikirim ke Gemini');
    try { slideRenderMapPages(['a', 'b'], [], 6); check(false, 'jumlah halaman tidak cocok ditolak'); } catch (SlideRenderException $e) { check(true, 'jumlah halaman tidak cocok ditolak'); }
} else {
    check(false, 'perender slide tersedia di server');
}
check(count($payload['slides'][2]['images']) === 1 && is_file(__DIR__ . '/../' . $payload['slides'][2]['images'][0]), 'gambar tersimpan di uploads/learn');
try { learnMaterialFor(['id' => $uid + 999, 'role' => 'pengajar'], $mid); check(false, 'pengajar lain ditolak'); } catch (LearnException $e) { check($e->getCode() === 403, 'pengajar lain ditolak'); }

$stub = function (array $parts) {
    check(str_contains($parts[0]['text'], 'Buat tepat 2 soal HOTS'), 'prompt meminta jumlah soal yang dipilih guru');
    return ['model' => 'stub', 'text' => json_encode(['questions' => [
        ['question' => 'Sebuah danau tercemar sehingga fitoplankton berkurang. Analisis dampaknya?', 'options' => ['Ikan bertambah', 'Konsumen I menurun', 'Cahaya berkurang', 'Suhu naik', 'Tanah subur'], 'correct_index' => 1, 'explanation' => 'Produsen berkurang.', 'bloom_level' => 'C4'],
        ['question' => 'Evaluasi strategi konservasi berikut?', 'options' => ['Opsi 1', 'Opsi 2', 'Opsi 3', 'Opsi 4', 'Opsi 5'], 'correct_index' => 4, 'explanation' => 'Opsi 5 tepat.', 'bloom_level' => 'C5'],
    ]])];
};
$noRewrite = fn() => ['text' => '{}'];
$gen = learnGenerateForSlide($m, $slideIds[1], 2, $stub, $noRewrite);
check($gen['generated'] === 2 && count($gen['drafts']) === 2 && $gen['drafts'][0]['status'] === 'pending', 'dua draf pending tersimpan');
DB::execute("INSERT INTO learn_slides (material_id, slide_no, title, body, images, is_selected) VALUES (?, 99, '', '', '[]', 0)", [$mid]);
$emptyManual = (int)DB::lastId();
try { learnGenerateForSlide($m, $emptyManual, 2, $stub); check(false, 'slide tanpa teks/gambar tidak bisa di-generate'); } catch (LearnException $e) { check(true, 'slide tanpa teks/gambar tidak bisa di-generate'); }
DB::execute('DELETE FROM learn_slides WHERE id = ?', [$emptyManual]);
try { learnPublish($m, ['category_id' => $cid]); check(false, 'publish ditolak sebelum ada soal disetujui'); } catch (LearnException $e) { check(true, 'publish ditolak sebelum ada soal disetujui'); }

$d = $gen['drafts'];
DB::execute("UPDATE learn_question_drafts SET status = 'approved' WHERE id = ?", [$d[0]['id']]);
try { learnPublish($m, ['category_id' => $cid]); check(false, 'publish meminta review draf pending'); } catch (LearnException $e) { check($e->getCode() === 409, 'publish meminta review draf pending'); }
DB::execute("UPDATE learn_question_drafts SET status = 'approved' WHERE id = ?", [$d[1]['id']]);
$quiz = learnPublish(learnMaterialFor($user, $mid), ['category_id' => $cid, 'difficulty' => 'hard']);
$qid = (int)$quiz['id'];
check((int)$quiz['is_published'] === 1 && (int)$quiz['total_questions'] === 2 && $quiz['difficulty'] === 'hard', 'kuis terbit dengan 2 soal');
$opts = DB::all('SELECT o.is_correct FROM options o JOIN questions q ON q.id = o.question_id WHERE q.quiz_id = ? ORDER BY q.order_num, o.order_num', [$qid]);
check(count($opts) === 10 && array_sum(array_column($opts, 'is_correct')) === 2, 'tiap soal 5 opsi dengan satu kunci');
check(learnQuizHasMaterial($qid), 'kuis ditandai memiliki materi Learn');

$player = learnPlayerSlides([$qid]);
check(count($player) === 4 && count($player[1]['question_ids']) === 2 && $player[0]['question_ids'] === [], 'slide pemain + tautan soal per slide');
check(!empty($player[1]['slide_image']), 'data pemain menyertakan gambar slide asli');
$qs = DB::all('SELECT id, order_num FROM questions WHERE quiz_id = ?', [$qid]);
$ordered = learnOrderQuestions(array_reverse($qs), $player);
check(array_map(fn($q) => (int)$q['id'], $ordered) === $player[1]['question_ids'], 'soal diurutkan mengikuti slide');

echo "[4] Edit, tolak, terbit ulang\n";
DB::execute("UPDATE learn_question_drafts SET status = 'rejected' WHERE id = ?", [$d[1]['id']]);
DB::execute('UPDATE learn_question_drafts SET question_text = ? WHERE id = ?', ['Soal disunting guru', $d[0]['id']]);
$quiz2 = learnPublish(learnMaterialFor($user, $mid), ['category_id' => $cid]);
check((int)$quiz2['id'] === $qid && (int)$quiz2['total_questions'] === 1, 'terbit ulang memperbarui kuis yang sama (soal ditolak dihapus)');
check(DB::one('SELECT question_text FROM questions WHERE quiz_id = ?', [$qid])['question_text'] === 'Soal disunting guru', 'suntingan guru tersinkron');
check(DB::one('SELECT question_id FROM learn_question_drafts WHERE id = ?', [$d[1]['id']])['question_id'] === null, 'tautan draf ditolak dilepas');

if ($live) {
    echo "[5] Gemini sungguhan (slide 2 & 3)\n";
    check(geminiConfigured(), 'kunci Gemini terbaca');
    foreach ([1 => 2, 2 => 1] as $idx => $count) {
        $t = microtime(true);
        try {
            $r = learnGenerateForSlide(learnMaterialFor($user, $mid), $slideIds[$idx], $count);
            $pending = array_values(array_filter($r['drafts'], fn($x) => $x['status'] === 'pending'));
            check(count($pending) === $count, sprintf('slide %d: %d soal dari %s (%.1f dtk)', $idx + 1, count($pending), $r['model'], microtime(true) - $t));
            foreach ($pending as $p) {
                check(count($p['options']) === 5 && $p['correct_index'] >= 0 && $p['correct_index'] <= 4 && in_array($p['bloom_level'], ['C4', 'C5', 'C6'], true), '  format HOTS A–E valid');
                echo '       ' . mb_substr(str_replace("\n", ' ', $p['question_text']), 0, 160) . "\n";
            }
        } catch (Throwable $e) {
            check(false, 'slide ' . ($idx + 1) . ': ' . $e->getMessage());
        }
    }
}

learnDeleteFiles($mid);
echo "\nHasil: $pass lolos, $fail gagal\n";
exit($fail ? 1 : 0);
