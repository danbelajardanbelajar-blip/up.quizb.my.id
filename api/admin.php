<?php
// ============================================
// api/admin.php — Admin CRUD Endpoints
// ============================================

require_once __DIR__ . '/../includes/user_activity.php';
require_once __DIR__ . '/../includes/proctoring.php';

function admin_fix_correct_answers(): void {
    requireAdmin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

    $body = getBody();
    $apply = !empty($body['apply']) && $body['apply'] === true;

    try {
        $pdo = DB::conn();

        // Cari questions yang tidak punya correct option
        $stmt = $pdo->prepare("
            SELECT q.id as question_id, q.quiz_id, COUNT(o.id) as option_count
            FROM questions q
            LEFT JOIN options o ON q.id = o.question_id
            WHERE NOT EXISTS (
                SELECT 1 FROM options o2 WHERE o2.question_id = q.id AND o2.is_correct = 1
            )
            GROUP BY q.id, q.quiz_id
            HAVING option_count > 0
        ");
        $stmt->execute();
        $questionsWithoutCorrect = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $fixed = 0;
        if ($apply && count($questionsWithoutCorrect) > 0) {
            $pdo->beginTransaction();
            try {
                $optStmt = $pdo->prepare("SELECT id FROM options WHERE question_id = ? ORDER BY order_num LIMIT 1");
                $updStmt = $pdo->prepare("UPDATE options SET is_correct = 1 WHERE id = ?");

                foreach ($questionsWithoutCorrect as $q) {
                    $optStmt->execute([$q['question_id']]);
                    $firstOptionId = $optStmt->fetchColumn();
                    if ($firstOptionId) {
                        $updStmt->execute([(int)$firstOptionId]);
                        $fixed++;
                    }
                }
                $pdo->commit();
            } catch (Throwable $txErr) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $txErr;
            }
        }

        // Verifikasi statistik
        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT q.id) as total_questions,
                   COUNT(DISTINCT CASE WHEN EXISTS(SELECT 1 FROM options o WHERE o.question_id = q.id AND o.is_correct = 1) THEN q.id END) as questions_with_correct
            FROM questions q
        ");
        $stmt->execute();
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);

        jsonSuccess([
            'message' => $apply
                ? 'Correct answers fixed successfully'
                : 'Audit selesai (dry-run). Kirim {"apply": true} jika benar-benar ingin menetapkan opsi pertama sebagai jawaban benar.',
            'dry_run' => !$apply,
            'fixed_questions' => $fixed,
            'affected_questions' => $apply ? [] : $questionsWithoutCorrect,
            'total_questions' => (int)$stats['total_questions'],
            'questions_with_correct' => (int)$stats['questions_with_correct'],
            'percentage' => $stats['total_questions'] > 0 ? round(($stats['questions_with_correct'] / $stats['total_questions']) * 100, 1) : 0
        ]);

    } catch (Throwable $e) {
        error_log('[admin_fix_correct_answers] ' . $e->getMessage());
        $msg = (defined('APP_ENV') && APP_ENV === 'development')
            ? ('Database error: ' . $e->getMessage())
            : 'Terjadi kesalahan database';
        jsonError($msg, 500);
    }
}

// ---- Quiz CRUD (Admin) ----

function admin_quiz_list(): void {
    $user = requirePengajar();
    // Izinkan limit besar untuk content tab (bulk load), default 15 untuk tab quiz biasa
    $page   = max(1, (int)($_GET['page']  ?? 1));
    $limit  = min(1000, max(1, (int)($_GET['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $search = trim($_GET['search'] ?? '');
    
    $whereConditions = [];
    $params = [];
    
    if ($user['role'] !== 'admin') {
        $whereConditions[] = "q.created_by = " . (int)$user['id'];
    }
    
    $categoryId = max(0, (int)($_GET['category_id'] ?? 0));
    if ($categoryId) {
        $whereConditions[] = 'q.category_id = ?';
        $params[] = $categoryId;
    }
    $excludeId = max(0, (int)($_GET['exclude_id'] ?? 0));
    if ($excludeId) {
        $whereConditions[] = 'q.id <> ?';
        $params[] = $excludeId;
    }

    if ($search !== '') {
        $whereConditions[] = "(q.title LIKE ? OR c.name LIKE ? OR g.name LIKE ?)";
        $like     = '%' . $search . '%';
        array_push($params, $like, $like, $like);
    }
    
    $where = count($whereConditions) > 0 ? "WHERE " . implode(" AND ", $whereConditions) : "";

    $total = (int)(DB::one(
        "SELECT COUNT(*) AS cnt
         FROM quizzes q
         LEFT JOIN categories c ON q.category_id = c.id
         LEFT JOIN category_groups g ON c.group_id = g.id
         $where",
        $params
    )['cnt'] ?? 0);

    $quizzes = DB::all(
        "SELECT q.id, q.title, q.slug, q.description, q.category_id, q.difficulty, q.time_limit,
                q.passing_score, q.is_published, q.max_attempts, q.require_camera, q.created_at,
                c.name AS category_name, g.name AS group_name,
                u.name AS creator_name,
                (SELECT COUNT(*) FROM questions WHERE quiz_id = q.id) AS question_count,
                (SELECT COUNT(*) FROM attempts  WHERE quiz_id = q.id) AS attempt_count
         FROM quizzes q
         LEFT JOIN categories c ON q.category_id = c.id
         LEFT JOIN category_groups g ON c.group_id = g.id
         LEFT JOIN users u ON q.created_by = u.id
         $where
         ORDER BY q.created_at DESC, q.id DESC
         LIMIT ? OFFSET ?",
        [...$params, $limit, $offset]
    );

    // Pastikan field numerik bertipe integer agar perbandingan JS === bekerja benar
    foreach ($quizzes as &$q) {
        $q['id']          = (int)$q['id'];
        $q['category_id'] = (int)$q['category_id'];
        $q['is_published']= (int)$q['is_published'];
        $q['time_limit']  = (int)$q['time_limit'];
        $q['passing_score'] = (int)$q['passing_score'];
    }
    unset($q);

    jsonSuccess([
        'quizzes' => $quizzes,
        'total'   => (int)$total,
        'page'    => $page,
        'limit'   => $limit
    ]);
}

function admin_quiz_create(): void {
    requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

    $body = getJsonBody();
    $title       = sanitizeString($body['title'] ?? '');
    $description = sanitizeString($body['description'] ?? '');
    $categoryId  = (int)($body['category_id'] ?? 0);
    $difficulty  = sanitizeString($body['difficulty'] ?? 'medium');
    $timeLimit   = (int)($body['time_limit'] ?? 600);
    $passingScore= (int)($body['passing_score'] ?? 60);
    $isPublished = (int)($body['is_published'] ?? 0);
    $maxAttempts = (int)($body['max_attempts'] ?? 0);
    $requireCamera = (int)($body['require_camera'] ?? 0);

    if (strlen($title) < 3) jsonError('Judul minimal 3 karakter');
    if (!in_array($difficulty, ['easy','medium','hard'])) jsonError('Difficulty tidak valid');
    if ($categoryId <= 0) jsonError('Pilih kategori');

    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($title));
    $slug = trim($slug, '-');
    if ($slug === '') $slug = 'quiz';
    // Pastikan slug unik
    $slugBase  = $slug;
    $slugCount = 1;
    while (DB::one("SELECT id FROM quizzes WHERE slug = ?", [$slug])) {
        $slug = $slugBase . '-' . $slugCount++;
    }

    $pdo = DB::conn();
    $stmt = $pdo->prepare(
        "INSERT INTO quizzes (title, slug, description, category_id, difficulty, time_limit,
                              passing_score, is_published, max_attempts, require_camera, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        $title, $slug, $description, $categoryId, $difficulty, $timeLimit,
        $passingScore, $isPublished, $maxAttempts, $requireCamera, $_SESSION['user_id']
    ]);
    $newId = $pdo->lastInsertId();

    // Update category quiz_count
    $pdo->prepare("UPDATE categories SET quiz_count = quiz_count + 1 WHERE id = ?")->execute([$categoryId]);

    $quiz = DB::one("SELECT q.*, c.name AS category_name FROM quizzes q LEFT JOIN categories c ON q.category_id = c.id WHERE q.id = ?", [$newId]);
    http_response_code(201);
    jsonSuccess($quiz, 'Quiz berhasil dibuat');
}

function admin_quiz_update(): void {
    $user = requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') jsonError('Method not allowed', 405);

    $id   = (int)($_GET['id'] ?? 0);
    $body = getJsonBody();
    if ($id <= 0) jsonError('ID tidak valid');

    $existing = DB::one("SELECT * FROM quizzes WHERE id = ?", [$id]);
    if (!$existing) jsonError('Quiz tidak ditemukan', 404);

    if ($user['role'] !== 'admin' && (int)$existing['created_by'] !== (int)$user['id']) {
        jsonError('Anda tidak memiliki akses ke kuis ini', 403);
    }

    $title       = sanitizeString($body['title'] ?? $existing['title']);
    
    // Perbarui slug berdasarkan title (atau dari payload jika dikirim)
    $rawSlug = sanitizeString($body['slug'] ?? $title);
    $slug    = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($rawSlug)), '-');
    if ($slug === '') $slug = 'quiz';
    $slugBase  = $slug;
    $slugCount = 1;
    while (DB::one("SELECT id FROM quizzes WHERE slug = ? AND id != ?", [$slug, $id])) {
        $slug = $slugBase . '-' . $slugCount++;
    }

    $description = sanitizeString($body['description'] ?? $existing['description']);
    $categoryId  = (int)($body['category_id'] ?? $existing['category_id']);
    $difficulty  = sanitizeString($body['difficulty'] ?? $existing['difficulty']);
    $timeLimit   = (int)($body['time_limit'] ?? $existing['time_limit']);
    $passingScore= (int)($body['passing_score'] ?? $existing['passing_score']);
    $isPublished = isset($body['is_published']) ? (int)$body['is_published'] : (int)$existing['is_published'];
    $maxAttempts = (int)($body['max_attempts'] ?? $existing['max_attempts']);
    $requireCamera = isset($body['require_camera']) ? (int)$body['require_camera'] : (int)$existing['require_camera'];

    DB::conn()->prepare(
        "UPDATE quizzes SET title=?, slug=?, description=?, category_id=?, difficulty=?,
                            time_limit=?, passing_score=?, is_published=?, max_attempts=?, require_camera=?,
                            updated_at=NOW()
         WHERE id=?"
    )->execute([$title, $slug, $description, $categoryId, $difficulty, $timeLimit, $passingScore, $isPublished, $maxAttempts, $requireCamera, $id]);

    // Update category counts if category changed
    if ($categoryId !== (int)$existing['category_id']) {
        $pdo = DB::conn();
        $pdo->prepare("UPDATE categories SET quiz_count = GREATEST(0, quiz_count - 1) WHERE id = ?")->execute([$existing['category_id']]);
        $pdo->prepare("UPDATE categories SET quiz_count = quiz_count + 1 WHERE id = ?")->execute([$categoryId]);
    }

    $quiz = DB::one("SELECT q.*, c.name AS category_name FROM quizzes q LEFT JOIN categories c ON q.category_id = c.id WHERE q.id = ?", [$id]);
    jsonSuccess($quiz);
}

function admin_quiz_delete(): void {
    $user = requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') jsonError('Method not allowed', 405);

    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) jsonError('ID tidak valid');

    $quiz = DB::one("SELECT * FROM quizzes WHERE id = ?", [$id]);
    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);

    if ($user['role'] !== 'admin' && (int)$quiz['created_by'] !== (int)$user['id']) {
        jsonError('Anda tidak memiliki akses ke kuis ini', 403);
    }

    // Cascade: answers → attempts → options → questions → quiz
    $pdo = DB::conn();
    $pdo->prepare("DELETE aa FROM attempt_answers aa JOIN attempts a ON aa.attempt_id = a.id WHERE a.quiz_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM attempts WHERE quiz_id = ?")->execute([$id]);
    $pdo->prepare("DELETE op FROM options op JOIN questions q ON op.question_id = q.id WHERE q.quiz_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM questions WHERE quiz_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM quizzes WHERE id = ?")->execute([$id]);
    $pdo->prepare("UPDATE categories SET quiz_count = GREATEST(0, quiz_count - 1) WHERE id = ?")->execute([$quiz['category_id']]);

    jsonSuccess(['message' => 'Quiz berhasil dihapus']);
}

// ---- Category CRUD (Admin) ----

function admin_category_list(): void {
    requirePengajar();
    $cats = DB::all(
        "SELECT id, name, slug, description, icon, color, quiz_count,
                COALESCE(group_id, 0) AS group_id
         FROM categories ORDER BY name ASC"
    );
    foreach ($cats as &$c) {
        $c['id']         = (int)$c['id'];
        $c['quiz_count'] = (int)$c['quiz_count'];
        $c['group_id']   = (int)$c['group_id'];
    }
    unset($c);
    jsonSuccess($cats);
}

function admin_category_create(): void {
    requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body = getJsonBody();

    $name    = sanitizeString($body['name'] ?? '');
    $slug    = trim(sanitizeString($body['slug'] ?? preg_replace('/[^a-z0-9]+/', '-', strtolower($name))), '-');
    if ($slug === '') $slug = 'kategori';
    $desc    = sanitizeString($body['description'] ?? '');
    $icon    = sanitizeString($body['icon'] ?? '📚');
    $color   = sanitizeString($body['color'] ?? '#6366f1');
    $groupId = isset($body['group_id']) && (int)$body['group_id'] > 0
               ? (int)$body['group_id'] : null;

    if (strlen($name) < 2) jsonError('Nama minimal 2 karakter');

    // Pastikan slug unik
    $slugBase  = $slug;
    $slugCount = 1;
    while (DB::one("SELECT id FROM categories WHERE slug = ?", [$slug])) {
        $slug = $slugBase . '-' . $slugCount++;
    }

    $pdo = DB::conn();
    $pdo->prepare("INSERT INTO categories (name, slug, description, icon, color, group_id) VALUES (?,?,?,?,?,?)")
        ->execute([$name, $slug, $desc, $icon, $color, $groupId]);
    $newId = $pdo->lastInsertId();

    $cat = DB::one(
        "SELECT id, name, slug, description, icon, color, quiz_count, COALESCE(group_id,0) AS group_id
         FROM categories WHERE id = ?", [$newId]
    );
    $cat['id']         = (int)$cat['id'];
    $cat['quiz_count'] = (int)$cat['quiz_count'];
    $cat['group_id']   = (int)$cat['group_id'];
    jsonSuccess($cat, 201);
}

function admin_category_update(): void {
    requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') jsonError('Method not allowed', 405);
    $id   = (int)($_GET['id'] ?? 0);
    $body = getJsonBody();
    if ($id <= 0) jsonError('ID tidak valid');

    $existing = DB::one("SELECT * FROM categories WHERE id = ?", [$id]);
    if (!$existing) jsonError('Kategori tidak ditemukan', 404);

    $name    = sanitizeString($body['name']  ?? $existing['name']);
    
    // Validasi & pastikan slug unik
    $rawSlug = sanitizeString($body['slug'] ?? $name);
    $slug    = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($rawSlug)), '-');
    if ($slug === '') $slug = 'kategori';
    $slugBase  = $slug;
    $slugCount = 1;
    while (DB::one("SELECT id FROM categories WHERE slug = ? AND id != ?", [$slug, $id])) {
        $slug = $slugBase . '-' . $slugCount++;
    }

    $desc    = sanitizeString($body['description'] ?? $existing['description']);
    $icon    = sanitizeString($body['icon']  ?? $existing['icon']);
    $color   = sanitizeString($body['color'] ?? $existing['color']);

    // group_id: null = tanpa rumpun, 0 atau '' = tanpa rumpun, angka positif = assign ke rumpun
    if (array_key_exists('group_id', $body)) {
        $groupId = (int)$body['group_id'] > 0 ? (int)$body['group_id'] : null;
    } else {
        $groupId = isset($existing['group_id']) && (int)$existing['group_id'] > 0
                   ? (int)$existing['group_id'] : null;
    }

    DB::conn()->prepare(
        "UPDATE categories SET name=?, slug=?, description=?, icon=?, color=?, group_id=? WHERE id=?"
    )->execute([$name, $slug, $desc, $icon, $color, $groupId, $id]);

    $cat = DB::one(
        "SELECT id, name, slug, description, icon, color, quiz_count, COALESCE(group_id,0) AS group_id
         FROM categories WHERE id = ?", [$id]
    );
    $cat['id']         = (int)$cat['id'];
    $cat['quiz_count'] = (int)$cat['quiz_count'];
    $cat['group_id']   = (int)$cat['group_id'];
    jsonSuccess($cat);
}

function admin_category_delete(): void {
    requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') jsonError('Method not allowed', 405);
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) jsonError('ID tidak valid');

    $quizCount = DB::one("SELECT COUNT(*) AS c FROM quizzes WHERE category_id = ?", [$id])['c'];
    if ($quizCount > 0) jsonError('Kategori masih memiliki quiz, hapus quiz dulu');

    DB::conn()->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);
    jsonSuccess(['message' => 'Kategori berhasil dihapus']);
}

// ---- User Management (Admin) ----

function admin_user_list(): void {
    requireAdmin();
    [$page, $limit, $offset] = getPaginationParams();

    $search = trim($_GET['search'] ?? '');
    $where  = ''; $params = [];
    if ($search !== '') {
        $where  = "WHERE (name LIKE ? OR email LIKE ?)";
        $like   = '%' . $search . '%';
        $params = [$like, $like];
    }

    $total = (int)(DB::one("SELECT COUNT(*) AS cnt FROM users $where", $params)['cnt'] ?? 0);
    $users = DB::all(
        "SELECT id, name, email, role, total_points, quizzes_taken, is_active, created_at
         FROM users $where ORDER BY created_at DESC LIMIT ? OFFSET ?",
        [...$params, $limit, $offset]
    );
    jsonSuccess(['users' => $users, 'total' => (int)$total, 'page' => $page, 'limit' => $limit]);
}

function admin_user_update(): void {
    requireAdmin();
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') jsonError('Method not allowed', 405);
    $id   = (int)($_GET['id'] ?? 0);
    $body = getJsonBody();
    if ($id <= 0) jsonError('ID tidak valid');

    $existing = DB::one("SELECT * FROM users WHERE id = ?", [$id]);
    if (!$existing) jsonError('User tidak ditemukan', 404);

    // Prevent demoting yourself
    if ($id === (int)$_SESSION['user_id'] && isset($body['role']) && $body['role'] !== 'admin') {
        jsonError('Tidak bisa mengubah role diri sendiri');
    }

    $role     = in_array($body['role'] ?? $existing['role'], ['user','admin','pengajar','pelajar'])
                 ? ($body['role'] ?? $existing['role']) : $existing['role'];
    $isActive = isset($body['is_active']) ? (int)$body['is_active'] : (int)$existing['is_active'];
    $name     = sanitizeString($body['name'] ?? $existing['name']);

    DB::conn()->prepare("UPDATE users SET name=?, role=?, is_active=? WHERE id=?")
        ->execute([$name, $role, $isActive, $id]);
    jsonSuccess(['message' => 'User berhasil diperbarui']);
}

function admin_user_delete(): void {
    requireAdmin();
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') jsonError('Method not allowed', 405);
    $id = (int)($_GET['id'] ?? 0);

    if ($id === (int)$_SESSION['user_id']) jsonError('Tidak bisa menghapus akun sendiri');

    // Foto acuan wajah dihapus lebih dulu: setelah baris user hilang, lokasi filenya tidak diketahui lagi.
    if (DB::one("SELECT id FROM users WHERE id = ?", [$id]) && !resetExamReferencePhoto($id)) {
        jsonError('Foto acuan wajah gagal dihapus, akun belum dihapus. Coba lagi.', 500);
    }

    $pdo = DB::conn();
    $pdo->prepare("DELETE aa FROM attempt_answers aa JOIN attempts a ON aa.attempt_id = a.id WHERE a.user_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM attempts WHERE user_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    jsonSuccess(['message' => 'User berhasil dihapus']);
}

function admin_user_login_as(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $admin = requireAdmin();
    $body = getBody();
    $id = isset($body['id']) ? (int)$body['id'] : 0;
    if ($id <= 0) jsonError('ID tidak valid');

    if ($admin['id'] == $id) {
        jsonError('Anda sudah login sebagai akun ini');
    }

    $targetUser = DB::one('SELECT id, name, email, role FROM users WHERE id = ?', [$id]);
    if (!$targetUser) jsonError('User tidak ditemukan');

    // Gunakan argumen is_impersonation = true
    loginUser($targetUser, true);

    jsonSuccess(['message' => 'Berhasil login sebagai ' . $targetUser['name']]);
}

function admin_user_create(): void {
    requireAdmin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

    $body     = getJsonBody();
    $name     = sanitizeString($body['name'] ?? '');
    $email    = sanitizeString($body['email'] ?? '');
    $password = (string)($body['password'] ?? '');
    $role     = in_array($body['role'] ?? 'pelajar', ['user', 'admin', 'pengajar', 'pelajar'], true)
                ? $body['role'] : 'pelajar';
    $isActive = isset($body['is_active']) ? ((int)$body['is_active'] ? 1 : 0) : 1;

    if (mb_strlen($name) < 2) jsonError('Nama minimal 2 karakter');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) jsonError('Format email tidak valid');
    if (strlen($password) < 6) jsonError('Password minimal 6 karakter');

    $exists = DB::one('SELECT id FROM users WHERE email = ?', [$email]);
    if ($exists) jsonError('Email sudah terdaftar', 409);

    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $verifiedAt = $isActive ? date('Y-m-d H:i:s') : null;

    DB::execute(
        'INSERT INTO users (name, email, password_hash, role, is_active, email_verified_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$name, $email, $hash, $role, $isActive, $verifiedAt]
    );
    $newId = (int)DB::lastId();

    try {
        DB::execute('UPDATE users SET has_onboarded = 1 WHERE id = ?', [$newId]);
    } catch (\Throwable $e) {
        // Abaikan jika kolom has_onboarded belum tersedia
    }

    jsonSuccess(['id' => $newId, 'message' => 'Akun berhasil dibuat']);
}

function admin_user_reset_password(): void {
    requireAdmin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

    $body     = getJsonBody();
    $id       = (int)($body['id'] ?? 0);
    $password = (string)($body['password'] ?? '');

    if ($id <= 0) jsonError('ID user tidak valid');
    if (strlen($password) < 6) jsonError('Password baru minimal 6 karakter');

    $target = DB::one('SELECT id, name FROM users WHERE id = ?', [$id]);
    if (!$target) jsonError('User tidak ditemukan', 404);

    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    DB::execute('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $id]);

    jsonSuccess(['message' => 'Password untuk ' . $target['name'] . ' berhasil direset']);
}

function admin_user_activities(): void {
    requireAdmin();
    ensureUserActivityLogsTable();

    $userId = (int)($_GET['user_id'] ?? 0);
    if ($userId <= 0) jsonError('ID user tidak valid');

    $target = DB::one('SELECT id, name, email, role FROM users WHERE id = ?', [$userId]);
    if (!$target) jsonError('User tidak ditemukan', 404);

    if (($target['role'] ?? '') === 'admin') {
        jsonSuccess([
            'user'    => $target,
            'data'    => [],
            'summary' => [
                'total_all'        => 0,
                'page_views'       => 0,
                'menu_clicks'      => 0,
                'button_clicks'    => 0,
                'last_activity_at' => null,
            ],
            'meta'    => [
                'total'       => 0,
                'page'        => 1,
                'limit'       => 30,
                'total_pages' => 1,
            ],
        ]);
    }

    [$page, $limit, $offset] = getPaginationParams();
    $limit  = min(100, max(10, (int)($_GET['limit'] ?? 30)));
    $offset = ($page - 1) * $limit;

    $eventType = trim((string)($_GET['event_type'] ?? 'all'));
    $search    = trim((string)($_GET['search'] ?? ''));

    $where  = ['user_id = ?'];
    $params = [$userId];

    if (in_array($eventType, ['page_view', 'menu_click', 'button_click', 'action'], true)) {
        $where[]  = 'event_type = ?';
        $params[] = $eventType;
    }

    if ($search !== '') {
        $where[]  = '(page_route LIKE ? OR target_label LIKE ? OR target_element LIKE ?)';
        $like     = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = implode(' AND ', $where);
    $total = (int)(DB::one("SELECT COUNT(*) AS cnt FROM user_activity_logs WHERE $whereSql", $params)['cnt'] ?? 0);

    $rows = DB::all(
        "SELECT id, event_type, page_route, target_label, target_element, meta_json, ip_address, created_at
         FROM user_activity_logs
         WHERE $whereSql
         ORDER BY created_at DESC, id DESC
         LIMIT ? OFFSET ?",
        [...$params, $limit, $offset]
    );

    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['meta'] = !empty($r['meta_json']) ? (json_decode($r['meta_json'], true) ?: null) : null;
        unset($r['meta_json']);
    }
    unset($r);

    $summaryRow = DB::one(
        "SELECT
            COUNT(*) AS total_all,
            SUM(CASE WHEN event_type = 'page_view' THEN 1 ELSE 0 END) AS page_views,
            SUM(CASE WHEN event_type = 'menu_click' THEN 1 ELSE 0 END) AS menu_clicks,
            SUM(CASE WHEN event_type = 'button_click' THEN 1 ELSE 0 END) AS button_clicks,
            MAX(created_at) AS last_activity_at
         FROM user_activity_logs
         WHERE user_id = ?",
        [$userId]
    );

    jsonSuccess([
        'user'    => $target,
        'data'    => $rows,
        'summary' => [
            'total_all'        => (int)($summaryRow['total_all'] ?? 0),
            'page_views'       => (int)($summaryRow['page_views'] ?? 0),
            'menu_clicks'      => (int)($summaryRow['menu_clicks'] ?? 0),
            'button_clicks'    => (int)($summaryRow['button_clicks'] ?? 0),
            'last_activity_at' => $summaryRow['last_activity_at'] ?? null,
        ],
        'meta'    => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => max(1, (int)ceil($total / max(1, $limit))),
        ],
    ]);
}

function admin_activity_track_list(): void {
    requireAdmin();
    ensureUserActivityLogsTable();

    [$page, $limit, $offset] = getPaginationParams();
    $limit  = min(100, max(10, (int)($_GET['limit'] ?? 30)));
    $offset = ($page - 1) * $limit;

    $eventType = trim((string)($_GET['event_type'] ?? 'all'));
    $userType  = trim((string)($_GET['user_type'] ?? 'all'));
    $search    = trim((string)($_GET['search'] ?? ''));
    $route     = trim((string)($_GET['route'] ?? ''));
    $date      = trim((string)($_GET['date'] ?? ''));
    $userId    = (int)($_GET['user_id'] ?? 0);

    $where  = ["COALESCE(u.role, '') <> 'admin'"];
    $params = [];

    if ($userId > 0) {
        $where[]  = 'l.user_id = ?';
        $params[] = $userId;
    }
    if ($userType === 'registered') {
        $where[] = 'l.user_id > 0';
    } elseif ($userType === 'guest') {
        $where[] = 'l.user_id = 0';
    }
    if (in_array($eventType, ['page_view', 'menu_click', 'button_click', 'action'], true)) {
        $where[]  = 'l.event_type = ?';
        $params[] = $eventType;
    }
    if ($route !== '') {
        $where[]  = 'l.page_route = ?';
        $params[] = $route;
    }
    if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $where[]  = 'DATE(l.created_at) = ?';
        $params[] = $date;
    }
    if ($search !== '') {
        $where[]  = '(u.name LIKE ? OR u.email LIKE ? OR l.visitor_id LIKE ? OR l.ip_address LIKE ? OR l.page_route LIKE ? OR l.target_label LIKE ? OR l.target_element LIKE ?)';
        $like     = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
    }

    $whereSql = implode(' AND ', $where);
    $total = (int)(DB::one(
        "SELECT COUNT(*) AS cnt
         FROM user_activity_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE $whereSql",
        $params
    )['cnt'] ?? 0);

    $rows = DB::all(
        "SELECT l.id, l.user_id, l.visitor_id, l.event_type, l.page_route, l.target_label, l.target_element,
                l.meta_json, l.ip_address, l.created_at,
                COALESCE(u.name, IF(l.user_id > 0, CONCAT('User #', l.user_id), CONCAT('Tamu ', COALESCE(NULLIF(LEFT(l.visitor_id, 8), ''), l.ip_address, 'anon')))) AS user_name,
                COALESCE(u.email, IF(l.user_id > 0, '', 'Pengunjung Tidak Login')) AS user_email,
                COALESCE(u.role, IF(l.user_id > 0, 'user', 'guest')) AS user_role
         FROM user_activity_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE $whereSql
         ORDER BY l.created_at DESC, l.id DESC
         LIMIT ? OFFSET ?",
        [...$params, $limit, $offset]
    );

    foreach ($rows as &$r) {
        $r['id']      = (int)$r['id'];
        $r['user_id'] = (int)$r['user_id'];
        $r['meta']    = !empty($r['meta_json']) ? (json_decode($r['meta_json'], true) ?: null) : null;
        unset($r['meta_json']);
    }
    unset($r);

    $summaryRow = DB::one(
        "SELECT
            COUNT(*) AS total_all,
            SUM(CASE WHEN l.event_type = 'page_view' THEN 1 ELSE 0 END) AS page_views,
            SUM(CASE WHEN l.event_type = 'menu_click' THEN 1 ELSE 0 END) AS menu_clicks,
            SUM(CASE WHEN l.event_type = 'button_click' THEN 1 ELSE 0 END) AS button_clicks,
            COUNT(DISTINCT CASE
                WHEN l.user_id > 0 THEN CONCAT('u:', l.user_id)
                WHEN l.visitor_id <> '' THEN CONCAT('v:', l.visitor_id)
                ELSE CONCAT('ip:', l.ip_address)
            END) AS unique_users,
            SUM(CASE WHEN DATE(l.created_at) = CURDATE() THEN 1 ELSE 0 END) AS today_count
         FROM user_activity_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE COALESCE(u.role, '') <> 'admin'"
    );

    $topPages = DB::all(
        "SELECT l.page_route, COUNT(*) AS hits
         FROM user_activity_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE l.event_type = 'page_view' AND l.page_route <> '' AND COALESCE(u.role, '') <> 'admin'
         GROUP BY l.page_route
         ORDER BY hits DESC
         LIMIT 5"
    );
    foreach ($topPages as &$tp) { $tp['hits'] = (int)$tp['hits']; }
    unset($tp);

    $topClicks = DB::all(
        "SELECT l.target_label, l.event_type, COUNT(*) AS hits
         FROM user_activity_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE l.event_type IN ('menu_click', 'button_click') AND l.target_label <> '' AND COALESCE(u.role, '') <> 'admin'
         GROUP BY l.target_label, l.event_type
         ORDER BY hits DESC
         LIMIT 5"
    );
    foreach ($topClicks as &$tc) { $tc['hits'] = (int)$tc['hits']; }
    unset($tc);

    jsonSuccess([
        'data'       => $rows,
        'summary'    => [
            'total_all'     => (int)($summaryRow['total_all'] ?? 0),
            'page_views'    => (int)($summaryRow['page_views'] ?? 0),
            'menu_clicks'   => (int)($summaryRow['menu_clicks'] ?? 0),
            'button_clicks' => (int)($summaryRow['button_clicks'] ?? 0),
            'unique_users'  => (int)($summaryRow['unique_users'] ?? 0),
            'today_count'   => (int)($summaryRow['today_count'] ?? 0),
        ],
        'top_pages'  => $topPages,
        'top_clicks' => $topClicks,
        'meta'       => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => max(1, (int)ceil($total / max(1, $limit))),
        ],
    ]);
}

// ---- Platform Statistics ----

function admin_stats(): void {
    requireAdmin();
    $pdo = DB::conn();

    // Helper untuk SELECT COUNT(*) dengan alias konsisten
    $count = function (string $sql, array $params = []): int {
        try {
            $row = DB::one($sql, $params);
            return (int)($row['cnt'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    };

    $avgRow = DB::one("SELECT AVG(score) AS avg_score FROM attempts WHERE completed_at IS NOT NULL");

    $stats = [
        'total_users'       => $count("SELECT COUNT(*) AS cnt FROM users"),
        'total_quizzes'     => $count("SELECT COUNT(*) AS cnt FROM quizzes"),
        'total_attempts'    => $count("SELECT COUNT(*) AS cnt FROM attempts"),
        'total_questions'   => $count("SELECT COUNT(*) AS cnt FROM questions"),
        'total_categories'  => $count("SELECT COUNT(*) AS cnt FROM categories"),
        'total_classes'     => $count("SELECT COUNT(*) AS cnt FROM classes"),
        'total_assignments' => $count("SELECT COUNT(*) AS cnt FROM assignments"),
        'published_quizzes' => $count("SELECT COUNT(*) AS cnt FROM quizzes WHERE is_published=1"),
        'active_users'      => $count("SELECT COUNT(*) AS cnt FROM users WHERE is_active=1"),
        'pengajar_count'    => $count("SELECT COUNT(*) AS cnt FROM users WHERE role='pengajar'"),
        'pelajar_count'     => $count("SELECT COUNT(*) AS cnt FROM users WHERE role IN ('pelajar','user')"),
        'avg_score'         => round((float)($avgRow['avg_score'] ?? 0), 1),
        'recent_attempts'   => DB::all(
            "SELECT a.id, COALESCE(NULLIF(a.player_name, ''), u.name) AS user_name, q.title AS quiz_title, a.score, a.completed_at
             FROM attempts a
             JOIN users u ON a.user_id = u.id
             JOIN quizzes q ON a.quiz_id = q.id
             WHERE a.completed_at IS NOT NULL
             ORDER BY a.completed_at DESC LIMIT 10"
        ),
        'top_quizzes' => DB::all(
            "SELECT q.id, q.title, COUNT(a.id) AS attempt_count, AVG(a.score) AS avg_score
             FROM quizzes q LEFT JOIN attempts a ON q.id = a.quiz_id
             GROUP BY q.id ORDER BY attempt_count DESC LIMIT 5"
        ),
        'users_by_role' => DB::all(
            "SELECT role, COUNT(*) AS count FROM users GROUP BY role ORDER BY count DESC"
        ),
    ];

    jsonSuccess($stats);
}

// ============================================
// GROUP (RUMPUN) ENDPOINTS
// ============================================

function admin_group_list(): void {
    requirePengajar();
    $groups = DB::all(
        "SELECT g.id, g.name, g.icon, g.color, g.description, g.order_num,
                COUNT(c.id) AS category_count
         FROM category_groups g
         LEFT JOIN categories c ON c.group_id = g.id
         GROUP BY g.id
         ORDER BY g.order_num, g.id"
    );
    foreach ($groups as &$g) {
        $g['id']             = (int)$g['id'];
        $g['order_num']      = (int)$g['order_num'];
        $g['category_count'] = (int)$g['category_count'];
        $g['categories']     = DB::all(
            "SELECT id, name, slug, icon, color, quiz_count, group_id
             FROM categories WHERE group_id = ? ORDER BY name",
            [$g['id']]
        );
        foreach ($g['categories'] as &$c) {
            $c['id']         = (int)$c['id'];
            $c['quiz_count'] = (int)($c['quiz_count'] ?? 0);
            $c['group_id']   = (int)$c['group_id'];
        }
        unset($c);
    }
    unset($g);

    $allCategories = DB::all(
        "SELECT id, name, icon, color, COALESCE(group_id, 0) AS group_id
         FROM categories ORDER BY name"
    );
    foreach ($allCategories as &$c) {
        $c['id']       = (int)$c['id'];
        $c['group_id'] = (int)$c['group_id'];
    }
    unset($c);

    jsonSuccess(['groups' => $groups, 'all_categories' => $allCategories]);
}

function admin_group_create(): void {
    requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body     = getJsonBody();
    $name     = sanitizeString($body['name']        ?? '');
    $icon     = sanitizeString($body['icon']        ?? '📚');
    $color    = sanitizeString($body['color']       ?? '#6366f1');
    $desc     = sanitizeString($body['description'] ?? '');
    $orderNum = (int)($body['order_num']            ?? 0);
    if (strlen($name) < 2) jsonError('Nama rumpun minimal 2 karakter');
    DB::execute(
        "INSERT INTO category_groups (name, icon, color, description, order_num) VALUES (?,?,?,?,?)",
        [$name, $icon, $color, $desc, $orderNum]
    );
    $id = (int)DB::lastId();
    jsonSuccess(DB::one("SELECT * FROM category_groups WHERE id = ?", [$id]), 201);
}

function admin_group_update(): void {
    requirePengajar();
    $id = (int)($_GET['id'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') jsonError('Method not allowed', 405);
    if ($id <= 0) jsonError('ID tidak valid');
    $body     = getJsonBody();
    $name     = sanitizeString($body['name']        ?? '');
    $icon     = sanitizeString($body['icon']        ?? '📚');
    $color    = sanitizeString($body['color']       ?? '#6366f1');
    $desc     = sanitizeString($body['description'] ?? '');
    $orderNum = (int)($body['order_num']            ?? 0);
    if (strlen($name) < 2) jsonError('Nama rumpun minimal 2 karakter');
    DB::execute(
        "UPDATE category_groups SET name=?, icon=?, color=?, description=?, order_num=? WHERE id=?",
        [$name, $icon, $color, $desc, $orderNum, $id]
    );
    jsonSuccess(DB::one("SELECT * FROM category_groups WHERE id = ?", [$id]));
}

function admin_group_delete(): void {
    requirePengajar();
    $id = (int)($_GET['id'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') jsonError('Method not allowed', 405);
    if ($id <= 0) jsonError('ID tidak valid');
    DB::execute("UPDATE categories SET group_id = NULL WHERE group_id = ?", [$id]);
    DB::execute("DELETE FROM category_groups WHERE id = ?", [$id]);
    jsonSuccess(['message' => 'Rumpun berhasil dihapus']);
}

function admin_group_assign(): void {
    requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body        = getJsonBody();
    $groupId     = (int)($body['group_id']    ?? 0);
    $rawCatIds   = $body['category_ids'] ?? [];
    if (!is_array($rawCatIds)) jsonError('category_ids harus berupa array');
    $categoryIds = array_values(array_filter(array_map('intval', $rawCatIds), fn($cid) => $cid > 0));
    if ($groupId <= 0) jsonError('group_id tidak valid');
    if (!DB::one("SELECT id FROM category_groups WHERE id = ?", [$groupId])) {
        jsonError('Rumpun tidak ditemukan', 404);
    }
    // Lepas semua kategori dari rumpun ini dulu
    DB::execute("UPDATE categories SET group_id = NULL WHERE group_id = ?", [$groupId]);
    // Assign yang baru
    if (!empty($categoryIds)) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
        DB::execute(
            "UPDATE categories SET group_id = ? WHERE id IN ($placeholders)",
            array_merge([$groupId], $categoryIds)
        );
    }
    jsonSuccess(['message' => 'Kategori berhasil diperbarui', 'assigned' => count($categoryIds)]);
}

// ============================================
// REVIEW SOAL — Admin & Pengajar
// ============================================

function admin_review_soal(): void {
    requirePengajar(); // admin + pengajar
    try {
        // Statistik per quiz
        $quizStats = DB::all(
            "SELECT
                q.id,
                q.title,
                q.difficulty,
                COUNT(DISTINCT a.id)          AS total_plays,
                COALESCE(SUM(a.correct_count), 0) AS total_correct,
                COALESCE(AVG(a.score), 0)     AS avg_score
             FROM quizzes q
             LEFT JOIN attempts a ON a.quiz_id = q.id
             WHERE q.is_published = 1
             GROUP BY q.id, q.title, q.difficulty
             ORDER BY total_plays DESC"
        );

        // Jawaban salah per quiz dari attempt_answers
        $wrongRows = DB::all(
            "SELECT
                a.quiz_id,
                SUM(CASE WHEN aa.option_id IS NOT NULL AND aa.is_correct = 0 THEN 1 ELSE 0 END) AS wrong_count,
                SUM(CASE WHEN aa.option_id IS NOT NULL THEN 1 ELSE 0 END)                        AS total_answered
             FROM attempt_answers aa
             JOIN attempts a ON aa.attempt_id = a.id
             GROUP BY a.quiz_id"
        );
        $wrongMap = [];
        foreach ($wrongRows as $r) {
            $wrongMap[(int)$r['quiz_id']] = [
                'wrong'    => (int)$r['wrong_count'],
                'answered' => (int)$r['total_answered'],
            ];
        }

        $result = [];
        foreach ($quizStats as $q) {
            $id  = (int)$q['id'];
            $avg = round((float)$q['avg_score'], 1);
            $w   = $wrongMap[$id] ?? ['wrong' => 0, 'answered' => 0];

            $errorPct  = $w['answered'] > 0 ? round(($w['wrong'] / $w['answered']) * 100, 1) : 0;
            $diffRatio = $w['answered'] > 0 ? round($w['wrong'] / $w['answered'], 3) : 0;

            if ($avg >= 80)     $diffLabel = 'Mudah';
            elseif ($avg >= 50) $diffLabel = 'Sedang';
            else                $diffLabel = 'Sulit';

            $result[] = [
                'id'               => $id,
                'title'            => $q['title'],
                'difficulty'       => $q['difficulty'],
                'total_plays'      => (int)$q['total_plays'],
                'total_correct'    => (int)$q['total_correct'],
                'total_wrong'      => $w['wrong'],
                'total_answered'   => $w['answered'],
                'avg_score'        => $avg,
                'error_pct'        => $errorPct,
                'difficulty_ratio' => $diffRatio,
                'difficulty_label' => $diffLabel,
            ];
        }

        jsonSuccess($result);
    } catch (Throwable $e) {
        error_log('[admin.review_soal] ' . $e->__toString());
        jsonError('Terjadi kesalahan server', 500);
    }
}

function admin_user_history(): void {
    requireAdmin();
    $userId = (int)($_GET['user_id'] ?? 0);
    if (!$userId) jsonError('User ID diperlukan');

    [$page, $limit, $offset] = getPaginationParams();
    $limit = min(20, max(1, $limit));

    $total = (int)(DB::one(
        "SELECT COUNT(*) AS cnt FROM attempts WHERE user_id = ?", [$userId]
    )['cnt'] ?? 0);

    $rows = DB::all(
        "SELECT a.id, a.score, a.correct_count, a.time_taken, a.completed_at, a.mode,
                q.title AS quiz_title
         FROM attempts a
         JOIN quizzes q ON a.quiz_id = q.id
         WHERE a.user_id = ?
         ORDER BY a.completed_at DESC
         LIMIT ? OFFSET ?",
        [$userId, $limit, $offset]
    );

    foreach ($rows as &$r) {
        $r['score']         = (int)$r['score'];
        $r['correct_count'] = (int)$r['correct_count'];
        $r['time_taken']    = (int)$r['time_taken'];
    }
    unset($r);

    jsonPaginated($rows, $total, $page, $limit);
}

function admin_quiz_attempts(): void {
    $user = requirePengajar();
    $quizId = (int)($_GET['quiz_id'] ?? 0);
    if (!$quizId) jsonError('Quiz ID diperlukan');

    $quiz = DB::one("SELECT id, created_by FROM quizzes WHERE id = ?", [$quizId]);
    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);
    if ($user['role'] !== 'admin' && (int)$quiz['created_by'] !== (int)$user['id']) {
        jsonError('Akses ditolak', 403);
    }

    [$page, $limit, $offset] = getPaginationParams();
    $limit = min(10, max(1, $limit));

    $total = (int)(DB::one(
        "SELECT COUNT(*) AS cnt FROM attempts WHERE quiz_id = ?", [$quizId]
    )['cnt'] ?? 0);

    $rows = DB::all(
        "SELECT a.id, a.score, a.correct_count, a.time_taken, a.completed_at, a.mode,
                COALESCE(NULLIF(a.player_name, ''), u.name) AS user_name, u.is_active
         FROM attempts a
         JOIN users u ON a.user_id = u.id
         WHERE a.quiz_id = ?
         ORDER BY a.completed_at DESC
         LIMIT ? OFFSET ?",
        [$quizId, $limit, $offset]
    );

    foreach ($rows as &$r) {
        $r['is_anon']       = !(bool)(int)$r['is_active'];
        $r['score']         = (int)$r['score'];
        $r['correct_count'] = (int)$r['correct_count'];
        $r['time_taken']    = (int)$r['time_taken'];
        unset($r['is_active']);
    }
    unset($r);

    jsonPaginated($rows, $total, $page, $limit);
}

// ============================================
// Export Quiz — Download Soal Lengkap
// ============================================

function admin_quiz_export(): void {
    requireAdmin();

    $quizId = (int)($_GET['id'] ?? 0);
    if ($quizId <= 0) jsonError('Quiz ID diperlukan', 400);

    // Ambil data quiz
    $quiz = DB::one(
        "SELECT q.id, q.title, q.description, q.difficulty, q.time_limit, q.passing_score,
                q.total_questions, c.name AS category_name
         FROM quizzes q
         LEFT JOIN categories c ON q.category_id = c.id
         WHERE q.id = ?",
        [$quizId]
    );

    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);

    // Ambil semua soal beserta opsinya
    $questions = DB::all(
        "SELECT q.id, q.question_text, q.type, q.points, q.explanation, q.order_num
         FROM questions q
         WHERE q.quiz_id = ?
         ORDER BY q.order_num ASC",
        [$quizId]
    );

    // Dekode HTML entities untuk setiap soal
    foreach ($questions as &$q) {
        $q['question_text'] = html_entity_decode($q['question_text'], ENT_QUOTES, 'UTF-8');
        $q['explanation'] = html_entity_decode($q['explanation'] ?? '', ENT_QUOTES, 'UTF-8');

        // Ambil opsi untuk soal ini
        $options = DB::all(
            "SELECT id, option_text, is_correct, order_num
             FROM options
             WHERE question_id = ?
             ORDER BY order_num ASC",
            [$q['id']]
        );

        // Dekode HTML entities untuk opsi
        foreach ($options as &$opt) {
            $opt['option_text'] = html_entity_decode($opt['option_text'], ENT_QUOTES, 'UTF-8');
            $opt['is_correct'] = (bool)(int)$opt['is_correct'];
        }
        unset($opt);

        // Tambahkan label A/B/C/D/E/F
        $labels = ['A', 'B', 'C', 'D', 'E', 'F'];
        foreach ($options as $idx => &$opt) {
            $opt['label'] = $labels[$idx] ?? chr(65 + $idx);
        }
        unset($opt);

        $q['options'] = $options;
        $q['question_number'] = (int)$q['order_num'];
    }
    unset($q);

    // Kelompokkan data untuk response
    $exportData = [
        'quiz' => [
            'id' => (int)$quiz['id'],
            'title' => $quiz['title'],
            'description' => $quiz['description'],
            'category_name' => $quiz['category_name'],
            'difficulty' => $quiz['difficulty'],
            'time_limit' => (int)$quiz['time_limit'],
            'passing_score' => (int)$quiz['passing_score'],
            'total_questions' => count($questions),
        ],
        'questions' => $questions,
        'exported_at' => date('Y-m-d H:i:s'),
    ];

    jsonSuccess($exportData);
}

// ============================================
// STATISTIK PER SOAL (ANALISIS SOAL)
// ============================================

function admin_question_stats(): void {
    requirePengajar(); // admin + pengajar

    $quizId = isset($_GET['quiz_id']) ? (int)$_GET['quiz_id'] : 0;
    
    try {
        $whereClause = "qz.is_published = 1";
        $params = [];
        
        if ($quizId > 0) {
            $whereClause .= " AND qz.id = ?";
            $params[] = $quizId;
        }

        $stats = DB::all(
            "SELECT 
                q.id AS question_id,
                q.question_text,
                qz.title AS quiz_title,
                q.type AS question_type,
                SUM(CASE WHEN aa.option_id IS NOT NULL THEN 1 ELSE 0 END) AS total_answered,
                SUM(CASE WHEN aa.option_id IS NOT NULL AND aa.is_correct = 0 THEN 1 ELSE 0 END) AS wrong_count,
                SUM(CASE WHEN aa.option_id IS NOT NULL AND aa.is_correct = 1 THEN 1 ELSE 0 END) AS correct_count
             FROM questions q
             JOIN quizzes qz ON q.quiz_id = qz.id
             LEFT JOIN attempt_answers aa ON aa.question_id = q.id
             WHERE $whereClause
             GROUP BY q.id, q.question_text, qz.title, q.type
             ORDER BY wrong_count DESC, total_answered DESC",
            $params
        );

        $result = [];
        foreach ($stats as $row) {
            $total = (int)$row['total_answered'];
            $wrong = (int)$row['wrong_count'];
            $result[] = [
                'question_id'    => (int)$row['question_id'],
                'question_text'  => mb_strimwidth(strip_tags($row['question_text']), 0, 80, "..."), // Limit text length for table
                'quiz_title'     => $row['quiz_title'],
                'question_type'  => $row['question_type'],
                'total_answered' => $total,
                'wrong_count'    => $wrong,
                'correct_count'  => (int)$row['correct_count'],
                'error_pct'      => $total > 0 ? round(($wrong / $total) * 100, 1) : 0,
            ];
        }

        jsonSuccess(['data' => $result]);
    } catch (\Throwable $e) {
        error_log('[admin.question_stats] ' . $e->__toString());
        jsonError('Terjadi kesalahan server', 500);
    }
}

// ============================================
// PROCTORING
// ============================================

function admin_quiz_duplicate(): void {
    $user = requirePengajar();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body = getJsonBody();
    $quizId = (int)($body['id'] ?? 0);
    if ($quizId <= 0) jsonError('Invalid quiz ID');

    $orig = DB::one("SELECT * FROM quizzes WHERE id = ?", [$quizId]);
    if (!$orig) jsonError('Quiz not found', 404);
    if ($user['role'] !== 'admin' && (int)$orig['created_by'] !== (int)$user['id']) {
        jsonError('Akses ditolak', 403);
    }

    $newTitle = $orig['title'] . " (Copy)";
    $baseSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower($newTitle));
    $baseSlug = trim($baseSlug, '-');
    if (!$baseSlug) $baseSlug = 'quiz';
    $slug = $baseSlug;
    $count = 1;
    while (DB::one("SELECT id FROM quizzes WHERE slug = ?", [$slug])) {
        $slug = $baseSlug . '-' . $count;
        $count++;
    }

    DB::execute(
        "INSERT INTO quizzes (title, slug, description, difficulty, time_limit, passing_score, is_published, category_id, require_camera, max_attempts, created_by) 
         VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)",
        [
            $newTitle, $slug, $orig['description'], $orig['difficulty'], 
            $orig['time_limit'], $orig['passing_score'], $orig['category_id'], 
            $orig['require_camera'], $orig['max_attempts'], $_SESSION['user_id']
        ]
    );
    $newQuizId = (int)DB::lastId();

    $questions = DB::all("SELECT * FROM questions WHERE quiz_id = ?", [$quizId]);
    foreach ($questions as $q) {
        DB::execute(
            "INSERT INTO questions (quiz_id, question_text, type, points, explanation, order_num) 
             VALUES (?, ?, ?, ?, ?, ?)",
            [
                $newQuizId, $q['question_text'], $q['type'], $q['points'], $q['explanation'], $q['order_num']
            ]
        );
        $newQuestionId = (int)DB::lastId();
        recordEventIp('question', $newQuestionId);

        $options = DB::all("SELECT * FROM options WHERE question_id = ?", [$q['id']]);
        foreach ($options as $opt) {
            DB::execute(
                "INSERT INTO options (question_id, option_text, is_correct, order_num) VALUES (?, ?, ?, ?)",
                [$newQuestionId, $opt['option_text'], $opt['is_correct'], $opt['order_num']]
            );
        }
    }

    DB::execute(
        "UPDATE quizzes SET total_questions = ? WHERE id = ?",
        [count($questions), $newQuizId]
    );
    if (!empty($orig['category_id'])) {
        DB::execute("UPDATE categories SET quiz_count = quiz_count + 1 WHERE id = ?", [$orig['category_id']]);
    }

    jsonResponse(['success' => true, 'message' => 'Quiz berhasil diduplikasi', 'new_quiz_id' => $newQuizId]);
}

function admin_live_challenges(): void {
    requireAdmin();
    
    // Auto-complete stale challenges that got stuck in "playing" state
    // A challenge is considered stale if it's been playing longer than its time_limit + 15 mins
    // Or if time_limit is 0 (no limit), we assume 120 mins (2 hours) as the absolute maximum.
    DB::execute("
        UPDATE challenges c
        INNER JOIN quizzes q ON q.id = c.quiz_id
        SET c.status = 'completed'
        WHERE c.status = 'playing' 
          AND c.start_time IS NOT NULL 
          AND c.start_time < DATE_SUB(NOW(), INTERVAL IF(q.time_limit > 0, q.time_limit + 15, 120) MINUTE)
    ");

    // Live Challenges
    $playing = DB::all("SELECT c.id, c.quiz_id, c.status, c.created_at, c.start_time, q.title AS quiz_title 
        FROM challenges c 
        INNER JOIN quizzes q ON q.id = c.quiz_id 
        WHERE c.status = 'playing' ORDER BY c.start_time DESC");
    
    foreach ($playing as &$p) {
        $parts = DB::all("SELECT cp.user_id, cp.is_host, cp.status, cp.progress, cp.score_final, cp.time_taken, u.name 
            FROM challenge_participants cp 
            INNER JOIN users u ON u.id = cp.user_id 
            WHERE cp.challenge_id = ?", [$p['id']]);
        
        foreach ($parts as &$participant) {
            $participant['progress_data'] = $participant['progress'] ? json_decode($participant['progress'], true) : null;
            unset($participant['progress']);
            $lastPing = $participant['progress_data']['last_ping'] ?? 0;
            $participant['disconnected'] = ($lastPing > 0 && (time() - $lastPing) > 10) ? true : false;
        }
        unset($participant);
        $p['participants'] = $parts;
    }
    unset($p);

    // History (Completed) Challenges
    $history = DB::all("SELECT c.id, c.quiz_id, c.status, c.created_at, c.start_time,
            COALESCE(
                (SELECT MAX(att.completed_at) FROM challenge_participants cp JOIN attempts att ON att.id = cp.attempt_id WHERE cp.challenge_id = c.id),
                (SELECT MAX(cp.created_at) FROM challenge_participants cp WHERE cp.challenge_id = c.id),
                c.start_time,
                c.created_at
            ) AS finished_at,
            q.title AS quiz_title 
        FROM challenges c 
        INNER JOIN quizzes q ON q.id = c.quiz_id 
        WHERE c.status = 'completed' 
        ORDER BY finished_at DESC LIMIT 12");
        
    foreach ($history as &$h) {
        $hParts = DB::all("SELECT cp.user_id, cp.is_host, cp.status, cp.score_final, cp.time_taken, u.name 
            FROM challenge_participants cp 
            INNER JOIN users u ON u.id = cp.user_id 
            WHERE cp.challenge_id = ?", [$h['id']]);
        $h['participants'] = $hParts;
    }
    unset($h);

    jsonSuccess([
        'live' => $playing,
        'history' => $history
    ]);
}

