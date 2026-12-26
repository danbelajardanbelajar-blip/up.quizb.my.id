<?php
require_once __DIR__ . '/../includes/proctoring.php';
require_once __DIR__ . '/../includes/assignment-submission.php';
require_once __DIR__ . '/../includes/user_activity.php';
// ============================================
// api/attempt.php — Attempt & History Endpoints
// ============================================

function attempt_submit(): void {
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

        // Siapapun bisa submit — login atau anonim
        $user = getCurrentUserOrAnon();
        $body = getBody();
        $atomicAssignment = (int)($body['submission_contract'] ?? 0) === 2 && (int)($body['assignment_id'] ?? 0) > 0;
        $submissionId = (string)($body['submission_id'] ?? '');
        if ($atomicAssignment) {
            if (!empty($user['is_anon'])) jsonError('Silakan login untuk mengumpulkan tugas', 401);
            if (!preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $submissionId)) jsonError('ID pengumpulan tidak valid', 400);
            // DDL must precede the transaction (MySQL DDL implicitly commits).
            assignmentSubmissionTables();
            $pdo = DB::conn();
            $pdo->beginTransaction();
            $payloadHash = submissionPayloadHash($body);
            DB::execute('INSERT INTO submission_requests (user_id, submission_id, payload_hash) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE submission_id = VALUES(submission_id)', [$user['id'], $submissionId, $payloadHash]);
            $saved = DB::one('SELECT payload_hash, response_json FROM submission_requests WHERE user_id = ? AND submission_id = ? FOR UPDATE', [$user['id'], $submissionId]);
            if (!hash_equals($saved['payload_hash'], $payloadHash)) throw new AssignmentSubmissionException('ID pengumpulan sudah digunakan untuk jawaban berbeda', 409);
            if ($saved['response_json'] !== null) {
                $savedResponse = json_decode($saved['response_json'], true, 512, JSON_THROW_ON_ERROR);
                if (!DB::one('SELECT id FROM attempts WHERE id = ? AND user_id = ?', [(int)$savedResponse['attempt_id'], $user['id']])) {
                    throw new AssignmentSubmissionException('Hasil pengumpulan sebelumnya telah dihapus atau direset oleh pengajar. Silakan kerjakan ulang tugas.', 410);
                }
                $pdo->commit();
                jsonSuccess($savedResponse, 'Tugas sudah tersimpan');
            }
            $assignmentScope = assignmentSubmissionScope($user, (int)$body['assignment_id'], (int)($body['quiz_id'] ?? 0));
        }

        $quizId        = (int)($body['quiz_id']    ?? 0);
        $answers       = $body['answers']          ?? [];
        $timeTaken     = max(0, min(65535, (int)($body['time_taken'] ?? 0)));
        $displayedQIds = array_values(array_filter(array_unique(array_map('intval', $body['question_ids'] ?? [])), fn($id) => $id > 0));
        $reachedQIds   = array_values(array_filter(array_unique(array_map('intval', $body['reached_question_ids'] ?? [])), fn($id) => $id > 0));
        $playerName    = trim($body['player_name'] ?? '');
        if (mb_strlen($playerName) > 40) $playerName = mb_substr($playerName, 0, 40);

        // Snapshot nama pemain untuk pengerjaan ini agar riwayat nama masa lalu tidak tertimpa
        $resolvedPlayerName = null;
        if (!empty($playerName)) {
            $resolvedPlayerName = $playerName;
        } elseif (!empty($user['is_anon'])) {
            $resolvedPlayerName = $user['name'] ?? 'Anonim';
        } else {
            $resolvedPlayerName = $user['name'] ?? null;
        }

        $mode = sanitizeString($body['mode'] ?? 'exam');
        if (!in_array($mode, ['exam', 'instant', 'end', 'challenge', 'learn'], true)) {
            $mode = 'exam';
        }

        if (!$quizId) jsonError('Quiz ID diperlukan');
        if (!is_array($answers)) jsonError('Format jawaban tidak valid');

        $quiz = DB::one('SELECT id, title, total_questions, passing_score, require_camera FROM quizzes WHERE id = ?', [$quizId]);

    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);
    $retryToken=(string)($body['proctoring_session']??'');
    $retryState=$_SESSION['proctoring_v2'][hash('sha256',$retryToken)]??null;
    if (!$atomicAssignment && $retryState && (int)$retryState['user_id']===(int)$user['id'] && (int)$retryState['quiz_id']===$quizId && (int)$retryState['assignment_id']===(int)($body['assignment_id']??0) && !empty($retryState['response'])) jsonSuccess($retryState['response'],'Quiz sudah tersimpan');
    $proctoringKey=proctoringRequireReceipt($user,$quiz,(int)($body['assignment_id']??0),$body);
    if ($proctoringKey!==null && !$atomicAssignment) proctoringReceiptTable();

    // Normalisasi format answers: [{question_id, option_id}] atau {qid: oid}
    $answerMap = [];
    if (is_array($answers) && isset($answers[0]['question_id'])) {
        foreach ($answers as $a) {
            $answerMap[(int)$a['question_id']] = (int)($a['option_id'] ?? 0);
        }
    } else {
        foreach ($answers as $qid => $oid) {
            $answerMap[(int)$qid] = (int)$oid;
        }
    }

    // Keamanan: Validasi bahwa soal benar-benar berasal dari kuis ini (atau paket kuis tugas yang sah)
    $validQuizIds = [$quizId];
    $assignmentId = (int)($body['assignment_id'] ?? 0);
    if ($assignmentId > 0) {
        $pkgQuizIds = DB::all("SELECT quiz_id FROM assignment_quiz_packages WHERE assignment_id = ?", [$assignmentId]);
        foreach ($pkgQuizIds as $pkg) {
            $validQuizIds[] = (int)$pkg['quiz_id'];
        }
    } else {
        $pkgQuizIds = DB::all(
            "SELECT aqp2.quiz_id FROM assignment_quiz_packages aqp1
             JOIN assignment_quiz_packages aqp2 ON aqp1.assignment_id = aqp2.assignment_id
             WHERE aqp1.quiz_id = ?",
            [$quizId]
        );
        foreach ($pkgQuizIds as $pkg) {
            $validQuizIds[] = (int)$pkg['quiz_id'];
        }
    }
    $validQuizIds = array_values(array_unique($validQuizIds));
    $quizPlaceholders = implode(',', array_fill(0, count($validQuizIds), '?'));

    // Ambil hanya soal yang valid untuk kuis/paket ini
    if (!empty($displayedQIds)) {
        $qPlaceholders = implode(',', array_fill(0, count($displayedQIds), '?'));
        $questions = DB::all(
            "SELECT q.id, q.points FROM questions q
             WHERE q.quiz_id IN ($quizPlaceholders) AND q.id IN ($qPlaceholders)",
            [...$validQuizIds, ...$displayedQIds]
        );
    } else {
        // Fallback aman: jika displayedQIds tidak dikirim, ambil seluruh soal kuis yang sah dari DB
        // untuk mencegah eksploitasi pembagian total poin hanya dari 1 soal yang dijawab
        $questions = DB::all(
            "SELECT q.id, q.points FROM questions q
             WHERE q.quiz_id IN ($quizPlaceholders) ORDER BY q.order_num",
            $validQuizIds
        );
    }

    if (empty($questions)) {
        jsonError('Quiz tidak memiliki soal yang valid untuk disubmit', 400);
    }

    // Validasi ambang batas minimal soal untuk mencegah bypass kecurangan submit 1 soal
    $totalQuestionsInQuiz = (int)(DB::one(
        "SELECT COUNT(*) AS cnt FROM questions WHERE quiz_id IN ($quizPlaceholders)",
        $validQuizIds
    )['cnt'] ?? 0);
    $minAllowedQuestions = min($totalQuestionsInQuiz, 5);
    if ($assignment && isset($assignment['max_questions']) && (int)$assignment['max_questions'] > 0 && $mode !== 'learn') {
        $minAllowedQuestions = max($minAllowedQuestions, min($totalQuestionsInQuiz, (int)$assignment['max_questions']));
    }
    if (count($questions) < $minAllowedQuestions) {
        jsonError('Jumlah soal yang disubmit tidak valid untuk kuis ini', 400);
    }

    // Ambil kunci jawaban HANYA untuk soal yang ditampilkan (bukan seluruh quiz)
    // Ini mencegah bug di mana soal dengan is_correct duplikat menyebabkan kunci salah
    $shownQIds      = array_column($questions, 'id');
    $placeholders   = implode(',', array_fill(0, count($shownQIds), '?'));
    $correctOptions = DB::all(
        "SELECT o.question_id,
                MIN(o.id) AS option_id
         FROM options o
         WHERE o.question_id IN ($placeholders) AND o.is_correct = 1
         GROUP BY o.question_id",
        $shownQIds
    );

    // Cast ke int: PDO mengembalikan string, perbandingan === dengan int akan selalu false
    $correctMap = [];
    foreach ($correctOptions as $co) {
        $correctMap[(int)$co['question_id']] = (int)$co['option_id'];
    }

    $totalPoints  = 0;
    $earnedPoints = 0;
    $correctCount = 0;
    $wrongCount   = 0;
    $answerRows   = [];

    foreach ($questions as $q) {
        $pts          = (int)($q['points'] ?: 1); // fallback 1 jika points = 0 atau NULL
        $totalPoints += $pts;
        $qId              = (int)$q['id'];
        $selectedOptionId = (int)($answerMap[$qId] ?? 0);
        $correctOptionId  = (int)($correctMap[$qId] ?? -1);
        // is_correct: hanya true jika pelajar memilih jawaban DAN jawaban itu benar
        // Soal tidak dijawab ($selectedOptionId = 0) → is_correct = 0, tapi TIDAK dihitung sebagai wrongCount
        $isCorrect = ($selectedOptionId > 0 && $correctOptionId > 0 && $correctOptionId === $selectedOptionId) ? 1 : 0;
        if ($isCorrect) {
            $earnedPoints += $pts;
            $correctCount++;
        } elseif ($selectedOptionId > 0) {
            // Hanya hitung salah jika soal dijawab tapi salah
            $wrongCount++;
        }
        $answerRows[] = [$qId, $selectedOptionId ?: null, $isCorrect];
    }

    $score        = $totalPoints > 0 ? (int)round(($earnedPoints / $totalPoints) * 100) : 0;
    $passingScore = (int)($quiz['passing_score'] ?? 60);
    $passed       = $score >= $passingScore ? 1 : 0;

    // Insert attempt dengan snapshot player_name
    if ($proctoringKey!==null && !$atomicAssignment) { $pdo=DB::conn(); $pdo->beginTransaction(); }
    try {
        DB::execute(
            'INSERT INTO attempts (user_id, player_name, quiz_id, mode, score, total_points, correct_count, time_taken, completed_at) VALUES (?,?,?,?,?,?,?,?,NOW())',
            [$user['id'], $resolvedPlayerName, $quizId, $mode, $score, $totalPoints, $correctCount, $timeTaken]
        );
    } catch (\Throwable $e) {
        // Fallback jika kolom player_name belum tersedia
        DB::execute(
            'INSERT INTO attempts (user_id, quiz_id, mode, score, total_points, correct_count, time_taken, completed_at) VALUES (?,?,?,?,?,?,?,NOW())',
            [$user['id'], $quizId, $mode, $score, $totalPoints, $correctCount, $timeTaken]
        );
    }
    $attemptId = (int)DB::lastId();
    recordEventIp('attempt', $attemptId);
    if ($proctoringKey!==null) {
        proctoringBindReceipt($proctoringKey,$attemptId);
    }

    // Bulk insert answers
    foreach ($answerRows as [$qid, $oid, $correct]) {
        // Pada mode instant, simpan HANYA soal yang berhasil dicapai oleh peserta
        // (baik yang dijawab benar, dijawab salah, maupun yang kehabisan waktu).
        // Soal setelah titik gugur (unreached) TIDAK disimpan.
        if ($mode === 'instant') {
            if (!empty($reachedQIds)) {
                if (!in_array($qid, $reachedQIds, true)) continue;
            } else {
                if ($oid === null) continue;
            }
        }
        DB::execute(
            'INSERT INTO attempt_answers (attempt_id, question_id, option_id, is_correct) VALUES (?,?,?,?)',
            [$attemptId, $qid, $oid, $correct]
        );
    }

    // Jika tamu memberikan nama kustom → update nama di DB & session
    if (!empty($playerName) && ($user['is_anon'] ?? false)) {
        DB::execute('UPDATE users SET name = ? WHERE id = ?', [$playerName, $user['id']]);
        startSecureSession();
        $_SESSION['anon_user_name'] = $playerName;
        $user['name'] = $playerName;
    }

    // Update user stats (hanya user aktif)
    if (!($user['is_anon'] ?? false)) {
        DB::execute(
            'UPDATE users SET total_points = total_points + ?, quizzes_taken = quizzes_taken + 1 WHERE id = ?',
            [$score, $user['id']]
        );
    }

    // Update quiz attempts count
    DB::execute('UPDATE quizzes SET total_attempts = total_attempts + 1 WHERE id = ?', [$quizId]);

    // Update difficulty otomatis berdasarkan performa quiz
    updateQuizDifficultyFromStats($quizId);

    $attemptResponse=[
        'attempt_id'=>$attemptId, 'score'=>$score, 'correct_count'=>$correctCount,
        'wrong_count'=>$wrongCount, 'total_questions'=>count($questions),
        'total_points'=>$totalPoints, 'earned_points'=>$earnedPoints, 'time_taken'=>$timeTaken,
        'passed'=>(bool)$passed, 'user_name'=>$resolvedPlayerName ?: $user['name'],
        'is_anon'=>$user['is_anon'] ?? false,
    ];
    if ($proctoringKey!==null) $attemptResponse['camera_review_required']=!empty($_SESSION['proctoring_v2'][$proctoringKey]['review_required']);
    if ($atomicAssignment) {
        assignmentPersistSubmission($user, $assignmentScope, ['id'=>$attemptId, 'quiz_id'=>$quizId, 'score'=>$score]);
        $attemptResponse['assignment_submitted'] = true;
        DB::execute('UPDATE submission_requests SET response_json = ? WHERE user_id = ? AND submission_id = ?', [json_encode($attemptResponse, JSON_THROW_ON_ERROR), $user['id'], $submissionId]);
    }
    if (isset($pdo) && $pdo->inTransaction()) $pdo->commit();

    // Simpan attempt_id di session untuk akses result tanpa login
    startSecureSession();
    if (!isset($_SESSION['my_attempts'])) $_SESSION['my_attempts'] = [];
    $_SESSION['my_attempts'][$attemptId] = $user['id'];

    if ($proctoringKey!==null) $_SESSION['proctoring_v2'][$proctoringKey]['response']=$attemptResponse;

    // [REALTIME NOTIFIKASI] Sinyal aktivitas ke admin (Tahajjud), dikirim setelah respons selesai.
    $quizTitle = $quiz['title'] ?? 'Quiz';
    $playerNameNotif = $resolvedPlayerName ?: ($user['name'] ?? 'User');
    notifyAdminActivity("Pengerjaan '{$quizTitle}' oleh {$playerNameNotif} selesai dengan skor {$score}");

    // Rekam aksi submit quiz di server agar klien Android maupun web dengan tracker terblokir tetap tercatat.
    recordServerActivityAction(
        $user,
        '/play/' . $quizId,
        "Selesai Quiz: {$quizTitle} (Skor: {$score})",
        [
            'attempt_id'           => $attemptId,
            'quiz_id'              => $quizId,
            'mode'                 => $mode,
            'score'                => $score,
            'assignment_submitted' => $atomicAssignment,
        ],
        'action',
        'attempt_submit'
    );

    // [TOURNAMENT] Jika dari turnamen, langsung rekam skor ke tabel peserta tanpa delay
    $tournamentId = (int)($body['tournament_id'] ?? 0);
    if ($tournamentId > 0 && !empty($user['id'])) {
        try {
            DB::execute(
                "UPDATE tournament_participants SET attempt_id = ?, score_final = ?, time_taken = ?, status = 'accepted'
                 WHERE tournament_id = ? AND user_id = ?",
                [$attemptId, $score, $timeTaken, $tournamentId, $user['id']]
            );

            // Cek jika seluruh peserta kompetisi sudah submit
            $tRoom = DB::one("SELECT id, title, creator_id, status FROM tournaments WHERE id = ?", [$tournamentId]);
            if ($tRoom && $tRoom['status'] === 'in_progress') {
                $cId = (int)$tRoom['creator_id'];
                $totalAcc = (int)(DB::one("SELECT COUNT(*) as c FROM tournament_participants WHERE tournament_id = ? AND status = 'accepted' AND user_id != ?", [$tournamentId, $cId])['c'] ?? 0);
                $totalSub = (int)(DB::one("SELECT COUNT(*) as c FROM tournament_participants WHERE tournament_id = ? AND status = 'accepted' AND score_final IS NOT NULL AND user_id != ?", [$tournamentId, $cId])['c'] ?? 0);
                if ($totalAcc > 0 && $totalSub >= $totalAcc) {
                    $win = DB::one(
                        "SELECT user_id FROM tournament_participants
                         WHERE tournament_id = ? AND score_final IS NOT NULL AND status = 'accepted' AND user_id != ?
                         ORDER BY score_final DESC, time_taken ASC LIMIT 1",
                        [$tournamentId, $cId]
                    );
                    $winId = $win['user_id'] ?? null;
                    DB::execute("UPDATE tournaments SET status = 'completed', winner_id = ?, end_time = NOW() WHERE id = ?", [$winId, $tournamentId]);
                    if ($winId) {
                        $winUser = DB::one("SELECT name FROM users WHERE id = ?", [$winId]);
                        $winName = $winUser['name'] ?? 'Peserta';
                        pushNotification(
                            $cId,
                            'tournament_completed',
                            '🏆 Turnamen Telah Selesai!',
                            'Semua peserta telah mengumpulkan jawaban di "' . $tRoom['title'] . '". Juara 1: ' . $winName,
                            '/tournament/' . $tournamentId,
                            ['tournament_id' => (string)$tournamentId]
                        );
                    }
                }
            }
        } catch (\Throwable $te) {
            error_log("[attempt_submit tournament sync] " . $te->getMessage());
        }
    }

    jsonSuccess($attemptResponse, 'Quiz berhasil diselesaikan');
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); if (isset($proctoringKey)) unset($_SESSION['proctoring_v2'][$proctoringKey]['attempt_id']); }
        error_log("[attempt.submit] " . $e->__toString());
        if ($e instanceof AssignmentSubmissionException) jsonError($e->getMessage(), $e->getCode());
        jsonError('Terjadi kesalahan server', 500);
    }
}

function updateQuizDifficultyFromStats(int $quizId): void {
    $stats = DB::one(
        'SELECT COUNT(*) AS attempts, COALESCE(AVG(score), 0) AS avg_score
         FROM attempts
         WHERE quiz_id = ?',
        [$quizId]
    );

    if (!$stats || (int)$stats['attempts'] < 5) {
        return; // Belum cukup data untuk menentukan difficulty otomatis
    }

    $avgScore = (float)$stats['avg_score'];
    if ($avgScore >= 80) {
        $newDifficulty = 'easy';
    } elseif ($avgScore <= 50) {
        $newDifficulty = 'hard';
    } else {
        $newDifficulty = 'medium';
    }

    DB::execute(
        'UPDATE quizzes SET difficulty = ? WHERE id = ? AND difficulty <> ?',
        [$newDifficulty, $quizId, $newDifficulty]
    );
}

function attempt_result(): void {
    try {
    ensureProctoringTables();
    $attemptId = (int)($_GET['id'] ?? 0);
    if (!$attemptId) jsonError('Attempt ID diperlukan');

    startSecureSession();
    $sessionUserId = $_SESSION['user_id'] ?? null;
    $myAttempts    = $_SESSION['my_attempts'] ?? [];

    $attempt = DB::one(
        "SELECT a.id, a.user_id, a.quiz_id, a.score, a.total_points, a.correct_count, a.time_taken, a.completed_at,
                a.mode,
                q.title AS quiz_title, q.total_questions, q.passing_score, q.time_limit,
                c.name AS category_name, c.icon AS category_icon,
                COALESCE(NULLIF(a.player_name, ''), u.name) AS player_name
         FROM attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         INNER JOIN categories c ON c.id = q.category_id
         INNER JOIN users u ON u.id = a.user_id
         WHERE a.id = ?",
        [$attemptId]
    );
    if (!$attempt) jsonError('Hasil tidak ditemukan', 404);

    // Cek otorisasi
    $canView = false;
    if ($sessionUserId && (int)$attempt['user_id'] === (int)$sessionUserId) $canView = true;
    if (isset($myAttempts[$attemptId])) $canView = true;

    // Admin selalu boleh lihat
    if (!$canView && $sessionUserId) {
        $viewer = DB::one("SELECT id, role FROM users WHERE id = ?", [$sessionUserId]);
        if ($viewer && $viewer['role'] === 'admin') {
            $canView = true;
        } elseif ($viewer && $viewer['role'] === 'pengajar') {
            // Pengajar boleh lihat jika pemilik attempt adalah anggota salah satu kelasnya
            $inClass = DB::one(
                "SELECT cm.id FROM class_members cm
                 JOIN classes c ON c.id = cm.class_id
                 WHERE cm.user_id = ? AND c.teacher_id = ?
                 LIMIT 1",
                [$attempt['user_id'], $sessionUserId]
            );
            if ($inClass) $canView = true;
        }
    }

    if (!$canView) jsonError('Akses ditolak', 403);

    // Ambil jawaban lengkap dengan opsi
    $answers = DB::all(
        "SELECT aa.question_id, aa.option_id AS selected_option_id, aa.is_correct,
                q.question_text, q.explanation,
                (SELECT id   FROM options WHERE question_id = q.id AND is_correct = 1 LIMIT 1) AS correct_option_id,
                (SELECT option_text FROM options WHERE question_id = q.id AND is_correct = 1 LIMIT 1) AS correct_answer,
                (SELECT option_text FROM options WHERE id = aa.option_id LIMIT 1) AS selected_answer
         FROM attempt_answers aa
         INNER JOIN questions q ON q.id = aa.question_id
         WHERE aa.attempt_id = ?
         ORDER BY q.order_num",
        [$attemptId]
    );

    // Jika mode instant: hanya ambil soal yang dicapai oleh peserta.
    // Dalam mode instant, pemain gugur pada kegagalan pertama (baik salah menjawab maupun kehabisan waktu).
    // Maka soal yang dicapai adalah seluruh soal benar sampai dengan soal pertama yang gagal (salah/waktu habis).
    // Soal setelah titik gugur tersebut adalah soal yang belum pernah dicapai (unreached) dan tidak boleh ditampilkan.
    if (($attempt['mode'] ?? '') === 'instant') {
        $filtered = [];
        foreach ($answers as $a) {
            $filtered[] = $a;
            // Berhenti di soal pertama yang tidak benar (salah menjawab atau kehabisan waktu)
            if (empty($a['is_correct'])) {
                break;
            }
        }
        $answers = $filtered;
    }

    // Cek apakah attempt ini merupakan bagian dari TUGAS (assignment)
    $assignmentRow = DB::one(
        "SELECT aa.assignment_id, a.title AS assignment_title, a.require_full_score, a.passing_score AS assignment_passing_score
         FROM assignment_attempts aa
         JOIN assignments a ON a.id = aa.assignment_id
         WHERE aa.attempt_id = ?
         UNION
         SELECT asub.assignment_id, a.title AS assignment_title, a.require_full_score, a.passing_score AS assignment_passing_score
         FROM assignment_submissions asub
         JOIN assignments a ON a.id = asub.assignment_id
         WHERE asub.attempt_id = ?
         LIMIT 1",
        [$attemptId, $attemptId]
    );

    $isAssignment = !empty($assignmentRow);
    $kkmInfo = $isAssignment
        ? resolveAssignmentKkm($assignmentRow['require_full_score'] ?? 0, $assignmentRow['assignment_passing_score'] ?? null)
        : ['has_kkm' => false, 'passing_score' => null];
    $attempt['is_assignment']    = $isAssignment;
    $attempt['assignment_id']    = $isAssignment ? (int)$assignmentRow['assignment_id'] : null;
    $attempt['assignment_title'] = $isAssignment ? $assignmentRow['assignment_title'] : null;
    $attempt['has_kkm']          = $kkmInfo['has_kkm'];

    // Cek apakah attempt ini merupakan bagian dari TANTANGAN (challenge)
    $challengeParticipant = DB::one(
        "SELECT challenge_id FROM challenge_participants WHERE attempt_id = ? LIMIT 1",
        [$attemptId]
    );
    $attempt['challenge_id'] = !empty($challengeParticipant) ? (int)$challengeParticipant['challenge_id'] : null;

    // Hitung field tambahan.
    // Gunakan jumlah baris attempt_answers sebagai total soal yang DITAMPILKAN
    // (bukan q.total_questions yang mencerminkan semua soal di database).
    $shownCount   = count($answers);
    $correctCount = (int)$attempt['correct_count'];
    $passingScore = $kkmInfo['passing_score'];
    $attempt['passing_score'] = $passingScore;
    // KKM dan status kelulusan HANYA berlaku jika attempt berasal dari TUGAS dan guru menentukan KKM
    $attempt['passed']          = ($isAssignment && $kkmInfo['has_kkm']) ? ((int)$attempt['score'] >= $passingScore) : null;
    $attempt['total_questions'] = $shownCount;
    $attempt['wrong_count']     = max(0, $shownCount - $correctCount);
    // Cast numerik ke int agar perbandingan === di JavaScript tidak kena type mismatch
    $attempt['id']      = (int)$attempt['id'];
    $attempt['user_id'] = (int)$attempt['user_id'];
    $attempt['quiz_id'] = (int)$attempt['quiz_id'];
    $attempt['score']   = (int)$attempt['score'];

    // Ambil semua opsi per soal untuk tampilan review
    // PENTING: cast ke tipe yang benar agar JSON tidak mengirim string "0"/"1"
    // Di JavaScript, string "0" adalah TRUTHY sehingga semua opsi akan tampil sebagai ✅
    foreach ($answers as &$row) {
        // Cast is_correct jawaban (dari attempt_answers) ke bool
        $row['is_correct']        = (bool)$row['is_correct'];
        // Cast ID ke int agar opt.id === selected_option_id bekerja di JS
        $row['selected_option_id'] = $row['selected_option_id'] !== null ? (int)$row['selected_option_id'] : null;
        $row['correct_option_id']  = $row['correct_option_id']  !== null ? (int)$row['correct_option_id']  : null;

        $row['options'] = DB::all(
            "SELECT id, option_text, is_correct, order_num FROM options WHERE question_id = ? ORDER BY order_num",
            [$row['question_id']]
        );
        // Cast setiap opsi: is_correct ke bool, id ke int
        foreach ($row['options'] as &$opt) {
            $opt['id']         = (int)$opt['id'];
            $opt['is_correct'] = (bool)$opt['is_correct'];
        }
        unset($opt);
    }
    unset($row);

    jsonSuccess([
        'attempt' => $attempt,
        'answers' => $answers,
    ]);
    } catch (Throwable $e) {
        error_log("[attempt.result] " . $e->__toString());
        jsonError('Terjadi kesalahan server', 500);
    }
}

function attempt_history(): void {
    try {
    ensureProctoringTables();
    $user = requireAuth();
    [$page, $limit, $offset] = getPaginationParams();

    $total = (int)DB::one(
        'SELECT COUNT(*) AS cnt FROM attempts WHERE user_id = ?',
        [$user['id']]
    )['cnt'];

    $history = DB::all(
        "SELECT a.id, a.score, a.correct_count, a.time_taken, a.completed_at,
                q.id AS quiz_id, q.title AS quiz_title, q.total_questions, q.difficulty, q.passing_score,
                c.name AS category_name, c.icon AS category_icon,
                u.name AS user_name,
                a.mode,
                (SELECT aa.assignment_id FROM assignment_attempts aa WHERE aa.attempt_id = a.id LIMIT 1) AS assignment_id,
                (SELECT asg.require_full_score FROM assignment_attempts aa JOIN assignments asg ON asg.id = aa.assignment_id WHERE aa.attempt_id = a.id LIMIT 1) AS assign_require_full_score,
                (SELECT asg.passing_score FROM assignment_attempts aa JOIN assignments asg ON asg.id = aa.assignment_id WHERE aa.attempt_id = a.id LIMIT 1) AS assign_passing_score
         FROM attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         INNER JOIN categories c ON c.id = q.category_id
         LEFT JOIN users u ON u.id = a.user_id
         WHERE a.user_id = ?
         ORDER BY a.completed_at DESC
         LIMIT ? OFFSET ?",
        [$user['id'], $limit, $offset]
    );

    // Cast booleans & KKM assignment check
    foreach ($history as &$h) {
        $isAssign = !empty($h['assignment_id']);
        $kkmInfo  = $isAssign
            ? resolveAssignmentKkm($h['assign_require_full_score'] ?? 0, $h['assign_passing_score'] ?? null)
            : ['has_kkm' => false, 'passing_score' => null];
        $h['is_assignment'] = $isAssign;
        $h['has_kkm']       = $kkmInfo['has_kkm'];
        $h['passing_score'] = $kkmInfo['passing_score'];
        $h['passed']        = $kkmInfo['has_kkm'] ? ((int)$h['score'] >= $kkmInfo['passing_score']) : null;
        unset($h['assign_require_full_score'], $h['assign_passing_score']);
    }
    unset($h);

    jsonPaginated($history, $total, $page, $limit);
    } catch (Throwable $e) {
        error_log("[attempt.history] " . $e->__toString());
        jsonError('Terjadi kesalahan server', 500);
    }
}

function attempt_dashboard(): void {
    try {
    ensureProctoringTables();
    $user = requireAuth();

    $stats = DB::one(
        "SELECT
            COUNT(*) AS total_attempts,
            COALESCE(SUM(correct_count), 0) AS total_correct,
            COALESCE(ROUND(AVG(score), 1), 0) AS avg_score,
            COALESCE(MAX(score), 0) AS best_score,
            COALESCE(SUM(time_taken), 0) AS total_time
         FROM attempts WHERE user_id = ?",
        [$user['id']]
    );

    $userInfo = DB::one(
        'SELECT name, email, total_points, quizzes_taken, created_at FROM users WHERE id = ?',
        [$user['id']]
    );

    // Gabungkan stats dari DB dan dari users table
    $stats['total_points']  = (int)($userInfo['total_points'] ?? 0);
    $stats['quizzes_taken'] = (int)($userInfo['quizzes_taken'] ?? 0);

    $recent = DB::all(
        "SELECT a.id, a.score, a.correct_count, a.time_taken, a.completed_at,
                q.id AS quiz_id, q.title AS quiz_title, q.total_questions, q.difficulty, q.passing_score,
                c.icon AS category_icon, c.name AS category_name,
                (SELECT aa.assignment_id FROM assignment_attempts aa WHERE aa.attempt_id = a.id LIMIT 1) AS assignment_id,
                (SELECT asg.require_full_score FROM assignment_attempts aa JOIN assignments asg ON asg.id = aa.assignment_id WHERE aa.attempt_id = a.id LIMIT 1) AS assign_require_full_score,
                (SELECT asg.passing_score FROM assignment_attempts aa JOIN assignments asg ON asg.id = aa.assignment_id WHERE aa.attempt_id = a.id LIMIT 1) AS assign_passing_score
         FROM attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         INNER JOIN categories c ON c.id = q.category_id
         WHERE a.user_id = ?
         ORDER BY a.completed_at DESC LIMIT 5",
        [$user['id']]
    );

    foreach ($recent as &$r) {
        $isAssign = !empty($r['assignment_id']);
        $kkmInfo  = $isAssign
            ? resolveAssignmentKkm($r['assign_require_full_score'] ?? 0, $r['assign_passing_score'] ?? null)
            : ['has_kkm' => false, 'passing_score' => null];
        $r['is_assignment'] = $isAssign;
        $r['has_kkm']       = $kkmInfo['has_kkm'];
        $r['passing_score'] = $kkmInfo['passing_score'];
        $r['passed']        = $kkmInfo['has_kkm'] ? ((int)$r['score'] >= $kkmInfo['passing_score']) : null;
        unset($r['assign_require_full_score'], $r['assign_passing_score']);
    }
    unset($r);

    jsonSuccess([
        'user'   => $userInfo,
        'stats'  => $stats,
        'recent' => $recent,
    ]);
    } catch (Throwable $e) {
        error_log("[attempt.dashboard] " . $e->__toString());
        jsonError('Terjadi kesalahan server', 500);
    }
}

function attempt_quiz_global_history(): void {
    try {
    [$page, $limit, $offset] = getPaginationParams();

    $total = DB::one("SELECT COUNT(*) AS cnt FROM attempts WHERE completed_at IS NOT NULL")['cnt'];

    $history = DB::all(
        "SELECT a.id, a.score, a.correct_count, a.time_taken, a.completed_at,
                a.mode,
                q.title AS quiz_title, q.difficulty, q.total_questions,
                COALESCE(NULLIF(a.player_name, ''), u.name, 'Anonymous') AS user_name,
                CASE WHEN u.id IS NULL OR u.id = 0 THEN 1 ELSE 0 END AS is_anon
         FROM attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         LEFT JOIN users u ON u.id = a.user_id
         WHERE a.completed_at IS NOT NULL
         ORDER BY a.completed_at DESC
         LIMIT ? OFFSET ?",
        [$limit, $offset]
    );

    // Cast booleans
    foreach ($history as &$h) {
        $h['is_anon'] = (bool)$h['is_anon'];
    }
    unset($h);

    jsonPaginated($history, (int)$total, $page, $limit);
    } catch (Throwable $e) {
        error_log("[attempt.quiz_global_history] " . $e->__toString());
        jsonError('Terjadi kesalahan server', 500);
    }
}

function quiz_global_history(): void {
    attempt_quiz_global_history();
}
