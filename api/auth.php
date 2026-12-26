<?php
// ============================================
// api/auth.php — Auth Endpoints
// ============================================

// mailer.php di-load hanya saat dibutuhkan (register / resend / verify)
// agar tidak menyebabkan 500 pada endpoint lain jika PHPMailer belum ada.

function auth_login(): void {
    ensureHasOnboardedColumnExists();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

    $body  = getBody();
    $email = sanitizeString($body['email'] ?? '');
    $pass  = $body['password'] ?? '';

    if (!$email || !$pass) jsonError('Email dan password wajib diisi');

    // Rate limiting (session-based with 15-minute TTL window)
    $key = 'login_attempts_' . md5($email);
    $tsKey = 'login_attempts_ts_' . md5($email);
    $now = time();
    if (empty($_SESSION[$tsKey]) || ($now - (int)$_SESSION[$tsKey]) > 900) {
        $_SESSION[$key] = 0;
        $_SESSION[$tsKey] = $now;
    }
    $_SESSION[$key] = ($_SESSION[$key] ?? 0) + 1;
    if ($_SESSION[$key] > 10) {
        jsonError('Terlalu banyak percobaan login. Coba lagi dalam 15 menit.', 429);
    }

    $user = DB::one(
        'SELECT id, name, email, password_hash, role, is_active, email_verified_at, has_onboarded FROM users WHERE email = ?',
        [$email]
    );

    if (!$user || !password_verify($pass, $user['password_hash'])) {
        jsonError('Email atau password salah', 401);
    }

    // Akun belum verifikasi email
    if (!$user['is_active'] && empty($user['email_verified_at'])) {
        jsonError('Akun belum diverifikasi. Silakan cek email kamu untuk link konfirmasi.', 403);
    }

    if (!$user['is_active']) jsonError('Akun dinonaktifkan', 403);

    unset($_SESSION[$key]);
    loginUser($user);

    jsonSuccess([
        'id'         => (int)$user['id'],
        'name'       => $user['name'],
        'email'      => $user['email'],
        'role'       => $user['role'],
        'has_onboarded' => (bool)$user['has_onboarded'],
        'csrf_token' => generateCsrfToken(),
    ], 'Login berhasil');
}

function includeMailer(): void {
    $mailerPath = __DIR__ . '/../includes/mailer.php';
    if (!file_exists($mailerPath)) {
        error_log('[Auth] Mailer helper tidak ditemukan: ' . $mailerPath);
        jsonError('Mailer library tidak tersedia. Hubungi administrator.', 500);
    }
    try {
        require_once $mailerPath;
    } catch (\Throwable $e) {
        error_log('[Auth] Gagal memuat mailer: ' . $e->getMessage());
        jsonError('Mailer library tidak tersedia. Hubungi administrator.', 500);
    }
}

function auth_register(): void {
    ensureHasOnboardedColumnExists();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    includeMailer();

    $body  = getBody();
    $name  = sanitizeString($body['name']  ?? '');
    $email = sanitizeString($body['email'] ?? '');
    $pass  = $body['password'] ?? '';

    if (!$name || !$email || !$pass) jsonError('Semua field wajib diisi');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) jsonError('Format email tidak valid');
    if (strlen($pass) < 6) jsonError('Password minimal 6 karakter');
    if (strlen($name) < 2) jsonError('Nama minimal 2 karakter');

    $exists = DB::one('SELECT id FROM users WHERE email = ?', [$email]);
    if ($exists) jsonError('Email sudah terdaftar', 409);

    // Generate token verifikasi (32 bytes = 64 karakter hex)
    $token     = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);   // simpan hash-nya di DB

    $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
    DB::execute(
        'INSERT INTO users (name, email, password_hash, is_active, email_verification_token) VALUES (?, ?, ?, 0, ?)',
        [$name, $email, $hash, $tokenHash]
    );
    recordEventIp('user', (int)DB::lastId());

    // Kirim email konfirmasi
    try {
        sendVerificationEmail($email, $name, $token);
    } catch (\Throwable $e) {
        // Jika gagal kirim email, hapus user agar bisa daftar ulang
        DB::execute('DELETE FROM users WHERE email = ?', [$email]);
        error_log('[Register] Gagal kirim email ke ' . $email . ': ' . $e->getMessage());
        jsonError('Gagal mengirim email konfirmasi. Periksa koneksi server atau coba lagi.', 500);
    }

    jsonSuccess([
        'email_sent' => true,
        'email'      => $email,
        'message'    => 'Registrasi berhasil! Cek email kamu untuk link konfirmasi.',
    ], 'Registrasi berhasil');
}

function auth_logout(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = getCurrentUser();
    $body = getBody();
    $token = trim((string)($body['fcm_token'] ?? $_SESSION['fcm_token'] ?? ''));
    if ($user && $token !== '') revokeFcmToken((int)$user['id'], $token);
    logoutUser();
    jsonSuccess(null, 'Logout berhasil');
}

function auth_me(): void {
    ensureHasOnboardedColumnExists();
    $user = getCurrentUser();
    if (!$user) jsonError('Tidak login', 401);

    $data = DB::one(
        'SELECT id, name, email, role, avatar, total_points, quizzes_taken,
                quiz_questions_limit, shuffle_questions, shuffle_options, created_at, has_onboarded
         FROM users WHERE id = ?',
        [$user['id']]
    );
    $data['quiz_questions_limit'] = (int)($data['quiz_questions_limit'] ?? 10);
    $data['shuffle_questions']    = (bool)(int)($data['shuffle_questions'] ?? 1);
    $data['shuffle_options']      = (bool)(int)($data['shuffle_options']   ?? 1);
    $data['has_onboarded']        = (bool)(int)($data['has_onboarded']     ?? 1);
    $data['csrf'] = generateCsrfToken();
    
    startSecureSession();
    $_SESSION['user_name'] = $data['name'];
    $_SESSION['user_role'] = $data['role'];
    $data['is_impersonating'] = !empty($_SESSION['impersonate_original_admin']);
    
    jsonSuccess($data);
}

function auth_stop_impersonating(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    startSecureSession();
    if (!empty($_SESSION['impersonate_original_admin'])) {
        $adminId = $_SESSION['impersonate_original_admin'];
        $admin = DB::one('SELECT id, name, email, role, has_onboarded FROM users WHERE id = ?', [$adminId]);
        if ($admin) {
            loginUser($admin);
            jsonSuccess(['message' => 'Kembali ke sesi admin']);
        }
    }
    jsonError('Sesi impersonasi tidak ditemukan');
}

function auth_update_settings(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();

    $body  = getBody();
    $limit            = isset($body['quiz_questions_limit']) ? (int)$body['quiz_questions_limit'] : null;
    $shuffleQuestions = isset($body['shuffle_questions'])    ? (int)(bool)$body['shuffle_questions'] : null;
    $shuffleOptions   = isset($body['shuffle_options'])      ? (int)(bool)$body['shuffle_options']   : null;

    if ($limit === null && $shuffleQuestions === null && $shuffleOptions === null) {
        jsonError('Tidak ada data pengaturan yang dikirim');
    }
    if ($limit !== null && ($limit < 1 || $limit > 100)) {
        jsonError('Jumlah soal harus antara 1 dan 100');
    }

    // Bangun SET clause secara dinamis
    $sets   = [];
    $params = [];
    if ($limit !== null)            { $sets[] = 'quiz_questions_limit = ?'; $params[] = $limit; }
    if ($shuffleQuestions !== null) { $sets[] = 'shuffle_questions = ?';    $params[] = $shuffleQuestions; }
    if ($shuffleOptions   !== null) { $sets[] = 'shuffle_options = ?';      $params[] = $shuffleOptions; }
    $sets[]   = 'updated_at = NOW()';
    $params[] = $user['id'];

    DB::conn()->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')
        ->execute($params);

    jsonSuccess([
        'quiz_questions_limit' => $limit,
        'shuffle_questions'    => $shuffleQuestions !== null ? (bool)$shuffleQuestions : null,
        'shuffle_options'      => $shuffleOptions   !== null ? (bool)$shuffleOptions   : null,
        'message'              => 'Pengaturan berhasil disimpan',
    ]);
}

function auth_csrf(): void {
    jsonSuccess(['token' => generateCsrfToken()]);
}

// POST — set role saat onboarding pertama kali (user baru)
function auth_set_role(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();
    $role = trim($body['role'] ?? '');

    $allowed = ['user', 'pelajar', 'pengajar'];
    if (!in_array($role, $allowed)) jsonError('Role tidak valid');

    DB::execute('UPDATE users SET role = ?, has_onboarded = 1, updated_at = NOW() WHERE id = ?', [$role, $user['id']]);

    // Sinkronkan session
    $_SESSION['user_role'] = $role;

    jsonSuccess(['role' => $role], 'Role berhasil disimpan');
}

function auth_update_profile(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();

    $body     = getBody();
    $name     = sanitizeString($body['name'] ?? '');
    $password = $body['password']     ?? '';
    $newPass  = $body['password_new'] ?? '';

    if (!$name || strlen($name) < 2) jsonError('Nama minimal 2 karakter');

    $existing = DB::one('SELECT * FROM users WHERE id = ?', [$user['id']]);
    if (!$existing) jsonError('User tidak ditemukan', 404);

    // Update name
    DB::conn()->prepare('UPDATE users SET name = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$name, $user['id']]);

    // Update session name
    $_SESSION['user_name'] = $name;

    // Optionally change password
    if ($newPass) {
        if (strlen($newPass) < 6) jsonError('Password baru minimal 6 karakter');
        if (!$password) jsonError('Masukkan password saat ini untuk menggantinya');
        if (!password_verify($password, $existing['password_hash'])) {
            jsonError('Password saat ini salah', 401);
        }
        $hash = password_hash($newPass, PASSWORD_BCRYPT, ['cost' => 12]);
        DB::conn()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([$hash, $user['id']]);
    }

    jsonSuccess(['name' => $name, 'message' => 'Profil berhasil diperbarui']);
}

function ensureGoogleIdColumnExists(): void {
    $column = DB::one("SHOW COLUMNS FROM users LIKE 'google_id'");
    if (!$column) {
        DB::execute("ALTER TABLE users ADD COLUMN google_id VARCHAR(255) UNIQUE DEFAULT NULL AFTER email");
    }
}

function fetchGoogleJson(string $url, array $postFields = [], array $headers = []): array {
    $options = [
        'http' => [
            'method'  => $postFields ? 'POST' : 'GET',
            'header'  => array_merge([
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ], $headers),
            'content' => $postFields ? http_build_query($postFields) : null,
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ];

    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        if ($postFields) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        }
        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            jsonError('Gagal melakukan permintaan ke Google: ' . ($curlError ?: 'Unknown error'), 500);
        }
    } else {
        $context = stream_context_create($options);
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            jsonError('Gagal melakukan permintaan ke Google, cURL tidak tersedia', 500);
        }
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        jsonError('Respon Google tidak valid: ' . substr($response ?? '', 0, 512), 500);
    }
    return $data;
}


function ensureHasOnboardedColumnExists(): void {
    $column = DB::one("SHOW COLUMNS FROM users LIKE 'has_onboarded'");
    if (!$column) {
        DB::execute("ALTER TABLE users ADD COLUMN has_onboarded TINYINT(1) DEFAULT 0 AFTER role");
        DB::execute("UPDATE users SET has_onboarded = 1");
    }
}

function auth_google(): void {
    startSecureSession();
    $mode = $_GET['mode'] ?? 'login';
    if (!isset($_GET['code']) && !in_array($mode, ['login', 'register'], true)) {
        jsonError('Mode tidak valid', 400);
    }

    // Google OAuth configuration
    $clientId = GOOGLE_CLIENT_ID;
    $clientSecret = GOOGLE_CLIENT_SECRET;
    $redirectUri = APP_URL . '/api/auth/google_callback';

    if (!$clientId || !$clientSecret || str_starts_with($clientId, 'YOUR_') || str_starts_with($clientSecret, 'YOUR_')) {
        jsonError('Google OAuth belum dikonfigurasi. Silakan isi GOOGLE_CLIENT_ID dan GOOGLE_CLIENT_SECRET pada config/db.php', 500);
    }

    ensureGoogleIdColumnExists();

    if (isset($_GET['code'])) {
        // Validasi OAuth state CSRF nonce
        $returnedState = (string)($_GET['state'] ?? '');
        $expectedState = (string)($_SESSION['google_oauth_state'] ?? '');
        unset($_SESSION['google_oauth_state']);
        if ($expectedState === '' || $returnedState === '' || !hash_equals($expectedState, $returnedState)) {
            jsonError('Sesi login Google tidak valid atau kedaluwarsa. Silakan coba lagi.', 403);
        }
        // Callback dari Google
        $code = $_GET['code'];
        $tokenUrl = 'https://oauth2.googleapis.com/token';
        $postData = [
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code'
        ];

        $tokenData = fetchGoogleJson($tokenUrl, $postData);
        if (empty($tokenData['access_token'])) {
            $errorDetails = $tokenData['error_description'] ?? ($tokenData['error'] ?? 'Tidak ada access_token');
            jsonError('Gagal mendapatkan token dari Google: ' . $errorDetails, 500);
        }

        // Get user info
        $userInfoUrl = 'https://www.googleapis.com/oauth2/v2/userinfo';
        $userResponse = fetchGoogleJson($userInfoUrl, [], ['Authorization: Bearer ' . $tokenData['access_token']]);
        if (empty($userResponse['id'])) {
            $errorDetails = $userResponse['error_description'] ?? ($userResponse['error'] ?? 'Data user tidak lengkap');
            jsonError('Gagal mendapatkan data user dari Google: ' . $errorDetails, 500);
        }

        $googleId = $userResponse['id'];
        $email = $userResponse['email'] ?? '';
        $name = $userResponse['name'] ?? '';

        if (isset($userResponse['verified_email']) && !$userResponse['verified_email']) {
            jsonError('Alamat email Google belum diverifikasi', 401);
        }
        if (!$email) {
            jsonError('Google tidak menyediakan alamat email', 500);
        }

        // Check if user exists
        $user = DB::one('SELECT id, name, email, role, is_active, google_id, has_onboarded FROM users WHERE google_id = ? OR email = ?', [$googleId, $email]);

        if ($user) {
            if ((int)($user['is_active'] ?? 1) === 0) {
                jsonError('Akun Anda telah dinonaktifkan oleh administrator.', 403);
            }
            // User exists, login
            if (!empty($user['google_id']) && $user['google_id'] != $googleId) {
                jsonError('Email sudah terdaftar dengan akun lain', 409);
            }
            // Update google_id if not set
            if (empty($user['google_id'])) {
                DB::execute('UPDATE users SET google_id = ? WHERE id = ?', [$googleId, $user['id']]);
            }
            loginUser($user);
            header('Location: ' . APP_URL . '/#/dashboard');
            exit;
        }

        // New user: auto-register when Google account is not found
        DB::execute(
            'INSERT INTO users (name, email, google_id) VALUES (?, ?, ?)',
            [$name, $email, $googleId]
        );
        recordEventIp('user', (int)DB::lastId());
        $newUser = DB::one('SELECT id, name, email, role, has_onboarded FROM users WHERE google_id = ?', [$googleId]);
        loginUser($newUser);
        header('Location: ' . APP_URL . '/#/google-setup');
        exit;
    }

    // Redirect to Google for authentication
    $oauthState = $mode . ':' . bin2hex(random_bytes(16));
    $_SESSION['google_oauth_state'] = $oauthState;
    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'scope' => 'openid email profile',
        'response_type' => 'code',
        'state' => $oauthState
    ]);
    header('Location: ' . $authUrl);
    exit;
}

function auth_google_callback(): void {
    // Handle Google OAuth callback
    auth_google();
}

function auth_google_native(): void {
    ensureHasOnboardedColumnExists();
    ensureGoogleIdColumnExists();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);

    $body = getBody();
    $idToken = trim($body['id_token'] ?? '');
    if (!$idToken) {
        jsonError('ID Token Google tidak ditemukan', 400);
    }

    $verifyUrl = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken);
    $tokenInfo = fetchGoogleJson($verifyUrl);

    if (empty($tokenInfo['sub']) || empty($tokenInfo['email'])) {
        $errorMsg = $tokenInfo['error_description'] ?? ($tokenInfo['error'] ?? 'Verifikasi ID Token Google gagal');
        jsonError('Token Google tidak valid: ' . $errorMsg, 401);
    }

    // Keamanan: Validasi Issuer (iss) resmi dari Google
    $iss = $tokenInfo['iss'] ?? '';
    if (!in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true)) {
        jsonError('Issuer token Google tidak valid', 401);
    }

    // Keamanan: Validasi bahwa alamat email sudah terverifikasi di Google
    if (isset($tokenInfo['email_verified']) && $tokenInfo['email_verified'] !== 'true' && $tokenInfo['email_verified'] !== true) {
        jsonError('Alamat email Google belum diverifikasi', 401);
    }

    // Keamanan: Validasi Audience (aud) — Token ID WAJIB diterbitkan untuk aplikasi QuizB resmi,
    // bukan dari aplikasi pihak ketiga / attacker untuk mencegah Confused Deputy Attack (Account Takeover).
    $allowedAudiences = array_values(array_filter([
        defined('GOOGLE_CLIENT_ID') ? GOOGLE_CLIENT_ID : null,
        defined('GOOGLE_ANDROID_CLIENT_ID') ? GOOGLE_ANDROID_CLIENT_ID : null,
        getenv('GOOGLE_CLIENT_ID') ?: null,
        getenv('GOOGLE_ANDROID_CLIENT_ID') ?: null,
    ], fn($id) => !empty($id) && !str_starts_with($id, 'YOUR_')));

    if (empty($allowedAudiences)) {
        error_log('[Auth] Google native login rejected: no GOOGLE_CLIENT_ID / GOOGLE_ANDROID_CLIENT_ID configured');
        jsonError('Konfigurasi Google OAuth belum lengkap', 500);
    }
    $tokenAud = $tokenInfo['aud'] ?? '';
    if (!in_array($tokenAud, $allowedAudiences, true)) {
        error_log("[Auth] Google token audience mismatch. Expected: " . implode(',', $allowedAudiences) . " Got: $tokenAud");
        jsonError('Token Google tidak ditujukan untuk aplikasi ini (Audience mismatch)', 401);
    }

    $googleId = $tokenInfo['sub'];
    $email    = $tokenInfo['email'];
    $name     = $tokenInfo['name'] ?? explode('@', $email)[0];

    // Check if user exists
    $user = DB::one(
        'SELECT id, name, email, role, is_active, google_id, has_onboarded FROM users WHERE google_id = ? OR email = ?',
        [$googleId, $email]
    );

    if ($user) {
        if (!empty($user['google_id']) && $user['google_id'] != $googleId) {
            jsonError('Email sudah terdaftar dengan akun Google lain', 409);
        }
        if (empty($user['google_id'])) {
            DB::execute('UPDATE users SET google_id = ? WHERE id = ?', [$googleId, $user['id']]);
            $user['google_id'] = $googleId;
        }
        if (!$user['is_active']) {
            jsonError('Akun Anda telah dinonaktifkan oleh administrator.', 403);
        }

        loginUser($user);

        jsonSuccess([
            'id'            => (int)$user['id'],
            'name'          => $user['name'],
            'email'         => $user['email'],
            'role'          => $user['role'],
            'has_onboarded' => (bool)($user['has_onboarded'] ?? 1),
            'csrf_token'    => generateCsrfToken(),
        ], 'Login Google berhasil');
    } else {
        // User baru: buat akun baru otomatis
        DB::execute(
            'INSERT INTO users (name, email, google_id, is_active, has_onboarded) VALUES (?, ?, ?, 1, 1)',
            [$name, $email, $googleId]
        );
        recordEventIp('user', (int)DB::lastId());
        $newUser = DB::one('SELECT id, name, email, role, has_onboarded FROM users WHERE google_id = ?', [$googleId]);
        loginUser($newUser);

        jsonSuccess([
            'id'            => (int)$newUser['id'],
            'name'          => $newUser['name'],
            'email'         => $newUser['email'],
            'role'          => $newUser['role'] ?? 'user',
            'has_onboarded' => true,
            'csrf_token'    => generateCsrfToken(),
        ], 'Registrasi Google berhasil');
    }
}


// ============================================
// Verifikasi token dari link email
// GET /api.php?action=auth.verify_email&token=XXX
// ============================================
function auth_verify_email(): void {
    ensureHasOnboardedColumnExists();
    includeMailer();
    $token = trim($_GET['token'] ?? $_POST['token'] ?? '');
    if (!$token || strlen($token) !== 64 || !ctype_xdigit($token)) {
        jsonError('Token tidak valid', 400);
    }
    $tokenHash = hash('sha256', $token);
    $user = DB::one(
        "SELECT id, name, email, role, email_verification_token, is_active, has_onboarded FROM users WHERE email_verification_token = ?",
        [$tokenHash]
    );
    if (!$user) {
        jsonError('Link konfirmasi tidak valid atau sudah digunakan.', 400);
    }
    if ($user['is_active']) {
        loginUser($user);
        jsonSuccess([
            'id'          => (int)$user['id'],
            'name'        => $user['name'],
            'email'       => $user['email'],
            'role'        => $user['role'],
            'has_onboarded' => (bool)$user['has_onboarded'],
            'is_new_user' => true,
            'csrf_token'  => generateCsrfToken(),
        ], 'Email sudah terverifikasi. Login berhasil.');
    }
    DB::execute(
        "UPDATE users SET is_active = 1, email_verified_at = NOW(), email_verification_token = NULL, updated_at = NOW() WHERE id = ?",
        [(int)$user['id']]
    );
    $verified = DB::one('SELECT id, name, email, role, has_onboarded FROM users WHERE id = ?', [(int)$user['id']]);
    loginUser($verified);
    $newUserId = (int)$verified['id'];
    try {
        $admins = DB::all("SELECT id FROM users WHERE id != ? AND is_active = 1 AND role = 'admin'", [$newUserId]);
        foreach ($admins as $a) {
            pushNotification((int)$a['id'], 'new_user',
                '👤 ' . $verified['name'] . ' bergabung',
                $verified['name'] . ' baru saja mendaftar di ' . APP_NAME . '.',
                '/public-history?user_id=' . $newUserId
            );
        }
    } catch (\Throwable $e) {
        error_log('[auth_verify_email] notif error: ' . $e->getMessage());
    }
    jsonSuccess([
        'id'          => (int)$verified['id'],
        'name'        => $verified['name'],
        'email'       => $verified['email'],
        'role'        => $verified['role'],
        'has_onboarded' => (bool)$verified['has_onboarded'],
        'is_new_user' => true,
        'csrf_token'  => generateCsrfToken(),
    ], 'Email berhasil dikonfirmasi! Selamat datang 🎉');
}

// ============================================
// Kirim ulang email verifikasi
// POST /api.php?action=auth.resend_verification
// ============================================
function auth_resend_verification(): void {
    includeMailer();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $body  = getBody();
    $email = sanitizeString($body['email'] ?? '');
    if (!$email) jsonError('Email wajib diisi');
    $user = DB::one("SELECT id, name, email, is_active FROM users WHERE email = ?", [$email]);
    if (!$user || $user['is_active']) {
        jsonSuccess(null, 'Jika email terdaftar dan belum diverifikasi, kami akan mengirim ulang konfirmasi.');
    }
    $rlKey = 'resend_email_' . md5($email);
    if (!empty($_SESSION[$rlKey]) && (time() - $_SESSION[$rlKey]) < 60) {
        jsonError('Tunggu 60 detik sebelum mengirim ulang.', 429);
    }
    $_SESSION[$rlKey] = time();
    $token     = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    DB::execute("UPDATE users SET email_verification_token = ?, updated_at = NOW() WHERE id = ?", [$tokenHash, $user['id']]);
    try {
        sendVerificationEmail($user['email'], $user['name'], $token);
    } catch (\Throwable $e) {
        error_log('[Resend] Gagal kirim email ke ' . $email . ': ' . $e->getMessage());
        jsonError('Gagal mengirim email. Coba lagi beberapa saat.', 500);
    }
    jsonSuccess(null, 'Email konfirmasi berhasil dikirim ulang. Cek inbox kamu.');
}


function ensureFcmTokenTableExists(): void {
    static $ready = false;
    if ($ready) return;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS user_fcm_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token VARCHAR(500) NOT NULL,
            device_info VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_user_token (user_id, token(191)),
            INDEX idx_user_id (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $col = DB::one("SHOW COLUMNS FROM users LIKE 'fcm_token'");
        if (!$col) {
            DB::execute("ALTER TABLE users ADD COLUMN fcm_token VARCHAR(500) DEFAULT NULL");
        }
        $ready = true;
    } catch (Throwable $e) {
        error_log('[FCM Table Setup Error] ' . $e->getMessage());
        throw $e;
    }
}

function auth_update_fcm_token(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    ensureFcmTokenTableExists();
    $body = getBody();
    $token = trim($body['fcm_token'] ?? '');

    if ($token === '' || strlen($token) > 500) {
        jsonError('FCM token tidak boleh kosong', 400);
    }

    $pdo = DB::conn();
    $lock = 'quizb_token_' . substr(hash('sha256', $token), 0, 40);
    $locked = false;
    $failed = false;
    try {
        $locked = (int)(DB::one('SELECT GET_LOCK(?, 5) AS acquired', [$lock])['acquired'] ?? 0) === 1;
        if (!$locked) throw new RuntimeException('Device registration busy');
        $pdo->beginTransaction();
        // Transfer this installation to the current account, including legacy bindings.
        DB::execute('DELETE FROM user_fcm_tokens WHERE token = ?', [$token]);
        DB::execute('UPDATE users SET fcm_token = NULL WHERE fcm_token = ?', [$token]);
        DB::execute(
            "INSERT INTO user_fcm_tokens (user_id, token, updated_at) VALUES (?, ?, NOW()) 
             ON DUPLICATE KEY UPDATE updated_at = NOW()",
            [$user['id'], $token]
        );

        DB::execute("UPDATE users SET fcm_token = ? WHERE id = ?", [$token, $user['id']]);
        $pdo->commit();
        $_SESSION['fcm_token'] = $token;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[FCM Save Error] ' . get_class($e));
        $failed = true;
    } finally {
        if ($locked) DB::one('SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
    if ($failed) jsonError('Gagal menyimpan perangkat notifikasi. Silakan coba lagi.', 500);
    jsonSuccess([], 'FCM token berhasil disimpan');
}

function revokeFcmToken(int $userId, string $token): void {
    ensureFcmTokenTableExists();
    $lock = 'quizb_token_' . substr(hash('sha256', $token), 0, 40);
    if ((int)(DB::one('SELECT GET_LOCK(?, 5) AS acquired', [$lock])['acquired'] ?? 0) !== 1) throw new RuntimeException('Device busy');
    try {
        if (in_array($token, pushDeviceTokens($userId), true)) {
            // Retire historical duplicates too, so an older owner cannot become active again.
            DB::execute('DELETE FROM user_fcm_tokens WHERE token = ?', [$token]);
            DB::execute('UPDATE users SET fcm_token = NULL WHERE fcm_token = ?', [$token]);
        } else {
            DB::execute('DELETE FROM user_fcm_tokens WHERE user_id = ? AND token = ?', [$userId, $token]);
            DB::execute('UPDATE users SET fcm_token = NULL WHERE id = ? AND fcm_token = ?', [$userId, $token]);
        }
        unset($_SESSION['fcm_token']);
    } finally { DB::one('SELECT RELEASE_LOCK(?) AS released', [$lock]); }
}

function auth_unregister_fcm_token(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();
    $token = trim((string)($body['fcm_token'] ?? $_SESSION['fcm_token'] ?? ''));
    if ($token === '') jsonError('Sertakan token perangkat');
    revokeFcmToken((int)$user['id'], $token);
    jsonSuccess([], 'Perangkat notifikasi dilepas');
}
