<?php




// ============================================




// api/question.php — Question CRUD (Admin)




// ============================================









function question_list(): void {
    $user = requirePengajar();
    $quizId = (int)($_GET['quiz_id'] ?? 0);
    if ($quizId > 0 && $user['role'] !== 'admin') {
        $quiz = DB::one("SELECT created_by FROM quizzes WHERE id = ?", [$quizId]);
        if (!$quiz || (int)$quiz['created_by'] !== (int)$user['id']) jsonError('Akses ditolak', 403);
    }




    if (!$quizId) jsonError('Quiz ID diperlukan');









    $questions = DB::all(




        'SELECT id, question_text, type, points, order_num FROM questions WHERE quiz_id = ? ORDER BY order_num',




        [$quizId]




    );









    foreach ($questions as &$q) {




        $q['question_text'] = html_entity_decode($q['question_text'], ENT_QUOTES, 'UTF-8');




        $q['options'] = DB::all(




            'SELECT id, option_text, is_correct, order_num FROM options WHERE question_id = ? ORDER BY order_num',




            [$q['id']]




        );




        foreach ($q['options'] as &$o) {




            $o['option_text'] = html_entity_decode($o['option_text'], ENT_QUOTES, 'UTF-8');




            $o['is_correct']  = (bool)(int)$o['is_correct'];




        }




        unset($o);




    }




    unset($q);









    jsonSuccess($questions);




}














function question_list_all(): void {
    $user = requirePengajar();




    $page   = max(1, (int)($_GET['page']   ?? 1));




    $limit  = 20;




    $offset = ($page - 1) * $limit;




    $search = trim($_GET['search'] ?? '');




    $quizId = (int)($_GET['quiz_id'] ?? 0);









    $conds  = [];
    $params = [];
    if ($user['role'] !== 'admin') {
        $conds[]  = 'qz.created_by = ?';
        $params[] = (int)$user['id'];
    }









    if ($search !== '') {




        $conds[]  = 'q.question_text LIKE ?';




        $params[] = '%' . $search . '%';




    }




    if ($quizId > 0) {




        $conds[]  = 'q.quiz_id = ?';




        $params[] = $quizId;




    }









    $whereStr = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';









    $total = (int)(DB::one(




        "SELECT COUNT(*) AS cnt FROM questions q $whereStr",




        $params




    )['cnt'] ?? 0);









    $questions = DB::all(




        "SELECT q.id, q.question_text, q.type, q.points, q.explanation, q.quiz_id,




                qz.title AS quiz_title




         FROM questions q




         JOIN quizzes qz ON q.quiz_id = qz.id




         $whereStr




         ORDER BY qz.title, q.order_num




         LIMIT ? OFFSET ?",




        array_merge($params, [$limit, $offset])




    );









    foreach ($questions as &$q) {




        $q['question_text'] = html_entity_decode($q['question_text'], ENT_QUOTES, 'UTF-8');




        $q['explanation']   = html_entity_decode($q['explanation'] ?? '', ENT_QUOTES, 'UTF-8');




        $q['options'] = DB::all(




            'SELECT id, option_text, is_correct, order_num FROM options WHERE question_id = ? ORDER BY order_num',




            [$q['id']]




        );




        foreach ($q['options'] as &$o) {




            $o['option_text'] = html_entity_decode($o['option_text'], ENT_QUOTES, 'UTF-8');




            $o['is_correct']  = (bool)(int)$o['is_correct'];




        }




        unset($o);




    }




    unset($q);









    jsonSuccess(['questions' => $questions, 'total' => $total, 'page' => $page, 'limit' => $limit]);




}









function question_create(): void {
    $user = requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body = getBody();
    $quizId = (int)($body['quiz_id'] ?? 0);
    if ($user['role'] !== 'admin') {
        $quiz = DB::one("SELECT created_by FROM quizzes WHERE id = ?", [$quizId]);
        if (!$quiz || (int)$quiz['created_by'] !== (int)$user['id']) jsonError('Akses ditolak', 403);
    }









    $quizId = (int)($body['quiz_id'] ?? 0);




    $text   = sanitizeString($body['question_text'] ?? '');




    $type   = in_array($body['type'] ?? '', ['multiple','true_false']) ? $body['type'] : 'multiple';




    $points = max(1, min(100, (int)($body['points'] ?? 10)));




    $order  = (int)($body['order_num'] ?? 0);




    $expl   = sanitizeString($body['explanation'] ?? '');




    $options = $body['options'] ?? [];









    if (!$quizId || !$text) jsonError('Quiz ID dan teks soal wajib diisi');




    if (empty($options)) jsonError('Minimal satu pilihan jawaban diperlukan');









    DB::execute(




        'INSERT INTO questions (quiz_id, question_text, type, points, order_num, explanation) VALUES (?,?,?,?,?,?)',




        [$quizId, $text, $type, $points, $order, $expl]




    );




    $qId = (int)DB::lastId();
    recordEventIp('question', $qId);









    foreach ($options as $i => $opt) {




        $optText   = sanitizeString($opt['option_text'] ?? '');




        $isCorrect = (int)(bool)($opt['is_correct'] ?? false);




        if ($optText) {




            DB::execute(




                'INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?,?,?,?)',




                [$qId, $optText, $isCorrect, $i + 1]




            );




        }




    }









    // Update quiz question count




    DB::execute(




        'UPDATE quizzes SET total_questions = (SELECT COUNT(*) FROM questions WHERE quiz_id = ?) WHERE id = ?',




        [$quizId, $quizId]




    );









    // — Broadcast notifikasi ke semua user aktif kecuali admin yang menambahkan




    $adminUser = getCurrentUser();




    broadcastNewQuestion($quizId, (int)($adminUser['id'] ?? 0));









    jsonSuccess(['id' => $qId], 'Soal berhasil ditambahkan');




}









function question_update(): void {




    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);




    $user = requirePengajar();




    $body = getBody();









    $id     = (int)($body['id'] ?? 0);
    if ($user['role'] !== 'admin') {
        $qOwner = DB::one("SELECT q.created_by FROM questions qs JOIN quizzes q ON qs.quiz_id = q.id WHERE qs.id = ?", [$id]);
        if (!$qOwner || (int)$qOwner['created_by'] !== (int)$user['id']) jsonError('Akses ditolak', 403);
    }




    $text   = sanitizeString($body['question_text'] ?? '');




    $type   = in_array($body['type'] ?? '', ['multiple','true_false']) ? $body['type'] : 'multiple';




    $points = max(1, min(100, (int)($body['points'] ?? 10)));




    $order  = (int)($body['order_num'] ?? 0);




    $expl   = sanitizeString($body['explanation'] ?? '');




    $options = $body['options'] ?? [];









    if (!$id || !$text) jsonError('ID dan teks soal wajib diisi');









    DB::execute(




        'UPDATE questions SET question_text=?, type=?, points=?, order_num=?, explanation=? WHERE id=?',




        [$text, $type, $points, $order, $expl, $id]




    );









    // Delete & re-insert options




    DB::execute('DELETE FROM options WHERE question_id = ?', [$id]);




    foreach ($options as $i => $opt) {




        $optText   = sanitizeString($opt['option_text'] ?? '');




        $isCorrect = (int)(bool)($opt['is_correct'] ?? false);




        if ($optText) {




            DB::execute(




                'INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?,?,?,?)',




                [$id, $optText, $isCorrect, $i + 1]




            );




        }




    }









    jsonSuccess(null, 'Soal berhasil diperbarui');




}









function question_delete(): void {




    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);




    $user = requirePengajar();




    $body = getBody();




    $id   = (int)($body['id'] ?? 0);




    if (!$id) jsonError('ID diperlukan');









    $q = DB::one('SELECT quiz_id FROM questions WHERE id = ?', [$id]);




    if (!$q) jsonError('Soal tidak ditemukan', 404);
    if ($user['role'] !== 'admin') {
        $quizOwner = DB::one("SELECT created_by FROM quizzes WHERE id = ?", [$q['quiz_id']]);
        if (!$quizOwner || (int)$quizOwner['created_by'] !== (int)$user['id']) jsonError('Akses ditolak', 403);
    }









    DB::execute('DELETE FROM attempt_answers WHERE question_id = ?', [$id]);
    DB::execute('DELETE FROM options WHERE question_id = ?', [$id]);
    DB::execute('DELETE FROM questions WHERE id = ?', [$id]);




    DB::execute(




        'UPDATE quizzes SET total_questions = (SELECT COUNT(*) FROM questions WHERE quiz_id = ?) WHERE id = ?',




        [$q['quiz_id'], $q['quiz_id']]




    );









    jsonSuccess(null, 'Soal berhasil dihapus');




}














// ============================================




// HELPERS — DOCX / XLSX PARSER




// ============================================









function _findExecutable(string $name): ?string {




    if (!function_exists('shell_exec')) return null;




    $cmd = PHP_OS_FAMILY === 'Windows' ? 'where ' . escapeshellarg($name) : 'command -v ' . escapeshellarg($name);




    $output = shell_exec($cmd . ' 2>NUL');




    if (!$output) return null;




    $path = trim(explode("\n", $output)[0]);




    return $path !== '' ? $path : null;




}









function _runShell(string $cmd): string {




    if (!function_exists('shell_exec')) return '';




    $output = shell_exec($cmd . ' 2>&1');




    return $output === null ? '' : trim($output);




}









function _extractTextFromDoc(string $path): string {




    $path = realpath($path);




    if (!$path) return '';









    $antiword = _findExecutable('antiword');




    if ($antiword) {




        return _runShell(escapeshellarg($antiword) . ' -m UTF-8.txt ' . escapeshellarg($path));




    }









    $catdoc = _findExecutable('catdoc');




    if ($catdoc) {




        return _runShell(escapeshellarg($catdoc) . ' ' . escapeshellarg($path));




    }









    $soffice = _findExecutable('soffice') ?: _findExecutable('libreoffice');




    if ($soffice) {




        $outDir   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'quizb_doc_' . bin2hex(random_bytes(6));
        @mkdir($outDir, 0700, true);
        $profileUri = 'file://' . str_replace('\\', '/', $outDir) . '/profile';
        $basename = pathinfo($path, PATHINFO_FILENAME);
        $txtPath  = $outDir . DIRECTORY_SEPARATOR . $basename . '.txt';
        _runShell(
            escapeshellarg($soffice)
            . ' -env:UserInstallation=' . escapeshellarg($profileUri)
            . ' --headless --convert-to txt:Text --outdir ' . escapeshellarg($outDir)
            . ' ' . escapeshellarg($path)
        );
        $text = '';
        if (file_exists($txtPath)) {
            $text = file_get_contents($txtPath) ?: '';
        }
        // Bersihkan direktori temp
        if (is_dir($outDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($outDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($outDir);
        }
        if ($text !== '') {
            return $text;




        }




    }









    return '';




}









function _extractTextFromPdf(string $path): string {




    $path = realpath($path);




    if (!$path) return '';









    $pdftotext = _findExecutable('pdftotext');




    if ($pdftotext) {




        return _runShell(escapeshellarg($pdftotext) . ' -layout ' . escapeshellarg($path) . ' -');




    }









    $tesseract = _findExecutable('tesseract');




    if ($tesseract) {




        $output = _runShell(escapeshellarg($tesseract) . ' ' . escapeshellarg($path) . ' stdout -l eng');




        if ($output !== '') return $output;




        return _runShell(escapeshellarg($tesseract) . ' ' . escapeshellarg($path) . ' stdout');




    }









    return '';




}









function _applyAnswerHint(array &$question, string $hint): void {




    $hint = strtoupper(trim($hint));




    if ($hint === '') return;




    $hint = $hint[0];




    $mapping = ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 3, 'E' => 4, '1' => 0, '2' => 1, '3' => 2, '4' => 3, '5' => 4];




    if (!isset($mapping[$hint]) || !isset($question['options'][$mapping[$hint]])) return;




    foreach ($question['options'] as &$opt) {




        $opt['is_correct'] = 0;




    }




    $question['options'][$mapping[$hint]]['is_correct'] = 1;




    unset($opt);



}











/**



 * Parser utama — bekerja dengan teks multi-baris.



 */



function _parseTextQuestions(string $text): array {



    $rawLines = [];



    foreach (preg_split('/\r\n|\r|\n/', trim($text)) as $line) {



        $trimmed = trim(preg_replace('/\s+/', ' ', $line));



        if ($trimmed !== '') {



            $rawLines[] = $trimmed;



        }



    }



    if (count($rawLines) < 6) {



        return _parseTextQuestionsLineByLine($text);



    }



    return _parseParagraphArray($rawLines);



}







/**



 * Core parser — terima array paragraf.



 *



 * STRATEGI 1 (primer):



 *   Baris dimulai "أ. " (alef + titik + spasi) = opsi pertama.



 *   Baris sebelumnya = teks soal.



 *   Kumpulkan opsi berikutnya (ب. ت. ث. ج.) atau (B. C. D. E.)



 *



 * STRATEGI 2 (fallback soal tanpa label):



 *   Setelah baris yang berakhir .... / ? / ؟,



 *   ambil 3-5 baris pendek berikutnya sebagai opsi tanpa label.



 */



function _parseParagraphArray(array $lines): array {
    $total = count($lines);

    /*
     * Pemetaan huruf Arab ke indeks opsi (0=A, 1=B, 2=C, 3=D, 4=E):
     *   أ (U+0623) / ا (U+0627) → A
     *   ب (U+0628)              → B
     *   ت (U+062A)              → C
     *   ث (U+062B)              → D
     *   ج (U+062C)              → E   ← setelah ini, soal baru dimulai
     */
    $ARAB = ["\u{0623}"=>0,"\u{0627}"=>0,"\u{0628}"=>1,"\u{062A}"=>2,"\u{062B}"=>3,"\u{062C}"=>4];

    // Kembalikan indeks opsi Arab (0-4) atau -1
    $arabIdx = static function (string $l) use ($ARAB): int {
        if (!preg_match('/^([\x{0600}-\x{06FF}])\.\s/u', $l, $m)) return -1;
        return $ARAB[$m[1]] ?? -1;
    };

    // Strip label Arab dari baris opsi
    $stripArab = static function (string $l): string {
        return trim(preg_replace('/^[\x{0600}-\x{06FF}]\.\s*/u', '', $l));
    };

    // Apakah baris ini penanda akhir soal (berakhir .... / ? / ؟ / !)
    $isQEnd = static function (string $l): bool {
        return (bool) preg_match('/[.…]{2,}\s*$|[\x{061F}?!]\s*$/u', $l);
    };

    $makeOpt = static function (string $text, int $idx): array {
        $correct = 0;
        if (preg_match('/\*|\b(?:benar|correct)\b/iu', $text)) {
            $correct = 1;
            $text    = trim(preg_replace('/\*|\b(?:benar|correct)\b/iu', '', $text));
        }
        return ['option_text'=>$text,'is_correct'=>$correct,'label'=>chr(65+$idx)];
    };

    /* ──────────────────────────────────────────────────────────
     * PASS 1: Blok opsi berlabel Arab (أ. ب. ت. ث. ج.)
     * FIX: Allow 2-5 options (not just 5)
     * ────────────────────────────────────────────────────────── */
    $pass1 = [];
    $used  = [];

    for ($i = 0; $i < $total; $i++) {
        // Mulai jika baris ini adalah أ. (indeks 0)
        if ($arabIdx($lines[$i]) !== 0) continue;

        // Kumpulkan opsi berurutan: 0,1,2,3,4
        $opts   = [];
        $k      = $i;
        $expect = 0;
        while ($k < $total && $expect <= 4) {
            $idx = $arabIdx($lines[$k]);
            if ($idx !== $expect) break;
            $text = $stripArab($lines[$k]);
            if ($text !== '') $opts[] = $makeOpt($text, $idx);
            $expect++;
            $k++;
        }
        // FIX: Allow 2-5 options instead of enforcing exactly 5
        // Original: if (count($opts) < 2) continue;
        if (count($opts) < 2) continue;  // Minimum 2 options

        // Kumpulkan teks soal dari baris sebelum أ. (max 5 ke belakang)
        $qParts = [];
        for ($j = $i - 1; $j >= max(0, $i - 5); $j--) {
            if (isset($used[$j])) break;
            if ($arabIdx($lines[$j]) >= 0) break; // baris opsi lain
            array_unshift($qParts, $lines[$j]);
        }
        if (empty($qParts)) continue;

        $startIdx = $i - count($qParts);
        $endIdx   = $k - 1;
        $pass1[]  = [
            'question_text' => implode(' ', $qParts),
            'explanation'   => '',
            'options'       => $opts,
            '_s'            => $startIdx,
            '_e'            => $endIdx,
        ];
        for ($r = $startIdx; $r <= $endIdx; $r++) $used[$r] = true;
        $i = $endIdx;
    }

    /* ──────────────────────────────────────────────────────────
     * PASS 2: Soal tanpa label Arab
     * FIX: Use mb_strlen for UTF-8 character count
     * FIX: Better multi-line context collection
     * ────────────────────────────────────────────────────────── */
    $pass2 = [];
    $i = 0;
    while ($i < $total) {
        if (isset($used[$i])) { $i++; continue; }
        $line = $lines[$i];
        if (!$isQEnd($line)) { $i++; continue; }

        // Kumpulkan kandidat opsi
        $cands = [];
        for ($k = $i + 1; $k < $total && count($cands) < 5; $k++) {
            if (isset($used[$k])) break;
            $nl = $lines[$k];
            if ($isQEnd($nl)) break;                              // soal baru
            if ($arabIdx($nl) >= 0) break;                        // label Arab → blok S1
            
            // FIX: Use mb_strlen to count UTF-8 characters, not bytes
            // Original: if (strlen($nl) > 120) break;
            // Arabic: 2-4 bytes per char, so 40 chars ≈ 120 bytes
            // This was rejecting valid 40-char Arabic options!
            if (mb_strlen($nl, 'UTF-8') > 40) break;              // terlalu panjang = wacana
            
            $cands[] = $nl;
        }
        // FIX: Allow 2-5 options (not just 3-5)
        if (count($cands) < 2) { $i++; continue; }

        $opts = array_map(fn($c,$idx)=>$makeOpt($c,$idx), $cands, array_keys($cands));

        // FIX: Improve context collection - don't stop at first ?
        // Collect more context lines for multi-line questions
        $ctx = [];
        $maxCtx = 5;  // Increased from 3 to support longer questions
        for ($j = $i - 1; $j >= max(0, $i - $maxCtx) && !isset($used[$j]); $j--) {
            $ctxLine = $lines[$j];
            // Stop at question boundary or used line, but allow up to 5 lines
            if ($arabIdx($ctxLine) >= 0) break;  // Stop at Arabic marker
            // FIX: Don't stop at intermediate ? - only at start of question
            if ($j < $i - 1 && $isQEnd($ctxLine)) break;  // Stop at previous question end
            array_unshift($ctx, $ctxLine);
        }
        
        $questionText = !empty($ctx)
            ? implode(' ', $ctx) . ' ' . $line
            : $line;

        $endIdx = $i + count($cands);
        $pass2[] = [
            'question_text' => $questionText,
            'explanation'   => '',
            'options'       => $opts,
            '_s'            => $i,
            '_e'            => $endIdx,
        ];
        for ($r = $i; $r <= $endIdx; $r++) $used[$r] = true;
        $i = $endIdx + 1;
    }

    // Gabung dan urutkan
    $all = array_merge($pass1, $pass2);
    usort($all, fn($a,$b) => $a['_s'] <=> $b['_s']);

    $result = array_map(function($q){ unset($q['_s'],$q['_e']); return $q; }, $all);

    /* ──────────────────────────────────────────────────────────
     * FIX #3 CRITICAL: Hybrid fallback for missed questions
     * 
     * Original logic: Only fallback if count($result) < 3
     * Problem: If 42 questions found, remaining 8 are abandoned
     * 
     * New logic: Try fallback on unused paragraphs to catch stragglers
     * ────────────────────────────────────────────────────────── */
    
    // Collect unused paragraphs
    $unusedLines = [];
    for ($i = 0; $i < $total; $i++) {
        if (!isset($used[$i]) && $lines[$i] !== '') {
            $unusedLines[] = $lines[$i];
        }
    }
    
    // If significant questions found but some unused, try fallback on unused
    if (count($result) >= 3 && count($unusedLines) >= 3) {
        $fallbackQuestions = _parseTextQuestionsLineByLine(implode("\n", $unusedLines));
        $result = array_merge($result, $fallbackQuestions);
    } else if (count($result) < 3) {
        // Original: full fallback if too few found
        return _parseTextQuestionsLineByLine(implode("\n", $lines));
    }
    
    return _fixCorrect($result);
}


function _parseTextQuestionsLineByLine(string $text): array {
    $lines = preg_split('/\r\n|\r|\n/', trim($text));
    $questions = [];
    $cur = null;
    $inOptions = false;

    foreach ($lines as $line) {
        $line = trim(preg_replace('/\s+/', ' ', $line));

        if ($line === '') {
            if ($cur && $inOptions) {
                $inOptions = false;
            }
            continue;
        }

        // Check for numbered question
        if (preg_match('/^(?:No\.?\s*)?(\d+)[\).\s:-]+(.+)$/i', $line, $m)) {
            if ($cur && !empty($cur['options'])) {
                $questions[] = $cur;
            }
            $cur = ['question_text' => trim($m[2]), 'explanation' => '', 'options' => []];
            $inOptions = false;
            continue;
        }

        // Check for question ending with punctuation
        if ((!$cur || !$inOptions) && (strpos($line, '....') !== false || strpos($line, '...') !== false || str_ends_with($line, '?') || str_ends_with($line, ':') || str_ends_with($line, '؟'))) {
            if ($cur && !empty($cur['options'])) {
                $questions[] = $cur;
            }
            $cur = ['question_text' => $line, 'explanation' => '', 'options' => []];
            $inOptions = true;
            continue;
        }

        // Check for options with letter prefix
        if ($cur && preg_match('/^([A-Ea-e])[\).\s:-]+(.+)$/', $line, $m)) {
            $opt = trim($m[2]);
            $correct = false;
            if (preg_match('/\*|\[?\(?(benar|correct)\)?\]?/i', $opt)) {
                $correct = true;
                $opt = trim(preg_replace('/\*|\[?\(?(benar|correct)\)?\]?/i', '', $opt));
            }
            $cur['options'][] = [
                'option_text' => $opt,
                'is_correct'  => $correct ? 1 : 0,
                'label'       => strtoupper($m[1]),
            ];
            $inOptions = true;
            continue;
        }

        // Options without letter in options-mode
        if ($cur && $inOptions && !preg_match('/^(?:Jawaban|Kunci|Answer|Key|Penjelasan|Pembahasan|Explanation)[\s:-]+/i', $line)) {
            $opt = $line;
            $correct = false;
            if (preg_match('/\*|\[?\(?(benar|correct)\)?\]?/i', $opt)) {
                $correct = true;
                $opt = trim(preg_replace('/\*|\[?\(?(benar|correct)\)?\]?/i', '', $opt));
            }

            // FIX: Use mb_strlen for UTF-8, increase length, and add max options limit
            if (count($cur['options']) >= 5) {
                $inOptions = false; // Stop absorbing after 5 options
            } elseif (mb_strlen($opt, 'UTF-8') < 150) {  // Reasonable option length
                $cur['options'][] = [
                    'option_text' => $opt,
                    'is_correct'  => $correct ? 1 : 0,
                    'label'       => chr(65 + count($cur['options'])),
                ];
                continue;
            }
        }

        // Append to question text if in options mode
        if ($cur && !$inOptions) {
            $cur['question_text'] .= ' ' . $line;
        }
    }

    // Add last question
    if ($cur && !empty($cur['options'])) {
        $questions[] = $cur;
    }

    return _fixCorrect($questions);
}





function _parseDocx(string $path): array {




    if (!class_exists('ZipArchive')) return [];




    $zip = new ZipArchive();




    if ($zip->open($path) !== true) return [];




    $xml = $zip->getFromName('word/document.xml');




    $zip->close();




    if (!$xml) return [];









    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);




    $doc->registerXPathNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');









    $paragraphs = [];




    foreach ($doc->xpath('//w:p') as $p) {
        $text = '';
        $isHighlighted = false;
        foreach ($p->xpath('.//w:r') as $r) {
            $t = '';
            foreach ($r->xpath('.//w:t') as $tx) {
                $t .= (string)$tx;
            }
            if ($t !== '') {
                if (!empty($r->xpath('.//w:highlight[@w:val="yellow"]') ?: $r->xpath('.//w:highlight[@w:val="green"]'))) {
                    $isHighlighted = true;
                }
                $text .= $t;
            }
        }
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text !== '') {
            if ($isHighlighted) {
                $text .= ' *';
            }
            $paragraphs[] = $text;
        }
    }









    // Gunakan _parseParagraphArray langsung (lebih akurat dari join ke string)




    $questions = _parseParagraphArray($paragraphs);




    if (!empty($questions)) return $questions;









    // Fallback: join ke string dan parse




    return _parseTextQuestionsLineByLine(implode("\n", $paragraphs));




}









function _parseDoc(string $path): array {




    $text = _extractTextFromDoc($path);




    if (!$text) return [];




    return _parseTextQuestions($text);




}









function _parsePdf(string $path): array {




    $text = _extractTextFromPdf($path);




    if (!$text) return [];




    return _parseTextQuestions($text);




}









function _parseXlsx(string $path): array {
    if (!class_exists('ZipArchive')) {
        return _parseCsv($path);
    }

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        // Fallback: bukan ZIP/XLSX valid, coba parse sebagai CSV jika file berupa plain text
        return _parseCsv($path);
    }

    // 1. Shared Strings (case-insensitive lookup)
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if (!$ssXml) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strcasecmp($name, 'xl/sharedStrings.xml') === 0) {
                $ssXml = $zip->getFromName($name);
                break;
            }
        }
    }

    $ss = [];
    if ($ssXml) {
        $ssObj = simplexml_load_string($ssXml, 'SimpleXMLElement', LIBXML_NONET);
        if ($ssObj && isset($ssObj->si)) {
            foreach ($ssObj->si as $si) {
                $text = '';
                if (isset($si->t)) {
                    $text = (string)$si->t;
                } elseif (isset($si->r)) {
                    foreach ($si->r as $r) if (isset($r->t)) $text .= (string)$r->t;
                }
                $ss[] = $text;
            }
        }
    }

    // 2. Kumpulkan semua candidate worksheet di xl/worksheets/
    $candidateSheets = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (preg_match('#^xl/worksheets/.*\.xml$#i', $name)) {
            $candidateSheets[] = $name;
        }
    }

    // Urutkan candidate: sheet1.xml diprioritaskan pertama
    usort($candidateSheets, function($a, $b) {
        if (stripos($a, 'sheet1.xml') !== false) return -1;
        if (stripos($b, 'sheet1.xml') !== false) return 1;
        return strnatcasecmp($a, $b);
    });

    $questions = [];

    $extractKey = function($val) {
        $val = strtoupper(trim($val ?? ''));
        if (in_array($val, ['A', 'B', 'C', 'D', 'E'])) return $val;
        if (preg_match('/^(?:KUNCI\s*:\s*|JAWABAN\s*:\s*|PILIHAN\s+)?([A-E])(?:\.|\b)/i', $val, $km)) {
            return strtoupper($km[1]);
        }
        return null;
    };

    foreach ($candidateSheets as $sheetPath) {
        $wsXml = $zip->getFromName($sheetPath);
        if (!$wsXml) continue;

        $ws = simplexml_load_string($wsXml, 'SimpleXMLElement', LIBXML_NONET);
        if (!$ws || !isset($ws->sheetData->row)) continue;

        $rows = [];
        foreach ($ws->sheetData->row as $row) {
            $rowArr = [];
            foreach ($row->c as $c) {
                preg_match('/([A-Z]+)/', strtoupper((string)$c['r']), $m);
                $colStr = $m[1] ?? 'A';
                $colIdx = 0;
                for ($k = 0; $k < strlen($colStr); $k++) {
                    $colIdx = $colIdx * 26 + (ord($colStr[$k]) - 64);
                }
                $colIdx--;

                $type = (string)($c['t'] ?? '');
                $val  = '';
                if ($type === 's') {
                    // Shared string index
                    $val = $ss[(int)$c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    // Inline string (Google Sheets, OpenPyXL, LibreOffice)
                    if (isset($c->is->t)) {
                        $val = (string)$c->is->t;
                    } elseif (isset($c->is->r)) {
                        foreach ($c->is->r as $r) if (isset($r->t)) $val .= (string)$r->t;
                    }
                } else {
                    $val = (string)($c->v ?? '');
                }
                $rowArr[$colIdx] = $val;
            }
            if (!empty($rowArr)) $rows[] = $rowArr;
        }

        if (empty($rows)) continue;

        $start = 0;
        $cell0 = strtolower(trim($rows[0][0] ?? ''));
        if (in_array($cell0, ['soal', 'pertanyaan', 'question', 'no', 'nomor', '']) || preg_match('/^(soal|pertanyaan|question|no|nomor)/i', $cell0)) {
            $start = 1;
        }

        $letters = ['A', 'B', 'C', 'D', 'E'];
        for ($i = $start; $i < count($rows); $i++) {
            $r = $rows[$i];
            $q = trim($r[0] ?? '');
            if (!$q) continue;

            $kunci7 = $extractKey($r[6] ?? '');
            $kunci6 = $extractKey($r[5] ?? '');

            if ($kunci7) {
                $correct = $kunci7;
                $expl    = trim($r[7] ?? '');
            } else {
                $correct = $kunci6 ?: 'A';
                $expl    = trim($r[6] ?? '');
            }

            $opts = [];
            for ($j = 1; $j <= 5; $j++) {
                $ot = trim($r[$j] ?? '');
                if ($ot !== '') {
                    $opts[] = [
                        'option_text' => $ot,
                        'is_correct'  => ($correct === $letters[$j-1]) ? 1 : 0
                    ];
                }
            }

            if (!empty($opts)) {
                $questions[] = [
                    'question_text' => $q,
                    'explanation'   => $expl,
                    'options'       => $opts
                ];
            }
        }

        if (!empty($questions)) break;
    }

    $zip->close();

    if (empty($questions)) {
        return _parseCsv($path);
    }

    return _fixCorrect($questions);
}









function _fixCorrect(array $questions): array {




    foreach ($questions as &$q) {




        $has = false;




        foreach ($q['options'] as $o) {




            if ((int)$o['is_correct']) { $has = true; break; }




        }




        // Tandai apakah kunci jawaban terdeteksi dari file




        $q['has_key'] = $has;




        // TIDAK auto-assign opsi pertama — biarkan user memilih lewat UI jika belum ada kunci




    }




    unset($q);




    return $questions;




}









function _parseCsv(string $path): array {




    // Deteksi encoding: coba baca sebagai UTF-8, fallback strip BOM




    $handle = fopen($path, 'r');




    if (!$handle) return [];









    // Strip UTF-8 BOM jika ada




    $bom = fread($handle, 3);




    if ($bom !== "\xEF\xBB\xBF") rewind($handle);









    $rows = [];




    while (($row = fgetcsv($handle, 0, ',')) !== false) {




        // Coba separator koma dulu, nanti fallback ke titik koma




        $rows[] = $row;




    }




    fclose($handle);









    // Jika semua baris hanya 1 kolom, kemungkinan separator titik koma




    $allSingle = !empty($rows) && count(array_filter($rows, fn($r) => count($r) > 1)) === 0;




    if ($allSingle) {




        $handle = fopen($path, 'r');




        $bom    = fread($handle, 3);




        if ($bom !== "\xEF\xBB\xBF") rewind($handle);




        $rows = [];




        while (($row = fgetcsv($handle, 0, ';')) !== false) {




            $rows[] = $row;




        }




        fclose($handle);




    }









    if (empty($rows)) return [];









    // Lewati header jika baris pertama berisi kata seperti "soal", "question", dll.




    $start = 0;




    $cell0 = strtolower(trim($rows[0][0] ?? ''));




    if (in_array($cell0, ['soal', 'pertanyaan', 'question', 'no', 'nomor', ''])) $start = 1;









    $questions = [];




    $letters   = ['A', 'B', 'C', 'D', 'E'];




    for ($i = $start; $i < count($rows); $i++) {




        $r = $rows[$i];




        $q = trim($r[0] ?? '');




        if (!$q) continue;









        $extractKey = function($val) {
            $val = strtoupper(trim($val ?? ''));
            if (in_array($val, ['A', 'B', 'C', 'D', 'E'])) return $val;
            if (preg_match('/^(?:KUNCI\s*:\s*|JAWABAN\s*:\s*|PILIHAN\s+)?([A-E])(?:\.|\b)/i', $val, $km)) {
                return strtoupper($km[1]);
            }
            return null;
        };

        $kunci7 = $extractKey($r[6] ?? '');
        $kunci6 = $extractKey($r[5] ?? '');

        if ($kunci7) {
            $correct = $kunci7;
            $expl    = trim($r[7] ?? '');
        } else {
            $correct = $kunci6 ?: 'A';
            $expl    = trim($r[6] ?? '');
        }

        $opts    = [];
        for ($j = 1; $j <= 5; $j++) {




            $ot = trim($r[$j] ?? '');




            if ($ot !== '') {




                $opts[] = ['option_text' => $ot, 'is_correct' => ($correct === $letters[$j - 1]) ? 1 : 0];




            }




        }




        if (!empty($opts)) {




            $questions[] = ['question_text' => $q, 'explanation' => $expl, 'options' => $opts];




        }




    }




    return _fixCorrect($questions);




}









function _quizbPdo(): PDO {




    return new PDO(




        'mysql:host=' . DB_HOST . ';dbname=quic1934_quizb;charset=utf8mb4',




        DB_USER, DB_PASS,




        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]




    );




}









// ============================================




// question_import_file_parse




// ============================================









function question_import_file_parse(): void {




    requirePengajar();




    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);




    if (empty($_FILES['file'])) jsonError('File diperlukan');









    $f   = $_FILES['file'];




    if ($f['error'] !== UPLOAD_ERR_OK) jsonError('Upload gagal (kode: ' . $f['error'] . ')');




    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));









    if ($ext === 'docx') {




        $questions = _parseDocx($f['tmp_name']);




    } elseif ($ext === 'doc') {




        $questions = _parseDoc($f['tmp_name']);




    } elseif (in_array($ext, ['xlsx', 'xls'])) {
        $questions = _parseXlsx($f['tmp_name']);
        if (empty($questions)) {
            $questions = _parseCsv($f['tmp_name']);
        }
    } elseif ($ext === 'csv') {
        $questions = _parseCsv($f['tmp_name']);
        if (empty($questions)) {
            $questions = _parseXlsx($f['tmp_name']);
        }




    } elseif ($ext === 'pdf') {




        $questions = _parsePdf($f['tmp_name']);




    } else {




        jsonError('Format tidak didukung. Gunakan .doc, .docx, .xlsx, .xls, .csv, atau .pdf');




    }









    if (empty($questions)) jsonError('Tidak ada soal yang dapat diparsing. Periksa format file.');




    jsonSuccess(['questions' => $questions, 'count' => count($questions)]);




}









// ============================================




// question_import_save




// ============================================









function question_import_save(): void {




    $user = requirePengajar();




    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);




    $body      = getBody();




    $quizId    = (int)($body['quiz_id'] ?? 0);




    $questions = $body['questions'] ?? [];




    if (!$quizId) jsonError('Quiz ID diperlukan');




    if (empty($questions)) jsonError('Tidak ada soal');
    if ($user['role'] !== 'admin') {
        $quiz = DB::one("SELECT created_by FROM quizzes WHERE id = ?", [$quizId]);
        if (!$quiz || (int)$quiz['created_by'] !== (int)$user['id']) jsonError('Akses ditolak', 403);
    }









    $maxOrder = (int)(DB::one(




        'SELECT COALESCE(MAX(order_num), 0) AS m FROM questions WHERE quiz_id = ?', [$quizId]




    )['m'] ?? 0);









    $imported = 0;




    foreach ($questions as $q) {




        $text = sanitizeString($q['question_text'] ?? '');




        $expl = sanitizeString($q['explanation']   ?? '');




        $opts = $q['options'] ?? [];




        if (!$text || empty($opts)) continue;




        $maxOrder++;




        DB::execute(




            'INSERT INTO questions (quiz_id, question_text, type, points, order_num, explanation) VALUES (?,?,?,?,?,?)',




            [$quizId, $text, 'multiple', 10, $maxOrder, $expl]




        );




        $qid = (int)DB::lastId();
        recordEventIp('question', $qid);




        foreach ($opts as $i => $o) {




            $ot = sanitizeString($o['option_text'] ?? '');




            $ic = (int)(bool)($o['is_correct'] ?? false);




            if ($ot) DB::execute(




                'INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?,?,?,?)',




                [$qid, $ot, $ic, $i + 1]




            );




        }




        $imported++;




    }




    DB::execute(




        'UPDATE quizzes SET total_questions = (SELECT COUNT(*) FROM questions WHERE quiz_id = ?) WHERE id = ?',




        [$quizId, $quizId]




    );









    // — Broadcast notifikasi soal baru (hanya jika ada yang berhasil diimpor)




    if ($imported > 0) {




        $adminUser = getCurrentUser();




        broadcastNewQuestion($quizId, (int)($adminUser['id'] ?? 0));




    }









    jsonSuccess(['imported' => $imported], "$imported soal berhasil diimpor");




}









// ============================================




// question_browse_quizb




// ============================================









function question_browse_quizb(): void {




    requirePengajar();




    try {




        $pdo     = _quizbPdo();




        $titleId = (int)($_GET['title_id'] ?? 0);









        if ($titleId) {




            $stmt = $pdo->prepare(




                'SELECT q.id, q.text AS question_text, q.explanation




                 FROM questions q WHERE q.title_id = ? ORDER BY q.id LIMIT 300'




            );




            $stmt->execute([$titleId]);




            $qs = $stmt->fetchAll();




            foreach ($qs as &$q) {




                $os = $pdo->prepare(




                    'SELECT text AS option_text, is_correct FROM choices WHERE question_id = ? ORDER BY id'




                );




                $os->execute([$q['id']]);




                $q['options'] = $os->fetchAll();




            }




            unset($q);




            jsonSuccess(['questions' => $qs, 'count' => count($qs)]);




        } else {




            $themes = $pdo->query(




                'SELECT id, name FROM themes WHERE deleted_at IS NULL ORDER BY sort_order, name'




            )->fetchAll();




            foreach ($themes as &$th) {




                $s = $pdo->prepare(




                    'SELECT id, name FROM subthemes WHERE theme_id = ? AND deleted_at IS NULL ORDER BY name'




                );




                $s->execute([$th['id']]);




                $subs = $s->fetchAll();




                foreach ($subs as &$sub) {




                    $t = $pdo->prepare(




                        'SELECT id, title FROM quiz_titles




                         WHERE subtheme_id = ? AND deleted_at IS NULL ORDER BY title LIMIT 200'




                    );




                    $t->execute([$sub['id']]);




                    $sub['titles'] = $t->fetchAll();




                }




                unset($sub);




                $th['subthemes'] = $subs;




            }




            unset($th);




            jsonSuccess(['themes' => $themes]);




        }




    } catch (Exception $e) {




        jsonError('Koneksi ke QuizB gagal: ' . $e->getMessage(), 500);




    }




}









// ============================================




// question_import_quizb




// ============================================









function question_import_quizb(): void {




    $user = requirePengajar();




    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);




    $body   = getBody();




    $quizId = (int)($body['quiz_id'] ?? 0);




    $qIds   = array_map('intval', $body['question_ids'] ?? []);




    if (!$quizId) jsonError('Quiz ID diperlukan');
    if ($user['role'] !== 'admin') {
        $quiz = DB::one("SELECT created_by FROM quizzes WHERE id = ?", [$quizId]);
        if (!$quiz || (int)$quiz['created_by'] !== (int)$user['id']) jsonError('Akses ditolak', 403);
    }




    if (empty($qIds)) jsonError('Pilih minimal satu soal');









    try {




        $pdo = _quizbPdo();




        $maxOrder = (int)(DB::one(




            'SELECT COALESCE(MAX(order_num), 0) AS m FROM questions WHERE quiz_id = ?', [$quizId]




        )['m'] ?? 0);









        $imported = 0;




        foreach ($qIds as $qid) {




            $sq = $pdo->prepare('SELECT text, explanation FROM questions WHERE id = ?');




            $sq->execute([$qid]);




            $qRow = $sq->fetch();




            if (!$qRow) continue;









            $sc = $pdo->prepare('SELECT text AS option_text, is_correct FROM choices WHERE question_id = ? ORDER BY id');




            $sc->execute([$qid]);




            $opts = $sc->fetchAll();




            if (empty($opts)) continue;









            $maxOrder++;




            DB::execute(




                'INSERT INTO questions (quiz_id, question_text, type, points, order_num, explanation) VALUES (?,?,?,?,?,?)',




                [$quizId, $qRow['text'], 'multiple', 10, $maxOrder, $qRow['explanation'] ?? '']




            );




            $newQid = (int)DB::lastId();
            recordEventIp('question', $newQid);




            foreach ($opts as $i => $o) {




                DB::execute(




                    'INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?,?,?,?)',




                    [$newQid, $o['option_text'], (int)$o['is_correct'], $i + 1]




                );




            }




            $imported++;




        }




        DB::execute(




            'UPDATE quizzes SET total_questions = (SELECT COUNT(*) FROM questions WHERE quiz_id = ?) WHERE id = ?',




            [$quizId, $quizId]




        );









        // — Broadcast notifikasi soal baru




        if ($imported > 0) {




            $adminUser = getCurrentUser();




            broadcastNewQuestion($quizId, (int)($adminUser['id'] ?? 0));




        }









        jsonSuccess(['imported' => $imported], "$imported soal berhasil diimpor dari QuizB");




    } catch (Exception $e) {




        jsonError('Gagal import dari QuizB: ' . $e->getMessage(), 500);




    }




}




function question_copy_bulk(): void {
    $user = requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body = getJsonBody();
    $questionIds = $body['question_ids'] ?? [];
    $targetQuizId = (int)($body['target_quiz_id'] ?? 0);

    if (empty($questionIds) || !is_array($questionIds)) jsonError('Tidak ada soal yang dipilih');
    if ($targetQuizId <= 0) jsonError('Quiz tujuan tidak valid');

    $targetQuiz = DB::one("SELECT id, created_by FROM quizzes WHERE id = ?", [$targetQuizId]);
    if (!$targetQuiz) jsonError('Quiz tujuan tidak ditemukan', 404);
    if ($user['role'] !== 'admin' && (int)$targetQuiz['created_by'] !== (int)$user['id']) {
        jsonError('Akses ditolak', 403);
    }

    $pdo = DB::conn();
    $pdo->beginTransaction();
    try {
        // Find highest order_num in target quiz
        $maxOrder = (int)(DB::one("SELECT MAX(order_num) as m FROM questions WHERE quiz_id = ?", [$targetQuizId])['m'] ?? 0);

        foreach ($questionIds as $qId) {
            $q = DB::one(
                "SELECT q.* FROM questions q JOIN quizzes qz ON qz.id = q.quiz_id WHERE q.id = ?"
                . ($user['role'] !== 'admin' ? " AND qz.created_by = ?" : ""),
                $user['role'] !== 'admin' ? [(int)$qId, (int)$user['id']] : [(int)$qId]
            );
            if ($q) {
                $maxOrder++;
                DB::execute(
                    "INSERT INTO questions (quiz_id, question_text, type, points, explanation, order_num) VALUES (?, ?, ?, ?, ?, ?)",
                    [$targetQuizId, $q['question_text'], $q['type'], $q['points'], $q['explanation'], $maxOrder]
                );
                $newQuestionId = (int)DB::lastId();
                recordEventIp('question', $newQuestionId);

                $options = DB::all("SELECT * FROM options WHERE question_id = ?", [(int)$q['id']]);
                foreach ($options as $opt) {
                    DB::execute(
                        "INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?, ?, ?, ?)",
                        [$newQuestionId, $opt['option_text'], $opt['is_correct'], $opt['order_num']]
                    );
                }
            }
        }
        DB::execute(
            "UPDATE quizzes SET total_questions = (SELECT COUNT(*) FROM questions WHERE quiz_id = ?) WHERE id = ?",
            [$targetQuizId, $targetQuizId]
        );
        $pdo->commit();
        jsonResponse(['success' => true, 'message' => 'Soal berhasil disalin']);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonError('Gagal menyalin soal: ' . $e->getMessage());
    }
}
