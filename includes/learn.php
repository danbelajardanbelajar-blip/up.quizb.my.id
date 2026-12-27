<?php
// ============================================
// includes/learn.php — Mode Learn: materi slide → soal HOTS (Gemini) → kuis
// Tabel:
//   learn_materials        satu materi (impor PPTX atau manual) milik pengajar/admin
//   learn_slides           slide materi; is_selected = ditampilkan & dibuatkan soal
//   learn_question_drafts  usulan soal per slide (pending/approved/rejected) dan
//                          tautan question_id setelah dipublikasikan ke tabel questions
// ============================================

require_once __DIR__ . '/gemini.php';
require_once __DIR__ . '/slide-render.php';

const LEARN_MAX_QUESTIONS_PER_SLIDE = 10;
const LEARN_OPTION_COUNT = 5;

class LearnException extends RuntimeException {}

function learnEnsureTables(): void {
    static $done = false;
    if ($done) return;
    DB::execute("CREATE TABLE IF NOT EXISTS learn_materials (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        category_id INT UNSIGNED NULL,
        created_by INT UNSIGNED NOT NULL,
        quiz_id INT UNSIGNED NULL,
        source_name VARCHAR(255) NULL,
        difficulty ENUM('easy','medium','hard') NOT NULL DEFAULT 'hard',
        status ENUM('draft','published') NOT NULL DEFAULT 'draft',
        published_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_learn_owner (created_by),
        KEY idx_learn_quiz (quiz_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS learn_slides (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        material_id INT UNSIGNED NOT NULL,
        slide_no SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        title VARCHAR(255) NOT NULL DEFAULT '',
        body MEDIUMTEXT NULL,
        notes TEXT NULL,
        images TEXT NULL COMMENT 'JSON daftar path gambar relatif',
        slide_image VARCHAR(255) NULL COMMENT 'Gambar render slide utuh (uploads/learn/...)',
        source_slide_no SMALLINT UNSIGNED NULL COMMENT 'Nomor slide pada berkas PPTX asal',
        is_selected TINYINT(1) NOT NULL DEFAULT 1,
        question_count TINYINT UNSIGNED NOT NULL DEFAULT 2,
        KEY idx_learn_slide_material (material_id, slide_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS learn_question_drafts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        material_id INT UNSIGNED NOT NULL,
        slide_id INT UNSIGNED NOT NULL,
        question_text TEXT NOT NULL,
        options_json TEXT NOT NULL,
        correct_index TINYINT UNSIGNED NOT NULL DEFAULT 0,
        explanation TEXT NULL,
        bloom_level VARCHAR(8) NULL,
        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        question_id INT UNSIGNED NULL,
        order_num SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_learn_draft_slide (slide_id),
        KEY idx_learn_draft_material (material_id),
        KEY idx_learn_draft_question (question_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Kolom tambahan (v2: gambar slide asli) untuk tabel yang dibuat sebelum versi ini.
    $cols = array_column(DB::all('SHOW COLUMNS FROM learn_slides'), 'Field');
    if (!in_array('slide_image', $cols, true)) {
        DB::execute("ALTER TABLE learn_slides ADD COLUMN slide_image VARCHAR(255) NULL COMMENT 'Gambar render slide utuh (uploads/learn/...)' AFTER images");
    }
    if (!in_array('source_slide_no', $cols, true)) {
        DB::execute("ALTER TABLE learn_slides ADD COLUMN source_slide_no SMALLINT UNSIGNED NULL COMMENT 'Nomor slide pada berkas PPTX asal' AFTER slide_image");
        // Materi impor lama: urutan slide masih sama dengan berkas asal.
        DB::execute('UPDATE learn_slides s JOIN learn_materials m ON m.id = s.material_id SET s.source_slide_no = s.slide_no WHERE m.source_name IS NOT NULL');
    }
    $done = true;
}

function learnValidImagePath(?string $p): ?string {
    return is_string($p) && preg_match('#^uploads/learn/\d+/[A-Za-z0-9_.-]+$#', $p) ? $p : null;
}

/**
 * Render .pptx menjadi gambar slide dan pasang ke slide materi berdasarkan source_slide_no.
 * Mengembalikan jumlah slide yang mendapat gambar. Melempar SlideRenderException bila gagal.
 */
function learnApplySlideRender(int $materialId, string $pptxPath, array $hiddenBySourceNo, int $deckSlideCount): int {
    $render = slideRenderDeck($pptxPath);
    try {
        $map = slideRenderMapPages($render['pages'], $hiddenBySourceNo, $deckSlideCount);
        $dir = learnUploadDir($materialId);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new LearnException('Folder gambar materi tidak dapat dibuat', 500);
        $rows = DB::all('SELECT id, slide_image, source_slide_no FROM learn_slides WHERE material_id = ? AND source_slide_no IS NOT NULL', [$materialId]);
        $applied = 0;
        foreach ($rows as $r) {
            $src = $map[(int)$r['source_slide_no']] ?? null;
            if (!$src) continue;
            $name = 'slide_' . (int)$r['id'] . '_' . substr(sha1_file($src), 0, 10) . '.jpg';
            if (!@copy($src, $dir . '/' . $name)) continue;
            $old = learnValidImagePath($r['slide_image']);
            if ($old && $old !== 'uploads/learn/' . $materialId . '/' . $name) @unlink(__DIR__ . '/../' . $old);
            DB::execute('UPDATE learn_slides SET slide_image = ? WHERE id = ?', ['uploads/learn/' . $materialId . '/' . $name, (int)$r['id']]);
            $applied++;
        }
        return $applied;
    } finally {
        slideRenderCleanup($render['workdir']);
    }
}

/** Ambil materi dan pastikan pengguna boleh mengelolanya (admin atau pemilik). */
function learnMaterialFor(array $user, int $materialId): array {
    $m = DB::one('SELECT * FROM learn_materials WHERE id = ?', [$materialId]);
    if (!$m) throw new LearnException('Materi tidak ditemukan', 404);
    if (($user['role'] ?? '') !== 'admin' && (int)$m['created_by'] !== (int)$user['id']) {
        throw new LearnException('Anda tidak memiliki akses ke materi ini', 403);
    }
    return $m;
}

function learnUploadDir(int $materialId): string {
    return __DIR__ . '/../uploads/learn/' . $materialId;
}

/** Simpan gambar slide ke uploads/learn/{material}/ dan kembalikan path relatifnya. */
function learnStoreImages(int $materialId, int $slideId, array $images): array {
    if (!$images) return [];
    $dir = learnUploadDir($materialId);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new LearnException('Folder gambar materi tidak dapat dibuat', 500);
    }
    $paths = [];
    foreach (array_values($images) as $k => $img) {
        $ext = in_array($img['ext'] ?? '', ['png', 'jpg', 'gif', 'webp'], true) ? $img['ext'] : null;
        if (!$ext) continue;
        // Pastikan isi benar-benar gambar raster, bukan sekadar ekstensi.
        $info = @getimagesizefromstring($img['data']);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) continue;
        $name = $slideId . '_' . ($k + 1) . '_' . substr(sha1($img['data']), 0, 10) . '.' . $ext;
        if (file_put_contents($dir . '/' . $name, $img['data']) === false) continue;
        $paths[] = 'uploads/learn/' . $materialId . '/' . $name;
    }
    return $paths;
}

function learnDeleteFiles(int $materialId): void {
    $dir = learnUploadDir($materialId);
    if (!is_dir($dir)) return;
    foreach (glob($dir . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($dir);
}

function learnSlideImages(?string $json): array {
    $list = json_decode((string)$json, true);
    if (!is_array($list)) return [];
    return array_values(array_filter($list, fn($p) => is_string($p) && preg_match('#^uploads/learn/\d+/[A-Za-z0-9_.-]+$#', $p)));
}

function learnDecodeDraft(array $d): array {
    $opts = json_decode((string)$d['options_json'], true);
    $d['options'] = is_array($opts) ? array_values(array_map('strval', $opts)) : [];
    $d['correct_index'] = (int)$d['correct_index'];
    $d['id'] = (int)$d['id'];
    $d['slide_id'] = (int)$d['slide_id'];
    $d['question_id'] = $d['question_id'] !== null ? (int)$d['question_id'] : null;
    unset($d['options_json']);
    return $d;
}

/** Struktur lengkap materi untuk layar pengelolaan. */
function learnMaterialPayload(array $m): array {
    $slides = DB::all('SELECT * FROM learn_slides WHERE material_id = ? ORDER BY slide_no, id', [(int)$m['id']]);
    $drafts = DB::all('SELECT * FROM learn_question_drafts WHERE material_id = ? ORDER BY slide_id, order_num, id', [(int)$m['id']]);
    $bySlide = [];
    foreach ($drafts as $d) $bySlide[(int)$d['slide_id']][] = learnDecodeDraft($d);
    foreach ($slides as &$s) {
        $s['id'] = (int)$s['id'];
        $s['slide_no'] = (int)$s['slide_no'];
        $s['is_selected'] = (int)$s['is_selected'];
        $s['question_count'] = (int)$s['question_count'];
        $s['images'] = learnSlideImages($s['images']);
        $s['slide_image'] = learnValidImagePath($s['slide_image'] ?? null);
        $s['source_slide_no'] = isset($s['source_slide_no']) ? (int)$s['source_slide_no'] : null;
        $s['drafts'] = $bySlide[$s['id']] ?? [];
    }
    unset($s);
    $m['id'] = (int)$m['id'];
    $m['quiz_id'] = $m['quiz_id'] !== null ? (int)$m['quiz_id'] : null;
    $m['category_id'] = $m['category_id'] !== null ? (int)$m['category_id'] : null;
    $m['slides'] = $slides;
    return $m;
}

/** Bersihkan label "A." / "a)" di awal pilihan dari jawaban model. */
function learnStripOptionLabel(string $s): string {
    return trim(preg_replace('/^\s*(?:\(?[A-Ea-e][\).:]|[A-Ea-e]\s*[-–])\s+/u', '', $s));
}

/**
 * Validasi & normalisasi soal dari Gemini: tepat 5 pilihan unik, satu kunci (indeks 0–4).
 * Mengembalikan hanya soal yang sah.
 */
function learnNormalizeGenerated($decoded, int $limit): array {
    $items = is_array($decoded) ? ($decoded['questions'] ?? $decoded) : [];
    if (!is_array($items)) return [];
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $q = trim((string)($it['question'] ?? $it['question_text'] ?? ''));
        $opts = array_map(fn($o) => mb_substr(learnStripOptionLabel((string)$o), 0, 500), (array)($it['options'] ?? []));
        $opts = array_values(array_filter($opts, fn($o) => $o !== ''));
        $ci = $it['correct_index'] ?? null;
        if (is_string($ci) && preg_match('/^[A-Ea-e]$/', trim($ci))) $ci = ord(strtoupper(trim($ci))) - 65;
        $ci = is_numeric($ci) ? (int)$ci : -1;
        if ($q === '' || count($opts) !== LEARN_OPTION_COUNT || $ci < 0 || $ci >= LEARN_OPTION_COUNT) continue;
        if (count(array_unique(array_map('mb_strtolower', $opts))) !== LEARN_OPTION_COUNT) continue;
        $bloom = strtoupper(trim((string)($it['bloom_level'] ?? '')));
        $out[] = [
            'question_text' => mb_substr($q, 0, 4000),
            'options'       => $opts,
            'correct_index' => $ci,
            'explanation'   => mb_substr(trim((string)($it['explanation'] ?? '')), 0, 4000),
            'bloom_level'   => in_array($bloom, ['C4', 'C5', 'C6'], true) ? $bloom : null,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

function learnGenerationSchema(): array {
    return [
        'type' => 'OBJECT',
        'properties' => [
            'questions' => [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'question'      => ['type' => 'STRING'],
                        'options'       => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'correct_index' => ['type' => 'INTEGER'],
                        'explanation'   => ['type' => 'STRING'],
                        'bloom_level'   => ['type' => 'STRING', 'enum' => ['C4', 'C5', 'C6']],
                    ],
                    'required' => ['question', 'options', 'correct_index', 'explanation', 'bloom_level'],
                ],
            ],
        ],
        'required' => ['questions'],
    ];
}

const LEARN_SYSTEM_PROMPT = <<<TXT
Anda adalah guru profesional penyusun soal asesmen berstandar HOTS (Higher Order Thinking Skills) setingkat olimpiade.
Tugas: menyusun soal pilihan ganda dari SATU slide materi pelajaran.
Aturan wajib:
- Setiap soal menuntut analisis (C4), evaluasi (C5), atau mencipta (C6) pada Taksonomi Bloom revisi; bukan hafalan atau definisi langsung.
- Gunakan stimulus: kasus, situasi nyata, data, atau skenario singkat yang relevan dengan isi slide, lalu ajukan pertanyaan yang menuntut penalaran.
- Tingkat olimpiade: soal menuntut penalaran beberapa langkah atau penggabungan beberapa konsep, bukan sekadar istilah sulit atau kalimat berbelit. Semua informasi yang diperlukan tersedia pada stimulus atau slide.
- Tepat 5 pilihan jawaban (A sampai E), hanya satu yang benar dan tidak dapat diperdebatkan, tanpa "semua benar"/"semua salah".
- Panjang kelima pilihan harus hampir sama. Jawaban benar tidak boleh menjadi pilihan yang paling panjang maupun paling pendek: harus ada pengecoh yang sedikit lebih panjang dan pengecoh yang sedikit lebih pendek darinya.
- Untuk soal hitungan, isi pilihan hanya dengan angka dan satuannya (misalnya "250 kJ") tanpa alasan, dan kelima nilainya harus berbeda; aturan panjang tidak berlaku. Cara hitungnya ditulis di explanation.
- Kelima pilihan harus memuat jawaban yang berbeda. Jangan membuat pilihan dengan kesimpulan atau angka yang sama lalu hanya membedakan alasan atau susunan katanya.
- Kelima pilihan homogen: kategori, struktur kalimat, gaya bahasa, dan tingkat kerinciannya setara. Jawaban benar tidak boleh tampak lebih lengkap, lebih hati-hati, atau lebih ilmiah daripada pengecoh.
- Setiap pengecoh berasal dari miskonsepsi atau kesalahan penalaran yang lazim (misalnya sebab-akibat terbalik, satu langkah terlewat, syarat diabaikan), tampak meyakinkan bagi siswa yang belum paham, tetapi jelas salah bila dianalisis. Jangan membuat pengecoh yang konyol atau langsung gugur.
- Jangan memberi petunjuk ke kunci: hindari kata mutlak ("selalu", "pasti", "hanya") yang cuma muncul pada pengecoh dan pengulangan kata kunci soal yang cuma muncul pada jawaban benar.
- Jangan menuliskan huruf A–E di dalam teks pilihan.
- correct_index adalah indeks 0–4 dari pilihan yang benar; sebarkan posisi kunci secara acak di antara soal-soal, jangan menumpuk di indeks 0 atau posisi mana pun.
- explanation menjelaskan mengapa kunci benar dan mengapa pengecoh utama keliru, merujuk konsep pada slide. Tulis pembahasan final untuk siswa saja: tanpa catatan proses berpikir, tanpa membahas panjang pilihan, dan tanpa menyebut posisi pilihan ("pilihan pertama", "opsi B").
- Gunakan bahasa yang sama dengan materi slide (umumnya Bahasa Indonesia baku). Isi harus akurat dan tidak keluar dari cakupan materi.
Sebelum menjawab, periksa setiap soal: kerjakan ulang untuk memastikan kunci tepat dan tunggal, lalu bandingkan panjang kelima pilihan. Bila jawaban benar paling panjang, paling pendek, atau dapat ditebak tanpa memahami materi, tulis ulang pilihannya.
TXT;

/** Susun prompt untuk satu slide, termasuk konteks judul materi dan slide di sekitarnya. */
function learnBuildPrompt(array $material, array $slide, array $allSlides, int $count): string {
    $titles = [];
    foreach ($allSlides as $s) {
        if ((int)$s['is_selected'] !== 1) continue;
        $titles[] = '- Slide ' . (int)$s['slide_no'] . ': ' . ($s['title'] !== '' ? $s['title'] : '(tanpa judul)');
    }
    $parts = [
        'Judul materi: ' . $material['title'],
        "Daftar slide dalam materi (konteks):\n" . implode("\n", array_slice($titles, 0, 60)),
        '=== SLIDE ' . (int)$slide['slide_no'] . ' ===',
        'Judul slide: ' . ($slide['title'] !== '' ? $slide['title'] : '(tanpa judul)'),
        "Isi slide:\n" . (trim((string)$slide['body']) !== '' ? $slide['body'] : '(tidak ada teks; gunakan gambar terlampir bila ada)'),
    ];
    if (trim((string)$slide['notes']) !== '') $parts[] = "Catatan pembicara:\n" . $slide['notes'];
    $parts[] = 'Buat tepat ' . $count . ' soal HOTS pilihan ganda A–E berdasarkan slide ' . (int)$slide['slide_no'] . ' di atas.';
    return implode("\n\n", $parts);
}

/** Bagian prompt multimodal (gambar slide, maks 2 berkas, ≤ 3 MB). */
function learnImageParts(array $slide): array {
    $parts = [];
    $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    // Gambar slide utuh (hasil render) paling informatif untuk diagram dan tata letak.
    $candidates = learnSlideImages($slide['images'] ?? null);
    if ($full = learnValidImagePath($slide['slide_image'] ?? null)) array_unshift($candidates, $full);
    foreach ($candidates as $rel) {
        if (count($parts) >= 2) break;
        $file = __DIR__ . '/../' . $rel;
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!isset($mime[$ext]) || !is_file($file) || filesize($file) > 3 * 1024 * 1024) continue;
        $parts[] = ['inline_data' => ['mime_type' => $mime[$ext], 'data' => base64_encode((string)file_get_contents($file))]];
    }
    return $parts;
}

/** Pilihan pendek/angka ("250 kJ", "Hasan") tidak dinilai panjangnya. */
function learnLengthExempt(array $options): bool {
    if (max(array_map('mb_strlen', $options)) <= 12) return true;
    foreach ($options as $o) {
        if (!preg_match('/^[^\p{L}\d]*\d[\d.,\s]*[\p{L}%°²³\/]{0,12}$/u', $o)) return false;
    }
    return true;
}

/** 'longest'/'shortest' bila kunci dapat ditebak dari panjangnya; null bila aman. */
function learnKeyLengthIssue(array $options, int $correct): ?string {
    if (learnLengthExempt($options)) return null;
    $len = array_map('mb_strlen', $options);
    $key = $len[$correct];
    unset($len[$correct]);
    if ($key >= max($len)) return 'longest';
    if ($key < min($len)) return 'shortest'; // seri terpendek tidak menonjol; mewajibkannya memunculkan pengecoh ekstrem
    return null;
}

function learnRewriteSchema(): array {
    $variant = ['type' => 'OBJECT', 'properties' => ['longer' => ['type' => 'STRING'], 'shorter' => ['type' => 'STRING']], 'required' => ['longer', 'shorter']];
    return [
        'type' => 'OBJECT',
        'properties' => ['items' => ['type' => 'ARRAY', 'items' => [
            'type' => 'OBJECT',
            'properties' => ['no' => ['type' => 'INTEGER'], 'distractors' => ['type' => 'ARRAY', 'items' => $variant]],
            'required' => ['no', 'distractors'],
        ]]],
        'required' => ['items'],
    ];
}

const LEARN_REWRITE_SYSTEM_PROMPT = <<<TXT
Anda adalah editor soal pilihan ganda setingkat olimpiade. Jawaban benar pada soal berikut mudah ditebak dari panjangnya.
Untuk SETIAP pengecoh, tulis dua versi dengan maksud dan kesalahan konsep yang sama:
- longer: lebih panjang daripada jawaban benar, sekitar 3 sampai 10 karakter lebih banyak.
- shorter: lebih pendek daripada jawaban benar, sekitar 3 sampai 10 karakter lebih sedikit.
Aturan:
- Urutan distractors harus sama dengan urutan pengecoh yang diberikan, dan jumlahnya tepat 4 per soal.
- Setiap versi harus tetap SALAH, masuk akal bagi siswa yang belum paham, dan tidak bermakna sama dengan jawaban benar.
- Gaya bahasa dan struktur kalimat setara dengan jawaban benar. Perpanjang dengan rincian yang wajar, bukan kata pengisi.
- Jangan menulis huruf A–E, jumlah karakter, atau komentar apa pun. Gunakan bahasa yang sama dengan soal.
TXT;

function learnBuildRewritePrompt(array $questions): string {
    $blocks = [];
    foreach ($questions as $no => $q) {
        $key = $q['options'][$q['correct_index']];
        $n = mb_strlen($key);
        $lines = ['=== SOAL no ' . $no . ' ===', $q['question_text'], 'Jawaban benar (' . $n . ' karakter, JANGAN diubah): ' . $key,
            'Sasaran panjang: longer ' . ($n + 3) . '–' . ($n + 10) . ' karakter, shorter ' . max(1, $n - 10) . '–' . max(1, $n - 3) . ' karakter.', 'Pengecoh:'];
        $i = 0;
        foreach ($q['options'] as $k => $o) {
            if ($k !== $q['correct_index']) $lines[] = (++$i) . ') ' . $o . ' (' . mb_strlen($o) . ' karakter)';
        }
        $blocks[] = implode("\n", $lines);
    }
    return implode("\n\n", $blocks);
}

/**
 * Pilih satu versi (asli/longer/shorter) untuk tiap pengecoh sehingga kunci tidak terpanjang/terpendek
 * dan rentang panjangnya sekecil mungkin. Kunci tidak pernah diubah. Null bila tidak ada kombinasi sah.
 */
function learnPickBalancedOptions(array $q, array $variants): ?array {
    $slots = array_values(array_diff(array_keys($q['options']), [$q['correct_index']]));
    if (count($variants) !== count($slots)) return null;
    $combos = [$q['options']];
    foreach ($slots as $i => $slot) {
        $v = is_array($variants[$i] ?? null) ? $variants[$i] : [];
        $choices = [$q['options'][$slot]];
        foreach (['longer', 'shorter'] as $kind) {
            $t = mb_substr(learnStripOptionLabel(trim((string)($v[$kind] ?? ''))), 0, 500);
            if ($t !== '') $choices[] = $t;
        }
        $next = [];
        foreach ($combos as $c) foreach ($choices as $t) { $c[$slot] = $t; $next[] = $c; }
        $combos = $next;
    }
    $best = null;
    $bestScore = PHP_INT_MAX;
    foreach ($combos as $c) {
        if (learnKeyLengthIssue($c, $q['correct_index']) !== null) continue;
        if (count(array_unique(array_map('mb_strtolower', $c))) !== LEARN_OPTION_COUNT) continue;
        $len = array_map('mb_strlen', $c);
        $score = max($len) - min($len);
        if ($score < $bestScore) { $bestScore = $score; $best = $c; }
    }
    return $best;
}

/**
 * Minta Gemini menulis ulang pengecoh pada soal yang kuncinya terpanjang/terpendek (maks 2 putaran).
 * Kegagalan di sini tidak membatalkan soal: soal asli tetap dipakai. $remaining = sisa detik.
 */
function learnBalanceLengths(array $questions, callable $rewriter, callable $remaining): array {
    for ($round = 0; $round < 2; $round++) {
        $bad = array_filter($questions, fn($q) => learnKeyLengthIssue($q['options'], $q['correct_index']) !== null);
        if (!$bad || $remaining() < 12) break;
        try {
            $reply = $rewriter([['text' => learnBuildRewritePrompt($bad)]], min(35, $remaining()));
        } catch (GeminiException $e) {
            error_log('[learn] penyeimbangan pilihan gagal: ' . $e->getMessage());
            break;
        }
        $decoded = json_decode(learnStripJsonFence((string)$reply['text']), true);
        foreach ((array)($decoded['items'] ?? []) as $it) {
            $no = is_array($it) ? (int)($it['no'] ?? -1) : -1;
            if (!isset($bad[$no])) continue;
            $picked = learnPickBalancedOptions($bad[$no], array_values((array)($it['distractors'] ?? [])));
            if ($picked) $questions[$no]['options'] = $picked;
        }
    }
    return $questions;
}

/** Acak pilihan dengan kunci di posisi yang paling jarang dipakai. $used = jumlah kunci per posisi 0–4. */
function learnSpreadKeys(array $questions, array $used): array {
    foreach ($questions as &$q) {
        // Pembahasan yang menyebut posisi ("pilihan pertama", "opsi B") akan salah bila pilihan diacak.
        if (!preg_match('/\b(?:pilihan|opsi|jawaban)\s+(?:pertama|kedua|ketiga|keempat|kelima|[A-E]\b)/ui', $q['explanation'])) {
            $least = array_keys($used, min($used), true);
            $target = $least[array_rand($least)];
            $key = $q['options'][$q['correct_index']];
            $rest = $q['options'];
            unset($rest[$q['correct_index']]);
            $rest = array_values($rest);
            shuffle($rest);
            array_splice($rest, $target, 0, [$key]);
            $q['options'] = $rest;
            $q['correct_index'] = $target;
        }
        $used[$q['correct_index']]++;
    }
    unset($q);
    return $questions;
}

function learnStripJsonFence(string $text): string {
    return trim(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text)));
}

/**
 * Minta Gemini membuat soal untuk satu slide lalu simpan sebagai draf pending.
 * Draf pending/rejected lama milik slide ini diganti; draf yang sudah disetujui dipertahankan.
 */
function learnGenerateForSlide(array $material, int $slideId, int $count, ?callable $generator = null, ?callable $rewriter = null): array {
    $slide = DB::one('SELECT * FROM learn_slides WHERE id = ? AND material_id = ?', [$slideId, (int)$material['id']]);
    if (!$slide) throw new LearnException('Slide tidak ditemukan', 404);
    $count = max(1, min(LEARN_MAX_QUESTIONS_PER_SLIDE, $count));
    if (trim((string)$slide['body']) === '' && trim((string)$slide['title']) === '' && !learnSlideImages($slide['images']) && !learnValidImagePath($slide['slide_image'] ?? null)) {
        throw new LearnException('Slide ' . (int)$slide['slide_no'] . ' tidak memiliki teks atau gambar untuk dibuatkan soal.', 422);
    }
    $all = DB::all('SELECT slide_no, title, is_selected FROM learn_slides WHERE material_id = ? ORDER BY slide_no, id', [(int)$material['id']]);
    $prompt = learnBuildPrompt($material, $slide, $all, $count);
    $parts = array_merge([['text' => $prompt]], learnImageParts($slide));

    // Seluruh pembuatan soal satu slide dibatasi ~95 detik agar tidak melewati batas nginx (120 dtk).
    $started = microtime(true);
    $generator = $generator ?? fn(array $p, float $deadline) => geminiGenerate($p, [
        'system' => LEARN_SYSTEM_PROMPT, 'schema' => learnGenerationSchema(),
        'temperature' => 0.7, 'max_tokens' => 8192, 'deadline' => $deadline, 'attempt_timeout' => 40,
    ]);
    $questions = [];
    $model = '';
    for ($try = 0; $try < 2 && count($questions) < $count; $try++) {
        $left = 95 - (microtime(true) - $started);
        if ($try > 0 && $left < 15) break;
        try {
            $reply = $generator($parts, $left);
        } catch (GeminiException $e) {
            if ($questions) break; // simpan soal sah dari percobaan pertama
            throw $e;
        }
        $model = $reply['model'] ?? '';
        $fresh = learnNormalizeGenerated(json_decode(learnStripJsonFence((string)$reply['text']), true), $count - count($questions));
        $questions = array_merge($questions, $fresh);
    }
    if (!$questions) throw new LearnException('Gemini belum menghasilkan soal yang valid untuk slide ini. Coba buat ulang.', 502);

    $rewriter = $rewriter ?? fn(array $p, float $deadline) => geminiGenerate($p, [
        'system' => LEARN_REWRITE_SYSTEM_PROMPT, 'schema' => learnRewriteSchema(),
        'temperature' => 0.4, 'max_tokens' => 8192, 'deadline' => $deadline, 'attempt_timeout' => 20,
    ]);
    $questions = learnBalanceLengths($questions, $rewriter, fn() => 95 - (microtime(true) - $started));
    $unbalanced = count(array_filter($questions, fn($q) => learnKeyLengthIssue($q['options'], $q['correct_index']) !== null));
    if ($unbalanced) error_log('[learn] slide ' . $slideId . ': ' . $unbalanced . ' soal masih dengan kunci terpanjang/terpendek');

    // Ratakan posisi kunci terhadap draf lain pada materi ini (draf yang akan diganti tidak dihitung).
    $used = array_fill(0, LEARN_OPTION_COUNT, 0);
    foreach (DB::all("SELECT correct_index FROM learn_question_drafts WHERE material_id = ? AND status <> 'rejected' AND NOT (slide_id = ? AND status <> 'approved' AND question_id IS NULL)", [(int)$material['id'], $slideId]) as $row) {
        if (isset($used[(int)$row['correct_index']])) $used[(int)$row['correct_index']]++;
    }
    $questions = learnSpreadKeys($questions, $used);

    DB::execute("DELETE FROM learn_question_drafts WHERE slide_id = ? AND status <> 'approved' AND question_id IS NULL", [$slideId]);
    $order = (int)(DB::one('SELECT COALESCE(MAX(order_num), 0) AS m FROM learn_question_drafts WHERE slide_id = ?', [$slideId])['m'] ?? 0);
    foreach ($questions as $q) {
        DB::execute(
            'INSERT INTO learn_question_drafts (material_id, slide_id, question_text, options_json, correct_index, explanation, bloom_level, status, order_num)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int)$material['id'], $slideId, $q['question_text'], json_encode($q['options'], JSON_UNESCAPED_UNICODE),
             $q['correct_index'], $q['explanation'], $q['bloom_level'], 'pending', ++$order]
        );
    }
    DB::execute('UPDATE learn_slides SET question_count = ? WHERE id = ?', [$count, $slideId]);
    $drafts = DB::all('SELECT * FROM learn_question_drafts WHERE slide_id = ? ORDER BY order_num, id', [$slideId]);
    return ['drafts' => array_map('learnDecodeDraft', $drafts), 'model' => $model, 'generated' => count($questions), 'unbalanced' => $unbalanced];
}

/** Validasi masukan edit draf dari pengajar. */
function learnValidateDraftInput(array $body): array {
    $q = trim((string)($body['question_text'] ?? ''));
    $opts = array_map(fn($o) => mb_substr(trim((string)$o), 0, 500), (array)($body['options'] ?? []));
    $ci = (int)($body['correct_index'] ?? -1);
    if (mb_strlen($q) < 5) throw new LearnException('Teks soal minimal 5 karakter', 422);
    if (count($opts) !== LEARN_OPTION_COUNT || in_array('', $opts, true)) throw new LearnException('Lengkapi kelima pilihan jawaban A–E', 422);
    if ($ci < 0 || $ci >= LEARN_OPTION_COUNT) throw new LearnException('Pilih satu kunci jawaban', 422);
    return [
        'question_text' => mb_substr($q, 0, 4000),
        'options' => array_values($opts),
        'correct_index' => $ci,
        'explanation' => mb_substr(trim((string)($body['explanation'] ?? '')), 0, 4000),
    ];
}

function learnUniqueSlug(string $title, int $ignoreId = 0): string {
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') ?: 'materi-learn';
    $base = substr($base, 0, 200);
    $slug = $base;
    for ($i = 1; DB::one('SELECT id FROM quizzes WHERE slug = ? AND id <> ?', [$slug, $ignoreId]); $i++) $slug = $base . '-' . $i;
    return $slug;
}

/**
 * Terbitkan materi: buat/perbarui kuis, sinkronkan soal yang disetujui ke tabel questions/options.
 * Draf disetujui → INSERT/UPDATE soal; soal yang sebelumnya terbit tapi kini tidak disetujui → DELETE.
 */
function learnPublish(array $material, array $opts = []): array {
    $mid = (int)$material['id'];
    $categoryId = (int)($opts['category_id'] ?? $material['category_id'] ?? 0);
    $title = trim((string)($opts['title'] ?? $material['title']));
    $difficulty = in_array($opts['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $opts['difficulty'] : $material['difficulty'];
    if (mb_strlen($title) < 3) throw new LearnException('Judul minimal 3 karakter', 422);
    if ($categoryId <= 0 || !DB::one('SELECT id FROM categories WHERE id = ?', [$categoryId])) throw new LearnException('Pilih kategori kuis', 422);

    $approved = DB::all(
        "SELECT d.*, s.slide_no FROM learn_question_drafts d
         JOIN learn_slides s ON s.id = d.slide_id
         WHERE d.material_id = ? AND d.status = 'approved' AND s.is_selected = 1
         ORDER BY s.slide_no, s.id, d.order_num, d.id",
        [$mid]
    );
    if (!$approved) throw new LearnException('Belum ada soal yang disetujui pada slide terpilih', 422);
    $pending = (int)(DB::one(
        "SELECT COUNT(*) AS n FROM learn_question_drafts d JOIN learn_slides s ON s.id = d.slide_id
         WHERE d.material_id = ? AND d.status = 'pending' AND s.is_selected = 1", [$mid]
    )['n'] ?? 0);
    if ($pending > 0 && empty($opts['skip_pending'])) {
        throw new LearnException($pending . ' usulan soal belum direview. Setujui atau tolak terlebih dahulu.', 409);
    }

    $pdo = DB::conn();
    $pdo->beginTransaction();
    try {
        $quizId = (int)($material['quiz_id'] ?? 0);
        $existing = $quizId ? DB::one('SELECT id, category_id FROM quizzes WHERE id = ?', [$quizId]) : null;
        $description = 'Materi Learn: ' . count(array_unique(array_column($approved, 'slide_id'))) . ' slide dengan soal HOTS pilihan ganda A–E.';
        if (!$existing) {
            DB::execute(
                'INSERT INTO quizzes (title, slug, description, category_id, difficulty, time_limit, passing_score, is_published, max_attempts, require_camera, created_by)
                 VALUES (?, ?, ?, ?, ?, 600, 60, 1, 0, 0, ?)',
                [$title, learnUniqueSlug($title), $description, $categoryId, $difficulty, (int)$material['created_by']]
            );
            $quizId = (int)DB::lastId();
            DB::execute('UPDATE categories SET quiz_count = quiz_count + 1 WHERE id = ?', [$categoryId]);
            // Kuis lama terhapus: tautan soal lama tidak lagi berlaku.
            DB::execute('UPDATE learn_question_drafts SET question_id = NULL WHERE material_id = ?', [$mid]);
            foreach ($approved as &$a) $a['question_id'] = null;
            unset($a);
        } else {
            DB::execute(
                'UPDATE quizzes SET title = ?, slug = ?, category_id = ?, difficulty = ?, description = ?, is_published = 1, updated_at = NOW() WHERE id = ?',
                [$title, learnUniqueSlug($title, $quizId), $categoryId, $difficulty, $description, $quizId]
            );
            if ((int)$existing['category_id'] !== $categoryId) {
                DB::execute('UPDATE categories SET quiz_count = GREATEST(0, quiz_count - 1) WHERE id = ?', [(int)$existing['category_id']]);
                DB::execute('UPDATE categories SET quiz_count = quiz_count + 1 WHERE id = ?', [$categoryId]);
            }
        }

        // Soal yang dulu diterbitkan dari materi ini tetapi tidak lagi disetujui/terpilih → hapus.
        $keepIds = array_values(array_filter(array_map(fn($a) => (int)$a['question_id'], $approved)));
        $stale = DB::all(
            "SELECT d.id, d.question_id FROM learn_question_drafts d
             LEFT JOIN learn_slides s ON s.id = d.slide_id
             WHERE d.material_id = ? AND d.question_id IS NOT NULL
               AND (d.status <> 'approved' OR s.id IS NULL OR s.is_selected = 0)",
            [$mid]
        );
        foreach ($stale as $st) {
            if (in_array((int)$st['question_id'], $keepIds, true)) continue;
            DB::execute('DELETE FROM options WHERE question_id = ?', [(int)$st['question_id']]);
            DB::execute('DELETE FROM questions WHERE id = ? AND quiz_id = ?', [(int)$st['question_id'], $quizId]);
            DB::execute('UPDATE learn_question_drafts SET question_id = NULL WHERE id = ?', [(int)$st['id']]);
        }

        $order = 0;
        foreach ($approved as $a) {
            $order++;
            $opts5 = json_decode((string)$a['options_json'], true) ?: [];
            $qid = (int)($a['question_id'] ?? 0);
            if ($qid && DB::one('SELECT id FROM questions WHERE id = ? AND quiz_id = ?', [$qid, $quizId])) {
                DB::execute('UPDATE questions SET question_text = ?, type = ?, points = 10, order_num = ?, explanation = ? WHERE id = ?',
                    [$a['question_text'], 'multiple', $order, $a['explanation'], $qid]);
                DB::execute('DELETE FROM options WHERE question_id = ?', [$qid]);
            } else {
                DB::execute('INSERT INTO questions (quiz_id, question_text, type, points, order_num, explanation) VALUES (?, ?, ?, ?, ?, ?)',
                    [$quizId, $a['question_text'], 'multiple', 10, $order, $a['explanation']]);
                $qid = (int)DB::lastId();
                DB::execute('UPDATE learn_question_drafts SET question_id = ? WHERE id = ?', [$qid, (int)$a['id']]);
            }
            foreach (array_values($opts5) as $i => $text) {
                DB::execute('INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?, ?, ?, ?)',
                    [$qid, (string)$text, $i === (int)$a['correct_index'] ? 1 : 0, $i + 1]);
            }
        }

        DB::execute('UPDATE quizzes SET total_questions = (SELECT COUNT(*) FROM questions WHERE quiz_id = ?) WHERE id = ?', [$quizId, $quizId]);
        DB::execute("UPDATE learn_materials SET quiz_id = ?, title = ?, category_id = ?, difficulty = ?, status = 'published', published_at = NOW() WHERE id = ?",
            [$quizId, $title, $categoryId, $difficulty, $mid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    return DB::one('SELECT q.*, q.total_questions AS question_count, c.name AS category_name FROM quizzes q LEFT JOIN categories c ON c.id = q.category_id WHERE q.id = ?', [$quizId]);
}

/** Apakah kuis memiliki materi Learn yang sudah terbit. Aman sebelum migrasi (tabel belum ada). */
function learnQuizHasMaterial(int $quizId): bool {
    try {
        return (bool)DB::one("SELECT id FROM learn_materials WHERE quiz_id = ? AND status = 'published' LIMIT 1", [$quizId]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Data slide untuk pemain mode Learn atas sekumpulan kuis (urut sesuai $quizIds).
 * Setiap slide: id, quiz_id, slide_no, title, body, images[], question_ids[].
 */
function learnPlayerSlides(array $quizIds): array {
    $slides = [];
    foreach (array_values(array_unique(array_map('intval', $quizIds))) as $quizId) {
        try {
            $m = DB::one("SELECT id FROM learn_materials WHERE quiz_id = ? AND status = 'published' ORDER BY id DESC LIMIT 1", [$quizId]);
        } catch (Throwable $e) {
            return [];
        }
        if (!$m) continue;
        $rows = DB::all('SELECT id, slide_no, title, body, images, slide_image FROM learn_slides WHERE material_id = ? AND is_selected = 1 ORDER BY slide_no, id', [(int)$m['id']]);
        $links = DB::all(
            "SELECT d.slide_id, d.question_id FROM learn_question_drafts d
             JOIN questions q ON q.id = d.question_id AND q.quiz_id = ?
             WHERE d.material_id = ? AND d.status = 'approved'
             ORDER BY q.order_num, q.id",
            [$quizId, (int)$m['id']]
        );
        $map = [];
        foreach ($links as $l) $map[(int)$l['slide_id']][] = (int)$l['question_id'];
        foreach ($rows as $r) {
            $slides[] = [
                'id'           => (int)$r['id'],
                'quiz_id'      => $quizId,
                'slide_no'     => (int)$r['slide_no'],
                'title'        => (string)$r['title'],
                'body'         => (string)$r['body'],
                'images'       => learnSlideImages($r['images']),
                'slide_image'  => learnValidImagePath($r['slide_image']),
                'question_ids' => $map[(int)$r['id']] ?? [],
            ];
        }
    }
    return $slides;
}

/**
 * Batasi soal menjadi maksimal $perSlide per slide (tugas mode Learn).
 * $random = true: pilih acak tiap pengerjaan (variasi antar-siswa); false: ambil urutan teratas.
 * Soal yang tidak tertaut ke slide mana pun tetap disertakan.
 */
function learnLimitPerSlide(array $questions, array $slides, int $perSlide, bool $random = true): array {
    $keep = [];
    $linked = [];
    foreach ($slides as $s) {
        $ids = array_values(array_map('intval', $s['question_ids']));
        foreach ($ids as $id) $linked[$id] = true;
        if ($random) shuffle($ids);
        foreach (array_slice($ids, 0, $perSlide) as $id) $keep[$id] = true;
    }
    return array_values(array_filter($questions, fn($q) => isset($keep[(int)$q['id']]) || !isset($linked[(int)$q['id']])));
}

/** Urutkan soal mengikuti urutan slide; soal tanpa slide ditaruh di akhir. */
function learnOrderQuestions(array $questions, array $slides): array {
    $rank = [];
    $n = 0;
    foreach ($slides as $s) foreach ($s['question_ids'] as $qid) $rank[$qid] = $n++;
    usort($questions, function ($a, $b) use ($rank) {
        $ra = $rank[(int)$a['id']] ?? PHP_INT_MAX;
        $rb = $rank[(int)$b['id']] ?? PHP_INT_MAX;
        return $ra <=> $rb ?: ((int)$a['order_num'] <=> (int)$b['order_num']);
    });
    return $questions;
}
