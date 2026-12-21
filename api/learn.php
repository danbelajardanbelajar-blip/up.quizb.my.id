<?php
// ============================================
// api/learn.php — Endpoint Mode Learn (pengajar & admin)
// learn.status | learn.list | learn.get | learn.create | learn.import | learn.render | learn.save_slides
// learn.generate | learn.draft_save | learn.draft_status | learn.draft_delete | learn.publish | learn.delete
// ============================================

require_once __DIR__ . '/../includes/learn.php';
require_once __DIR__ . '/../includes/pptx.php';

function _learnRun(callable $fn): void {
    try {
        $fn();
    } catch (LearnException $e) {
        $code = $e->getCode();
        jsonError($e->getMessage(), $code >= 400 && $code < 600 ? $code : 400);
    } catch (PptxException $e) {
        jsonError($e->getMessage(), 422);
    } catch (GeminiException $e) {
        jsonError($e->getMessage(), 502);
    } catch (SlideRenderException $e) {
        jsonError($e->getMessage(), 422);
    }
}

/** Validasi unggahan .pptx; mengembalikan [tmp_path, nama_asli]. */
function _learnUploadedPptx(): array {
    $f = $_FILES['file'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        throw new LearnException(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'Ukuran berkas melebihi batas server (maks. 40 MB).' : 'Pilih berkas PowerPoint (.pptx) untuk diunggah.', 422);
    }
    $name = (string)$f['name'];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'ppt') throw new LearnException('Format .ppt lama belum didukung. Buka di PowerPoint lalu Simpan Sebagai .pptx.', 422);
    if ($ext !== 'pptx') throw new LearnException('Hanya berkas .pptx yang didukung', 422);
    if ((int)$f['size'] > 40 * 1024 * 1024) throw new LearnException('Ukuran berkas maksimal 40 MB', 422);
    return [(string)$f['tmp_name'], $name];
}

/** Render gambar slide; kegagalan render tidak menggagalkan impor (slide tetap tampil sebagai teks). */
function _learnTryRender(int $materialId, string $path, array $parsed): array {
    if (!slideRenderAvailable()) return ['rendered' => 0, 'render_error' => 'Perender slide belum tersedia di server; slide ditampilkan sebagai teks.'];
    $hidden = [];
    foreach ($parsed as $s) $hidden[(int)$s['slide_no']] = !empty($s['hidden']);
    @set_time_limit(170);
    try {
        return ['rendered' => learnApplySlideRender($materialId, $path, $hidden, count($parsed)), 'render_error' => null];
    } catch (SlideRenderException $e) {
        return ['rendered' => 0, 'render_error' => $e->getMessage()];
    }
}

function _learnRequirePost(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
}

function learn_status(): void {
    requirePengajar();
    $cfg = geminiConfig();
    jsonSuccess(['ai_configured' => !empty($cfg['keys']), 'model' => $cfg['model'], 'max_per_slide' => LEARN_MAX_QUESTIONS_PER_SLIDE, 'render_available' => slideRenderAvailable()]);
}

function learn_list(): void {
    $user = requirePengajar();
    learnEnsureTables();
    $isAdmin = $user['role'] === 'admin';
    $rows = DB::all(
        "SELECT m.id, m.title, m.status, m.quiz_id, m.category_id, m.source_name, m.created_at, m.updated_at, m.published_at,
                c.name AS category_name, u.name AS owner_name,
                (SELECT COUNT(*) FROM learn_slides s WHERE s.material_id = m.id) AS slide_count,
                (SELECT COUNT(*) FROM learn_slides s WHERE s.material_id = m.id AND s.is_selected = 1) AS selected_count,
                (SELECT COUNT(*) FROM learn_question_drafts d WHERE d.material_id = m.id AND d.status = 'approved') AS approved_count,
                (SELECT COUNT(*) FROM learn_question_drafts d WHERE d.material_id = m.id AND d.status = 'pending') AS pending_count
         FROM learn_materials m
         LEFT JOIN categories c ON c.id = m.category_id
         LEFT JOIN users u ON u.id = m.created_by
         " . ($isAdmin ? '' : 'WHERE m.created_by = ?') . "
         ORDER BY m.updated_at DESC, m.id DESC LIMIT 200",
        $isAdmin ? [] : [$user['id']]
    );
    jsonSuccess($rows);
}

function learn_get(): void {
    $user = requirePengajar();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $m = learnMaterialFor($user, (int)($_GET['id'] ?? 0));
        jsonSuccess(learnMaterialPayload($m));
    });
}

/** Buat materi manual. Body: {title, category_id, slides:[{title, body}]} */
function learn_create(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $title = mb_substr(sanitizeString((string)($b['title'] ?? '')), 0, 200);
        $categoryId = (int)($b['category_id'] ?? 0) ?: null;
        if (mb_strlen($title) < 3) throw new LearnException('Judul materi minimal 3 karakter', 422);
        $slides = array_values(array_filter((array)($b['slides'] ?? []), fn($s) => is_array($s) && (trim((string)($s['title'] ?? '')) !== '' || trim((string)($s['body'] ?? '')) !== '')));
        if (!$slides) $slides = [['title' => $title, 'body' => '']];
        if (count($slides) > PPTX_MAX_SLIDES) throw new LearnException('Maksimal ' . PPTX_MAX_SLIDES . ' slide', 422);

        DB::execute('INSERT INTO learn_materials (title, category_id, created_by) VALUES (?, ?, ?)', [$title, $categoryId, $user['id']]);
        $mid = (int)DB::lastId();
        foreach ($slides as $i => $s) {
            DB::execute('INSERT INTO learn_slides (material_id, slide_no, title, body, images, is_selected, question_count) VALUES (?, ?, ?, ?, ?, 1, 2)',
                [$mid, $i + 1, mb_substr(sanitizeString((string)($s['title'] ?? '')), 0, 250), mb_substr(strip_tags((string)($s['body'] ?? '')), 0, 20000), '[]']);
        }
        jsonSuccess(learnMaterialPayload(learnMaterialFor($user, $mid)), 'Materi dibuat', 201);
    });
}

/** Impor PPTX (multipart: file, title?, category_id?) → materi baru + gambar slide asli. */
function learn_import(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        [$tmp, $name] = _learnUploadedPptx();
        $parsed = pptxExtractSlides($tmp);

        $title = mb_substr(sanitizeString((string)($_POST['title'] ?? '')), 0, 200);
        if (mb_strlen($title) < 3) $title = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 200);
        if (mb_strlen($title) < 3) $title = 'Materi ' . date('Y-m-d H:i');
        $categoryId = (int)($_POST['category_id'] ?? 0) ?: null;
        DB::execute('INSERT INTO learn_materials (title, category_id, created_by, source_name) VALUES (?, ?, ?, ?)',
            [$title, $categoryId, $user['id'], mb_substr(basename($name), 0, 255)]);
        $materialId = (int)DB::lastId();

        foreach ($parsed as $s) {
            $hasContent = $s['title'] !== '' || trim($s['body']) !== '' || $s['images'];
            $selected = $hasContent && empty($s['hidden']) ? 1 : 0;
            DB::execute('INSERT INTO learn_slides (material_id, slide_no, title, body, notes, images, source_slide_no, is_selected, question_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 2)',
                [$materialId, $s['slide_no'], $s['title'], $s['body'], $s['notes'], '[]', $s['slide_no'], $selected]);
            $slideId = (int)DB::lastId();
            $paths = learnStoreImages($materialId, $slideId, $s['images']);
            if ($paths) DB::execute('UPDATE learn_slides SET images = ? WHERE id = ?', [json_encode($paths), $slideId]);
        }
        $render = _learnTryRender($materialId, $tmp, $parsed);
        $payload = learnMaterialPayload(learnMaterialFor($user, $materialId));
        $payload['render'] = $render;
        $msg = count($parsed) . ' slide berhasil diimpor' . ($render['rendered'] ? ' (' . $render['rendered'] . ' gambar slide)' : '');
        jsonSuccess($payload, $msg, 201);
    });
}

/** Render ulang gambar slide dari berkas PPTX asal (multipart: material_id, file). */
function learn_render(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $m = learnMaterialFor($user, (int)($_POST['material_id'] ?? 0));
        if (!slideRenderAvailable()) throw new LearnException('Perender slide (LibreOffice) belum tersedia di server.', 503);
        [$tmp] = _learnUploadedPptx();
        $parsed = pptxExtractSlides($tmp);
        $linked = (int)(DB::one('SELECT COUNT(*) AS n FROM learn_slides WHERE material_id = ? AND source_slide_no IS NOT NULL', [(int)$m['id']])['n'] ?? 0);
        if (!$linked) throw new LearnException('Materi ini tidak berasal dari impor PPTX, jadi tidak ada slide yang bisa dirender.', 422);
        $maxNo = (int)(DB::one('SELECT MAX(source_slide_no) AS n FROM learn_slides WHERE material_id = ?', [(int)$m['id']])['n'] ?? 0);
        if ($maxNo > count($parsed)) throw new LearnException('Berkas ini hanya memiliki ' . count($parsed) . ' slide, sedangkan materi memerlukan slide sampai nomor ' . $maxNo . '. Unggah berkas PPTX asal yang sama.', 422);
        $hidden = [];
        foreach ($parsed as $s) $hidden[(int)$s['slide_no']] = !empty($s['hidden']);
        @set_time_limit(170);
        $n = learnApplySlideRender((int)$m['id'], $tmp, $hidden, count($parsed));
        DB::execute('UPDATE learn_materials SET updated_at = NOW() WHERE id = ?', [(int)$m['id']]);
        jsonSuccess(learnMaterialPayload(learnMaterialFor($user, (int)$m['id'])), $n . ' gambar slide diperbarui');
    });
}

/**
 * Simpan judul/kategori materi dan daftar slide sekaligus.
 * Body: {material_id, title?, category_id?, slides:[{id?, title, body, is_selected, question_count}]}
 * Slide tanpa id = slide manual baru; slide yang tidak dikirim akan dihapus.
 */
function learn_save_slides(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        $mid = (int)$m['id'];
        if (isset($b['title'])) {
            $title = mb_substr(sanitizeString((string)$b['title']), 0, 200);
            if (mb_strlen($title) < 3) throw new LearnException('Judul materi minimal 3 karakter', 422);
            DB::execute('UPDATE learn_materials SET title = ? WHERE id = ?', [$title, $mid]);
        }
        if (array_key_exists('category_id', $b)) {
            DB::execute('UPDATE learn_materials SET category_id = ? WHERE id = ?', [((int)$b['category_id']) ?: null, $mid]);
        }
        if (isset($b['slides']) && is_array($b['slides'])) {
            $existing = [];
            foreach (DB::all('SELECT id FROM learn_slides WHERE material_id = ?', [$mid]) as $r) $existing[(int)$r['id']] = true;
            $seen = [];
            $no = 0;
            foreach ($b['slides'] as $s) {
                if (!is_array($s)) continue;
                $no++;
                $title = mb_substr(sanitizeString((string)($s['title'] ?? '')), 0, 250);
                $body = mb_substr(strip_tags((string)($s['body'] ?? '')), 0, 20000);
                $sel = !empty($s['is_selected']) ? 1 : 0;
                $cnt = max(1, min(LEARN_MAX_QUESTIONS_PER_SLIDE, (int)($s['question_count'] ?? 2)));
                $id = (int)($s['id'] ?? 0);
                if ($id && isset($existing[$id])) {
                    DB::execute('UPDATE learn_slides SET slide_no = ?, title = ?, body = ?, is_selected = ?, question_count = ? WHERE id = ?',
                        [$no, $title, $body, $sel, $cnt, $id]);
                    $seen[$id] = true;
                } else {
                    DB::execute('INSERT INTO learn_slides (material_id, slide_no, title, body, images, is_selected, question_count) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$mid, $no, $title, $body, '[]', $sel, $cnt]);
                    $seen[(int)DB::lastId()] = true;
                }
            }
            foreach (array_keys($existing) as $id) {
                if (isset($seen[$id])) continue;
                // Draf yang sudah terbit dipertahankan barisnya agar publish berikutnya menghapus soalnya.
                DB::execute('DELETE FROM learn_question_drafts WHERE slide_id = ? AND question_id IS NULL', [$id]);
                DB::execute("UPDATE learn_question_drafts SET status = 'rejected' WHERE slide_id = ?", [$id]);
                DB::execute('DELETE FROM learn_slides WHERE id = ?', [$id]);
            }
        }
        DB::execute('UPDATE learn_materials SET updated_at = NOW() WHERE id = ?', [$mid]);
        jsonSuccess(learnMaterialPayload(learnMaterialFor($user, $mid)), 'Tersimpan');
    });
}

/** Generate soal HOTS untuk satu slide. Body: {material_id, slide_id, count} */
function learn_generate(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        if (!geminiConfigured()) throw new LearnException('Gemini API belum dikonfigurasi di server. Hubungi admin.', 503);
        @set_time_limit(180);
        $result = learnGenerateForSlide($m, (int)($b['slide_id'] ?? 0), (int)($b['count'] ?? 2));
        jsonSuccess($result, $result['generated'] . ' usulan soal dibuat');
    });
}

/** Simpan suntingan draf atau tambah soal manual. Body: {material_id, id?, slide_id, question_text, options[5], correct_index, explanation, status?} */
function learn_draft_save(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        $v = learnValidateDraftInput($b);
        $status = in_array($b['status'] ?? '', ['pending', 'approved', 'rejected'], true) ? $b['status'] : null;
        $id = (int)($b['id'] ?? 0);
        if ($id) {
            $d = DB::one('SELECT id FROM learn_question_drafts WHERE id = ? AND material_id = ?', [$id, (int)$m['id']]);
            if (!$d) throw new LearnException('Usulan soal tidak ditemukan', 404);
            DB::execute('UPDATE learn_question_drafts SET question_text = ?, options_json = ?, correct_index = ?, explanation = ?' . ($status ? ', status = ?' : '') . ' WHERE id = ?',
                array_merge([$v['question_text'], json_encode($v['options'], JSON_UNESCAPED_UNICODE), $v['correct_index'], $v['explanation']], $status ? [$status] : [], [$id]));
        } else {
            $slideId = (int)($b['slide_id'] ?? 0);
            if (!DB::one('SELECT id FROM learn_slides WHERE id = ? AND material_id = ?', [$slideId, (int)$m['id']])) throw new LearnException('Slide tidak ditemukan', 404);
            $order = (int)(DB::one('SELECT COALESCE(MAX(order_num), 0) AS m FROM learn_question_drafts WHERE slide_id = ?', [$slideId])['m'] ?? 0) + 1;
            DB::execute('INSERT INTO learn_question_drafts (material_id, slide_id, question_text, options_json, correct_index, explanation, status, order_num) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [(int)$m['id'], $slideId, $v['question_text'], json_encode($v['options'], JSON_UNESCAPED_UNICODE), $v['correct_index'], $v['explanation'], $status ?? 'approved', $order]);
            $id = (int)DB::lastId();
        }
        DB::execute('UPDATE learn_materials SET updated_at = NOW() WHERE id = ?', [(int)$m['id']]);
        jsonSuccess(learnDecodeDraft(DB::one('SELECT * FROM learn_question_drafts WHERE id = ?', [$id])), 'Soal tersimpan');
    });
}

/** Ubah status banyak draf. Body: {material_id, ids:[...], status} */
function learn_draft_status(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        $status = (string)($b['status'] ?? '');
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) throw new LearnException('Status tidak valid', 422);
        $ids = array_values(array_filter(array_map('intval', (array)($b['ids'] ?? []))));
        if (!$ids) throw new LearnException('Pilih minimal satu soal', 422);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $n = DB::execute("UPDATE learn_question_drafts SET status = ? WHERE material_id = ? AND id IN ($ph)", array_merge([$status, (int)$m['id']], $ids));
        DB::execute('UPDATE learn_materials SET updated_at = NOW() WHERE id = ?', [(int)$m['id']]);
        jsonSuccess(['updated' => $n]);
    });
}

function learn_draft_delete(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        $id = (int)($b['id'] ?? 0);
        $d = DB::one('SELECT id, question_id FROM learn_question_drafts WHERE id = ? AND material_id = ?', [$id, (int)$m['id']]);
        if (!$d) throw new LearnException('Usulan soal tidak ditemukan', 404);
        // Soal yang sudah terbit cukup ditandai ditolak; publish berikutnya menghapusnya dari kuis.
        if ($d['question_id']) DB::execute("UPDATE learn_question_drafts SET status = 'rejected' WHERE id = ?", [$id]);
        else DB::execute('DELETE FROM learn_question_drafts WHERE id = ?', [$id]);
        jsonSuccess(['deleted' => true]);
    });
}

/** Terbitkan. Body: {material_id, title?, category_id?, difficulty?, skip_pending?} */
function learn_publish(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        $quiz = learnPublish($m, [
            'title' => isset($b['title']) ? mb_substr(sanitizeString((string)$b['title']), 0, 200) : null,
            'category_id' => $b['category_id'] ?? null,
            'difficulty' => $b['difficulty'] ?? null,
            'skip_pending' => !empty($b['skip_pending']),
        ]);
        jsonSuccess(['quiz' => $quiz, 'material' => learnMaterialPayload(learnMaterialFor($user, (int)$m['id']))], 'Materi Learn diterbitkan');
    });
}

/** Hapus materi (kuis yang sudah terbit tetap ada; hanya tautan Learn yang hilang). */
function learn_delete(): void {
    $user = requirePengajar();
    _learnRequirePost();
    _learnRun(function () use ($user) {
        learnEnsureTables();
        $b = getBody();
        $m = learnMaterialFor($user, (int)($b['material_id'] ?? 0));
        $mid = (int)$m['id'];
        DB::execute('DELETE FROM learn_question_drafts WHERE material_id = ?', [$mid]);
        DB::execute('DELETE FROM learn_slides WHERE material_id = ?', [$mid]);
        DB::execute('DELETE FROM learn_materials WHERE id = ?', [$mid]);
        learnDeleteFiles($mid);
        jsonSuccess(['deleted' => true]);
    });
}
