<?php
// ============================================
// api/activity.php — Public Activity Feed
// ============================================

require_once __DIR__ . '/../includes/user_activity.php';

/** Classify actual attempt links in bounded batches, without exposing private class/task details. */
function _activityAttachSources(array &$rows): void {
    $ids=array_values(array_unique(array_filter(array_map('intval',array_column($rows,'id')),fn($id)=>$id>0)));
    if (!$ids) return;
    $placeholders=implode(',',array_fill(0,count($ids),'?'));
    $links=[];$complete=true;
    $tables=['assignment_attempts'=>'assignment','assignment_submissions'=>'assignment',
             'challenge_participants'=>'challenge','tournament_participants'=>'tournament'];
    foreach ($tables as $table=>$type) {
        try {
            foreach (DB::all("SELECT attempt_id FROM $table WHERE attempt_id IN ($placeholders)",$ids) as $link) {
                $links[(int)$link['attempt_id']][$type]=true;
            }
        } catch (Throwable $error) {
            // Some older installations have not created optional tables yet.
            $missing=$error instanceof PDOException && (($error->errorInfo[1]??0)===1146 || $error->getCode()==='42S02');
            if (!$missing) {
                $complete=false;
                error_log('[activity] Source metadata unavailable: '.$table);
            }
        }
    }
    $labels=['assignment'=>'Tugas Kelas','independent'=>'Kuis Umum','challenge'=>'Tantangan',
             'tournament'=>'Turnamen','unknown'=>'Asal belum diketahui'];
    $details=['assignment'=>'Pengerjaan terhubung ke tugas kelas.',
        'independent'=>'Tidak terhubung ke tugas kelas pada data yang tersedia. Bisa berasal dari pencarian, katalog, atau tautan; jalur pembukaan tidak dicatat khusus.',
        'challenge'=>'Pengerjaan dalam tantangan.','tournament'=>'Pengerjaan dalam turnamen.',
        'unknown'=>'Informasi asal pengerjaan belum tersedia.'];
    foreach ($rows as &$row) {
        $linked=$links[(int)$row['id']]??[];
        $type=isset($linked['assignment'])?'assignment':(isset($linked['tournament'])?'tournament':
              ((isset($linked['challenge']) || ($row['mode']??'')==='challenge')?'challenge':($complete?'independent':'unknown')));
        $row['source_type']=$type;$row['source_label']=$labels[$type];$row['source_detail']=$details[$type];
        $row['is_assignment']=$type==='assignment';
    }
    unset($row);
}

// -------------------------------------------------------
// Helper: hitung persen & badge, cast tipe
// -------------------------------------------------------
function _activityEnrich(array &$rows): void {
    // Personalized scores must never be cached for another visitor.
    header('Cache-Control: private, no-store');
    $viewer = getCurrentUser();
    $viewerId = (int)($viewer['id'] ?? 0);
    _activityAttachSources($rows);
    foreach ($rows as &$row) {
        $row['score']           = (int)$row['score'];
        $row['total_questions'] = (int)$row['total_questions'];
        $row['correct_answers'] = (int)$row['correct_answers'];
        $row['time_taken']      = (int)$row['time_taken'];
        $row['user_id']         = (int)$row['user_id'];
        $row['quiz_id']         = (int)$row['quiz_id'];
        $row['passed']          = isset($row['passed']) ? (bool)$row['passed'] : null;

        $pct = $row['total_questions'] > 0
            ? round($row['correct_answers'] / $row['total_questions'] * 100)
            : 0;
        $row['percent'] = $pct;
        $row['badge']   = $pct >= 90 ? 'perfect'
                        : ($pct >= 70 ? 'good'
                        : ($pct >= 50 ? 'ok' : 'low'));
        $row['can_view_score'] = $viewerId > 0 && $viewerId === $row['user_id'];
        if (!$row['can_view_score']) {
            // Also remove derived results so a hidden score cannot be reconstructed.
            foreach (['score', 'correct_answers', 'percent', 'passed', 'badge'] as $field) {
                unset($row[$field]);
            }
        }
    }
    unset($row);
}

// -------------------------------------------------------
// Base SELECT fragment (dipakai oleh semua endpoint publik)
// -------------------------------------------------------
function _activitySelect(): string {
    return "SELECT
            a.id,
            u.id                                         AS user_id,
            COALESCE(NULLIF(a.player_name, ''), u.name) AS user_name,
            q.id                                         AS quiz_id,
            q.title                                      AS quiz_title,
            q.total_questions                            AS total_questions,
            q.passing_score                              AS passing_score,
            c.name                                       AS category_name,
            c.icon                                       AS category_icon,
            a.score,
            a.correct_count                              AS correct_answers,
            a.time_taken,
            a.mode,
            a.completed_at,
            IF(a.score >= q.passing_score, 1, 0)         AS passed
        FROM attempts a
        INNER JOIN users      u ON u.id = a.user_id
        INNER JOIN quizzes    q ON q.id = a.quiz_id
        LEFT  JOIN categories c ON c.id = q.category_id
        WHERE q.is_published = 1
          AND u.is_active = 1";
}

/**
 * GET ?action=activity.feed
 * Feed aktivitas publik terbaru. Dapat diakses semua role termasuk tamu.
 */
function activity_feed(): void {
    [$page, $limit, $offset] = getPaginationParams();
    $limit = min(100, max(5, (int)($_GET['limit'] ?? $limit)));
    $offset = ($page - 1) * $limit;

    // Hitung dari SELURUH isi tabel attempts (tanpa filter is_published/is_active)
    // agar total dan offset mencerminkan urutan global yang sesungguhnya.
    $total = (int)DB::one("SELECT COUNT(*) AS cnt FROM attempts")['cnt'];

    // Ambil ID terbaru dari seluruh tabel dulu (subquery),
    // baru JOIN ke data lengkap — agar urutan benar-benar dari seluruh tabel.
    $rows = DB::all("
        SELECT
            a.id,
            u.id                                         AS user_id,
            COALESCE(NULLIF(a.player_name, ''), u.name) AS user_name,
            q.id                                 AS quiz_id,
            q.title                              AS quiz_title,
            q.total_questions                    AS total_questions,
            q.passing_score                      AS passing_score,
            c.name                               AS category_name,
            c.icon                               AS category_icon,
            a.score,
            a.correct_count                      AS correct_answers,
            a.time_taken,
            a.mode,
            a.completed_at,
            IF(a.score >= q.passing_score, 1, 0) AS passed
        FROM (
            SELECT id FROM attempts
            ORDER BY id DESC
            LIMIT ? OFFSET ?
        ) AS ranked
        INNER JOIN attempts    a ON a.id  = ranked.id
        INNER JOIN users       u ON u.id  = a.user_id
        INNER JOIN quizzes     q ON q.id  = a.quiz_id
        LEFT  JOIN categories  c ON c.id  = q.category_id
        ORDER BY a.id DESC
    ", [$limit, $offset]);

    _activityEnrich($rows);
    jsonPaginated($rows, $total, $page, $limit);
}

/**
 * GET ?action=activity.user_history&user_id=X
 * Semua percobaan publik dari satu user tertentu.
 */
function activity_user_history(): void {
    $userId = (int)($_GET['user_id'] ?? 0);
    if (!$userId) jsonError('user_id diperlukan');

    $user = DB::one("SELECT id, name FROM users WHERE id = ? AND is_active = 1", [$userId]);
    if (!$user) jsonError('User tidak ditemukan', 404);

    [$page, $limit, $offset] = getPaginationParams();
    $limit = min(100, max(5, $limit));

    $total = (int)DB::one(
        "SELECT COUNT(*) AS cnt
         FROM attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         WHERE a.user_id = ? AND q.is_published = 1",
        [$userId]
    )['cnt'];

    $rows = DB::all(
        _activitySelect() . " AND a.user_id = ?
        ORDER BY a.completed_at DESC
        LIMIT ? OFFSET ?",
        [$userId, $limit, $offset]
    );

    _activityEnrich($rows);

    jsonSuccess([
        'filter' => ['type' => 'user', 'id' => (int)$user['id'], 'label' => $user['name']],
        'data'   => $rows,
        'meta'   => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / max(1, $limit)),
        ],
    ]);
}

/**
 * GET ?action=activity.quiz_history&quiz_id=X
 * Semua percobaan publik pada satu quiz tertentu.
 */
function activity_quiz_history(): void {
    $quizId = (int)($_GET['quiz_id'] ?? 0);
    if (!$quizId) jsonError('quiz_id diperlukan');

    $quiz = DB::one("SELECT id, title FROM quizzes WHERE id = ? AND is_published = 1", [$quizId]);
    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);

    [$page, $limit, $offset] = getPaginationParams();
    $limit = min(100, max(5, $limit));

    $total = (int)DB::one(
        "SELECT COUNT(*) AS cnt
         FROM attempts a
         INNER JOIN users u ON u.id = a.user_id
         WHERE a.quiz_id = ? AND u.is_active = 1",
        [$quizId]
    )['cnt'];

    $rows = DB::all(
        _activitySelect() . " AND a.quiz_id = ?
        ORDER BY a.completed_at DESC
        LIMIT ? OFFSET ?",
        [$quizId, $limit, $offset]
    );

    _activityEnrich($rows);

    jsonSuccess([
        'filter' => ['type' => 'quiz', 'id' => (int)$quiz['id'], 'label' => $quiz['title']],
        'data'   => $rows,
        'meta'   => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / max(1, $limit)),
        ],
    ]);
}

/**
 * GET ?action=activity.mode_history&mode=X
 * Semua percobaan publik pada satu mode tertentu.
 */
function activity_mode_history(): void {
    $allowed = ['exam', 'instant', 'end', 'challenge', 'learn'];
    $mode    = sanitizeString($_GET['mode'] ?? '');
    if (!in_array($mode, $allowed, true)) jsonError('Mode tidak valid');

    [$page, $limit, $offset] = getPaginationParams();
    $limit = min(100, max(5, $limit));

    $total = (int)DB::one(
        "SELECT COUNT(*) AS cnt
         FROM attempts a
         INNER JOIN quizzes q ON q.id = a.quiz_id
         INNER JOIN users   u ON u.id = a.user_id
         WHERE a.mode = ? AND q.is_published = 1 AND u.is_active = 1",
        [$mode]
    )['cnt'];

    $rows = DB::all(
        _activitySelect() . " AND a.mode = ?
        ORDER BY a.completed_at DESC
        LIMIT ? OFFSET ?",
        [$mode, $limit, $offset]
    );

    _activityEnrich($rows);

    $modeLabels = ['exam' => 'Ujian', 'instant' => 'Instan', 'end' => 'Akhir', 'challenge' => 'Tantangan'];

    jsonSuccess([
        'filter' => ['type' => 'mode', 'id' => $mode, 'label' => $modeLabels[$mode] ?? $mode],
        'data'   => $rows,
        'meta'   => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / max(1, $limit)),
        ],
    ]);
}

/**
 * POST ?action=activity.track
 * Rekam aktivitas klik halaman, menu, dan tombol oleh semua pengunjung (login maupun tamu), kecuali role admin.
 */
function activity_track(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = getCurrentUser();
    if ($user && ($user['role'] ?? '') === 'admin') {
        jsonSuccess(['tracked' => 0]);
    }

    $body = getJsonBody();
    $events = [];
    if (isset($body['events']) && is_array($body['events'])) {
        $events = $body['events'];
    } elseif (!empty($body)) {
        $events = [$body];
    }

    $userId = (int)($user['id'] ?? 0);
    $visitorId = (string)($body['visitor_id'] ?? ($_COOKIE['quizb_vid'] ?? ''));
    $visitorId = preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorId);
    if ($visitorId === '') {
        $visitorId = session_id() ?: bin2hex(random_bytes(12));
    }

    $tracked = recordUserActivityEvents($userId, $events, $visitorId);
    jsonSuccess(['tracked' => $tracked]);
}
