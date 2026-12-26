<?php
require_once __DIR__ . '/../includes/proctoring.php';
require_once __DIR__ . '/../includes/user_activity.php';
require_once __DIR__ . '/../includes/learn.php';
// ============================================
// api/quiz.php — Quiz Endpoints
// ============================================

function quiz_list(): void {
    [$page, $limit, $offset] = getPaginationParams();
    $category = (int)($_GET['category'] ?? 0);
    $diff     = sanitizeString($_GET['difficulty'] ?? '');
    $search   = sanitizeString($_GET['search'] ?? '');

    $where  = ['q.is_published = 1'];
    $params = [];

    if ($category > 0) {
        $where[]  = 'q.category_id = ?';
        $params[] = $category;
    }
    if (in_array($diff, ['easy','medium','hard'])) {
        $where[]  = 'q.difficulty = ?';
        $params[] = $diff;
    }
    if ($search !== '') {
        $where[]  = '(q.title LIKE ? OR q.description LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $whereStr = 'WHERE ' . implode(' AND ', $where);

    $total = DB::one(
        "SELECT COUNT(*) AS cnt FROM quizzes q $whereStr",
        $params
    )['cnt'];

    $quizzes = DB::all(
        "SELECT q.id, q.title, q.slug, q.description, q.time_limit, q.duration, q.difficulty, q.require_camera,
                q.total_questions, q.total_questions AS question_count,
                q.total_attempts, q.total_attempts AS attempt_count,
                c.name AS category_name, c.icon AS category_icon, c.color AS category_color
         FROM quizzes q
         INNER JOIN categories c ON c.id = q.category_id
         $whereStr
         ORDER BY q.total_attempts DESC, q.id DESC
         LIMIT ? OFFSET ?",
        array_merge($params, [$limit, $offset])
    );

    jsonPaginated($quizzes, (int)$total, $page, $limit);
}

// Public discovery: one card per published quiz, ordered by its latest completed play.
function quiz_recently_played(): void {
    $quizzes = DB::all(
        "SELECT q.id, q.title, q.description, q.difficulty,
                q.total_questions AS question_count, q.total_attempts AS attempt_count,
                c.name AS category_name, c.icon AS category_icon,
                recent.last_played_at
         FROM (
             SELECT a.quiz_id, MAX(a.completed_at) AS last_played_at
             FROM attempts a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE a.completed_at IS NOT NULL
               AND (a.user_id IS NULL OR u.is_active = 1)
             GROUP BY a.quiz_id
         ) recent
         INNER JOIN quizzes q ON q.id = recent.quiz_id
         INNER JOIN categories c ON c.id = q.category_id
         WHERE q.is_published = 1 AND q.total_questions > 0
         ORDER BY recent.last_played_at DESC, q.id DESC
         LIMIT 6"
    );
    jsonSuccess($quizzes);
}

function quiz_get(): void {
    $id   = (int)($_GET['id']   ?? 0);
    $slug = sanitizeString($_GET['slug'] ?? '');

    $baseSelect = "SELECT q.*,
                q.total_questions AS question_count,
                q.total_attempts  AS attempt_count,
                c.name AS category_name, c.icon AS category_icon, c.color AS category_color
         FROM quizzes q INNER JOIN categories c ON c.id = q.category_id";

    if ($id > 0) {
        $quiz = DB::one("$baseSelect WHERE q.id = ?", [$id]);
    } elseif ($slug) {
        $quiz = DB::one("$baseSelect WHERE q.slug = ?", [$slug]);
    } else {
        jsonError('ID atau slug diperlukan');
    }

    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);

    // Jika kuis belum dipublikasikan, cek izin akses:
    // Izinkan jika user adalah admin, pembuat kuis, kuis ditugaskan di kelas user, ATAU user adalah murid di kelas yang diajar pembuat kuis
    if ((int)$quiz['is_published'] !== 1) {
        $user      = getCurrentUser();
        $isAdmin   = $user && ($user['role'] ?? '') === 'admin';
        $isCreator = $user && (int)($quiz['created_by'] ?? 0) === (int)$user['id'];

        $assignId   = (int)($_GET['assignment_id'] ?? $_GET['assign'] ?? 0);
        $isAssigned = false;
        $isTeacherStudent = false;

        if ($user) {
            if ($assignId > 0) {
                // Verifikasi assignment aktif dan user adalah anggota kelas atau guru pemilik kelas
                $validAssign = DB::one(
                    "SELECT a.id FROM assignments a
                     JOIN classes c ON c.id = a.class_id
                     LEFT JOIN class_members cm ON cm.class_id = a.class_id AND cm.user_id = ?
                     WHERE a.id = ? AND a.is_active = 1
                       AND (a.quiz_id = ? OR a.id IN (SELECT assignment_id FROM assignment_quiz_packages WHERE quiz_id = ?))
                       AND (cm.id IS NOT NULL OR c.teacher_id = ?)",
                    [$user['id'], $assignId, $quiz['id'], $quiz['id'], $user['id']]
                );
                $isAssigned = (bool)$validAssign;
            } else {
                // Cek apakah ada assignment aktif untuk kuis ini di salah satu kelas yang diikuti user
                $memberAssign = DB::one(
                    "SELECT a.id FROM assignments a
                     JOIN class_members cm ON cm.class_id = a.class_id
                     WHERE cm.user_id = ? AND a.is_active = 1
                       AND (a.quiz_id = ? OR a.id IN (SELECT assignment_id FROM assignment_quiz_packages WHERE quiz_id = ?))
                     LIMIT 1",
                    [$user['id'], $quiz['id'], $quiz['id']]
                );
                $isAssigned = (bool)$memberAssign;
            }

            // Cek apakah user adalah murid di kelas aktif yang diajar oleh pembuat kuis
            if (!empty($quiz['created_by'])) {
                $isTeacherStudent = (bool)DB::one(
                    "SELECT cm.id FROM class_members cm
                     JOIN classes c ON c.id = cm.class_id
                     WHERE cm.user_id = ? AND c.teacher_id = ? AND c.is_active = 1
                     LIMIT 1",
                    [$user['id'], (int)$quiz['created_by']]
                );
            }
        }

        if (!$isAdmin && !$isCreator && !$isAssigned && !$isTeacherStudent) {
            jsonError('Quiz tidak ditemukan', 404);
        }
    }

    if (isAndroidApiClient()) {
        $viewer = $user ?? getCurrentUser();
        recordServerActivityAction(
            $viewer ?: ['id' => 0, 'role' => 'guest'],
            '/quiz/' . (int)$quiz['id'],
            'Membuka quiz ' . ($quiz['title'] ?? '#' . $quiz['id']),
            ['quiz_id' => (int)$quiz['id'], 'client' => 'android'],
            'page_view',
            'android_api'
        );
    }

    $quiz['has_learn'] = learnQuizHasMaterial((int)$quiz['id']);
    jsonSuccess($quiz);
}

function quiz_questions(): void {
    $quizId       = (int)($_GET['id']            ?? 0);
    $assignmentId = (int)($_GET['assignment_id'] ?? $_GET['assign'] ?? 0);

    // Jika quiz_id tidak diberikan tapi assignment_id ada,
    // resolve quiz_id dari paket pertama assignment
    if (!$quizId && $assignmentId > 0) {
        $firstPkg = DB::one(
            'SELECT quiz_id FROM assignment_quiz_packages
             WHERE assignment_id = ? ORDER BY order_index ASC LIMIT 1',
            [$assignmentId]
        );
        if (!$firstPkg) {
            // Fallback ke quiz_id utama di tabel assignments
            $aRow = DB::one('SELECT quiz_id FROM assignments WHERE id = ?', [$assignmentId]);
            if ($aRow) $quizId = (int)$aRow['quiz_id'];
        } else {
            $quizId = (int)$firstPkg['quiz_id'];
        }
    }

    if (!$quizId) jsonError('Quiz ID diperlukan');

    $user = getCurrentUser();
    $quizCreatorRow = DB::one('SELECT created_by FROM quizzes WHERE id = ?', [$quizId]);
    $createdById = $quizCreatorRow ? (int)$quizCreatorRow['created_by'] : 0;
    $isCreator = $user && $createdById === (int)$user['id'];
    $isAdmin = $user && ($user['role'] ?? '') === 'admin';
    $isAssigned = false;
    $isTeacherStudent = false;

    if ($user) {
        if ($assignmentId > 0) {
            $aAccess = DB::one(
                "SELECT a.id, a.teacher_id
                 FROM assignments a
                 LEFT JOIN class_members cm ON cm.class_id = a.class_id AND cm.user_id = ?
                 WHERE a.id = ? AND a.is_active = 1
                   AND (a.quiz_id = ? OR a.id IN (SELECT assignment_id FROM assignment_quiz_packages WHERE quiz_id = ?))
                   AND (cm.id IS NOT NULL OR a.teacher_id = ? OR ? = 1)
                 LIMIT 1",
                [$user['id'], $assignmentId, $quizId, $quizId, $user['id'], $isAdmin ? 1 : 0]
            );
            $isAssigned = (bool)$aAccess;
        }
        if ($createdById > 0) {
            $isTeacherStudent = (bool)DB::one(
                "SELECT cm.id FROM class_members cm
                 JOIN classes c ON c.id = cm.class_id
                 WHERE cm.user_id = ? AND c.teacher_id = ? AND c.is_active = 1
                 LIMIT 1",
                [$user['id'], $createdById]
            );
            if (!$isAssigned) {
                $isAssigned = (bool)DB::one(
                    "SELECT a.id FROM assignments a
                     JOIN class_members cm ON cm.class_id = a.class_id
                     WHERE cm.user_id = ? AND a.is_active = 1
                       AND (a.quiz_id = ? OR a.id IN (SELECT assignment_id FROM assignment_quiz_packages WHERE quiz_id = ?))
                     LIMIT 1",
                    [$user['id'], $quizId, $quizId]
                );
            }
        }
    }
    
    $wherePub = ($isCreator || $isAdmin || $isAssigned || $isTeacherStudent) ? "" : " AND is_published = 1";
    $quiz = DB::one(
        "SELECT id, title, description, duration, time_limit, total_questions, passing_score, require_camera 
         FROM quizzes WHERE id = ?$wherePub",
        [$quizId]
    );
    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);

    // ---- Ambil pengaturan dari assignment atau user ----
    // Prioritas: 1) assignment  2) user setting  3) default
    $limit           = null;
    $shuffleQuestions = null;   // null = belum ditentukan
    $shuffleOptions   = null;
    $assignmentData   = null;

    $quiz['has_kkm'] = false;
    $quiz['passing_score'] = null;

    if ($assignmentId > 0) {
        ensureProctoringTables();
        // Cari assignment — bisa punya satu atau multiple quiz packages
        $assignment = DB::one(
            'SELECT id, quiz_id, mode, max_questions, shuffle_questions, shuffle_options,
                    timer_per_question, duration_minutes, require_full_score, passing_score, require_camera, face_check_interval
             FROM assignments WHERE id = ? AND is_active = 1',
            [$assignmentId]
        );
        if ($assignment) {
            $assignmentData = $assignment;
            if ($assignment['max_questions'] !== null)    $limit            = (int)$assignment['max_questions'];
            if ($assignment['shuffle_questions'] !== null) $shuffleQuestions = (bool)(int)$assignment['shuffle_questions'];
            if ($assignment['shuffle_options']   !== null) $shuffleOptions   = (bool)(int)$assignment['shuffle_options'];

            $kkmInfo = resolveAssignmentKkm($assignment['require_full_score'] ?? 0, $assignment['passing_score'] ?? null);
            $quiz['has_kkm'] = $kkmInfo['has_kkm'];
            $quiz['passing_score'] = $kkmInfo['passing_score'];

            // Expose timer_per_question, exam_duration, and require_camera to client when playing from assignment
            $quiz['timer_per_question'] = $assignment['timer_per_question'] !== null ? (int)$assignment['timer_per_question'] : null;
            $quiz['exam_duration'] = $assignment['duration_minutes'] !== null ? ((int)$assignment['duration_minutes'] * 60) : null;
            if (!empty($assignment['require_camera'])) {
                $quiz['require_camera'] = (int)$assignment['require_camera'];
                $quiz['face_check_interval'] = !empty($assignment['face_check_interval'])
                    ? max(3, min(120, (int)$assignment['face_check_interval']))
                    : 5;
            }
        }
    }

    // Isi dari user jika masih null
    $currentUser = getCurrentUser();
    if ($currentUser) {
        $userRow = DB::one(
            'SELECT quiz_questions_limit, shuffle_questions, shuffle_options FROM users WHERE id = ?',
            [$currentUser['id']]
        );
        if ($limit           === null) $limit           = (int)($userRow['quiz_questions_limit'] ?? 10);
        if ($shuffleQuestions === null) $shuffleQuestions = (bool)(int)($userRow['shuffle_questions'] ?? 1);
        if ($shuffleOptions   === null) $shuffleOptions   = (bool)(int)($userRow['shuffle_options']   ?? 1);
    } else {
        // Tamu: pakai default
        if ($limit           === null) $limit           = 10;
        if ($shuffleQuestions === null) $shuffleQuestions = true;
        if ($shuffleOptions   === null) $shuffleOptions   = true;
    }

        $mode        = $_GET['mode'] ?? 'exam';
    $challengeId = (int)($_GET['challenge_id'] ?? 0);
    $tournamentId = (int)($_GET['tournament_id'] ?? $_GET['tid'] ?? 0);
    
    // Jika Mode Tantangan, PAKSA limit = 10 agar adil dan seragam
    if ($mode === 'challenge' && $challengeId > 0) {
        $limit = 10; 
        $shuffleQuestions = true;
        $shuffleOptions   = true;
        // Gunakan ID tantangan sebagai seed agar kedua pemain mendapat urutan acak yang SAMA PERSIS
        mt_srand($challengeId); 
    } elseif ($mode === 'tournament' && $tournamentId > 0) {
        // Mode Turnamen:
        // Cek pengaturan question_count khusus dari pembuat turnamen
        $tournRow = DB::one('SELECT question_count FROM tournaments WHERE id = ?', [$tournamentId]);
        if ($tournRow && $tournRow['question_count'] !== null) {
            $qCount = (int)$tournRow['question_count'];
            // 0 = Semua Soal, > 0 = jumlah soal yang ditentukan pembuat turnamen
            $limit = $qCount;
        } else {
            // Default turnamen adalah 10 soal (mengalahkan settingan pribadi user)
            $limit = 10;
        }
        $shuffleQuestions = true;
        $shuffleOptions   = true;
        // Gunakan ID turnamen sebagai seed agar semua peserta mendapat soal & urutan opsi yang identik
        mt_srand($tournamentId);
    } else {
        // Nilai 0 dari assignment berarti "tampilkan SEMUA soal" — jangan override ke 10.
        // Hanya nilai negatif atau null sisa yang perlu di-default-kan.
        if ($limit === null || $limit < 0) $limit = 10;
        
        // Reset seed (best practice) agar kuis lain tetap acak
        mt_srand();
    }

    // Mode Learn: soal berurutan per slide materi (tanpa acak urutan soal).
    // Pada tugas bermode Learn, max_questions berarti JUMLAH SOAL PER SLIDE (kosong = semua soal tiap slide).
    $learnPerSlide = 0;
    $learnPickRandom = true;
    if ($mode === 'learn') {
        if ($assignmentData && ($assignmentData['mode'] ?? '') === 'learn' && (int)($assignmentData['max_questions'] ?? 0) > 0) {
            $learnPerSlide = (int)$assignmentData['max_questions'];
            $learnPickRandom = $assignmentData['shuffle_questions'] === null || (int)$assignmentData['shuffle_questions'] === 1;
        }
        $limit = 0;
        $shuffleQuestions = false;
    }

    // ---- Ambil semua soal ----
    // Jika ada assignment dengan multiple packages, ambil dari semua packages
    $allQuestions = [];
    if ($assignmentId > 0 && $assignmentData) {
        // Ambil semua quiz_ids yang terkait dengan assignment ini
        $quizPackages = DB::all(
            'SELECT aqp.quiz_id, q.title as quiz_title FROM assignment_quiz_packages aqp
             JOIN quizzes q ON q.id = aqp.quiz_id
             WHERE aqp.assignment_id = ?
             ORDER BY aqp.order_index ASC',
            [$assignmentId]
        );
        
        if (!empty($quizPackages)) {
            // Ambil soal dari semua packages
            foreach ($quizPackages as $pkg) {
                $questionsFromPkg = DB::all(
                    'SELECT id, question_text, type, points, order_num
                     FROM questions WHERE quiz_id = ? ORDER BY order_num',
                    [$pkg['quiz_id']]
                );
                foreach ($questionsFromPkg as $q) {
                    $q['quiz_title'] = $pkg['quiz_title'];  // Track which package this question belongs to
                    $allQuestions[] = $q;
                }
            }
        } else {
            // Fallback: jika assignment tidak memiliki entri di assignment_quiz_packages,
            // ambil soal dari quiz_id utama assignment atau quizId yang di-resolve
            $targetQuizId = !empty($assignmentData['quiz_id']) ? (int)$assignmentData['quiz_id'] : $quizId;
            if ($targetQuizId > 0) {
                $allQuestions = DB::all(
                    'SELECT id, question_text, type, points, order_num
                     FROM questions WHERE quiz_id = ? ORDER BY order_num',
                    [$targetQuizId]
                );
            }
        }
    } else {
        // Single quiz — ambil soal seperti biasa
        $allQuestions = DB::all(
            'SELECT id, question_text, type, points, order_num
             FROM questions WHERE quiz_id = ? ORDER BY order_num',
            [$quizId]
        );
    }

    // Lakukan penahanan soal untuk semua client (web & Android) jika proctoring kamera belum diverifikasi.
    if (!empty($quiz['require_camera'])) {
        $cameraUser=requireAuth();
        if (!proctoringReleaseQuestions($cameraUser,$quizId,$assignmentId,($_GET['camera_preview']??'')==='1')) {
            jsonSuccess(['quiz'=>$quiz,'questions'=>[],'camera_verification_required'=>true,'question_count'=>$limit>0?min($limit,count($allQuestions)):count($allQuestions)]);
        }
    }

    // ---- Acak urutan soal (jika aktif) lalu potong sesuai limit ----
    if ($shuffleQuestions) {
        shuffle($allQuestions);
    }
    // limit=0 berarti "tampilkan semua soal", jangan dipotong
    if ($limit > 0 && count($allQuestions) > $limit) {
        $allQuestions = array_slice($allQuestions, 0, $limit);
    }
    // Jika tidak diacak, kembalikan ke urutan order_num asli
    if (!$shuffleQuestions) {
        usort($allQuestions, fn($a, $b) => (int)$a['order_num'] - (int)$b['order_num']);
    }

    // Mode Learn: sertakan slide materi dan urutkan soal mengikuti slide.
    $learnSlides = null;
    if ($mode === 'learn') {
        $learnQuizIds = isset($quizPackages) && !empty($quizPackages) ? array_column($quizPackages, 'quiz_id') : [$quizId];
        $learnSlides = learnPlayerSlides($learnQuizIds);
        if (!$learnSlides) jsonError('Kuis ini belum memiliki materi Learn', 404);
        if ($learnPerSlide > 0) $allQuestions = learnLimitPerSlide($allQuestions, $learnSlides, $learnPerSlide, $learnPickRandom);
        $allQuestions = learnOrderQuestions($allQuestions, $learnSlides);
        $presentIds = array_flip(array_map(fn($q) => (int)$q['id'], $allQuestions));
        foreach ($learnSlides as &$ls) $ls['question_ids'] = array_values(array_filter($ls['question_ids'], fn($id) => isset($presentIds[$id])));
        unset($ls);
    }

    // ---- Muat opsi untuk setiap soal ----
    $labels = ['A','B','C','D','E','F'];
    foreach ($allQuestions as &$q) {
        $q['question_text'] = html_entity_decode($q['question_text'], ENT_QUOTES, 'UTF-8');
        $opts = DB::all(
            'SELECT id, option_text, order_num FROM options WHERE question_id = ? ORDER BY order_num',
            [$q['id']]
        );

        // Acak urutan pilihan jawaban (jika aktif)
        if ($shuffleOptions) {
            shuffle($opts);
        }

        // Pasang label A/B/C/D/... setelah (mungkin) diacak
        foreach ($opts as $i => &$opt) {
            $opt['label'] = $labels[$i] ?? chr(65 + $i);
            $opt['option_text'] = html_entity_decode($opt['option_text'], ENT_QUOTES, 'UTF-8');
        }
        unset($opt);
        $q['options'] = $opts;

        // Keamanan: Jangan sertakan correct_option_id pada mode ujian (exam) atau tugas kelas (assignment).
        // Kunci jawaban tidak boleh bocor ke klien dan hanya dievaluasi di sisi server saat submit jawaban (attempt.submit).
        // correct_option_id HANYA dimuat jika siswa secara eksplisit memilih mode latihan interaktif mandiri (instant / end)
        // atau mode duel real-time (challenge / tournament) di luar konteks tugas kelas resmi (assignment).
        $isSecureExam = ($assignmentId > 0) || ($mode === 'exam');
        if (!$isSecureExam && $mode === 'learn') {
            $explanation = DB::one('SELECT explanation FROM questions WHERE id = ?', [$q['id']]);
            $q['explanation'] = $explanation['explanation'] ?? null;
        }
        if (!$isSecureExam && in_array($mode, ['instant', 'end', 'challenge', 'tournament', 'learn'], true)) {
            $correctOpt = DB::one(
                'SELECT id FROM options WHERE question_id = ? AND is_correct = 1 LIMIT 1',
                [$q['id']]
            );
            $q['correct_option_id'] = $correctOpt ? (int)$correctOpt['id'] : null;
        }
    }
    unset($q);

    $payload = ['quiz' => $quiz, 'questions' => $allQuestions];
    if ($learnSlides !== null) $payload['learn_slides'] = $learnSlides;
    jsonSuccess($payload);
}

function quiz_featured(): void {
    $quizzes = DB::all(
        "SELECT q.id, q.title, q.slug, q.description, q.time_limit, q.duration, q.difficulty,
                q.total_questions, q.total_questions AS question_count,
                q.total_attempts, q.total_attempts AS attempt_count,
                c.name AS category_name, c.icon AS category_icon, c.color AS category_color
         FROM quizzes q
         INNER JOIN categories c ON c.id = q.category_id
         WHERE q.is_published = 1
         ORDER BY q.total_attempts DESC
         LIMIT 6"
    );
    jsonSuccess($quizzes);
}

function quiz_stats(): void {
    $totalQuestions  = (int) DB::one("SELECT COUNT(*) AS n FROM questions")['n'];
    $totalQuizzes    = (int) DB::one("SELECT COUNT(*) AS n FROM quizzes WHERE is_published = 1")['n'];
    $totalCategories = (int) DB::one("SELECT COUNT(*) AS n FROM categories WHERE quiz_count > 0")['n'];
    $totalUsers      = (int) DB::one("SELECT COUNT(*) AS n FROM users WHERE is_active = 1")['n'];

    jsonSuccess([
        'total_questions'  => $totalQuestions,
        'total_quizzes'    => $totalQuizzes,
        'total_categories' => $totalCategories,
        'total_users'      => $totalUsers,
    ]);
}
