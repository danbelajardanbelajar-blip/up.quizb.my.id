<?php
require_once __DIR__ . '/event_ip.php';
// ============================================
// includes/auth.php — Session & Auth Helpers
// ============================================

function startSecureSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        // Session disimpan di MySQL — tidak tergantung file system server.
        // Cookie browser diset 1 tahun; session aktif selama user tidak
        // logout atau menghapus cookies/cache browser.
        require_once __DIR__ . '/session_handler.php';

        $handler = new DatabaseSessionHandler(DB::conn());
        session_set_save_handler($handler, true);

        // Cookie 1 tahun — server-side tidak pernah expire sendiri
        // (GC hanya bersihkan session yang 365 hari tidak aktif)
        $cookieLifetime = 86400 * 365; // 1 tahun
        session_set_cookie_params([
            'lifetime' => $cookieLifetime,
            'path'     => '/',
            'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_name('QUIZB_SESSION');
        session_start();
        registerReportSkipCookie();
    }
}

function requireAuth(): array {
    startSecureSession();
    if (empty($_SESSION['user_id'])) {
        // Pakai jsonError jika sudah di-load (api routes), fallback ke die() untuk
        // kasus edge (mis. include langsung di luar API context).
        if (function_exists('jsonError')) {
            jsonError('Silakan login untuk mengakses fitur ini', 401);
        }
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode(['success' => false, 'error' => 'Unauthorized', 'message' => 'Silakan login untuk mengakses fitur ini', 'code' => 401]));
    }

    $userId = (int) $_SESSION['user_id'];
    try {
        $dbUser = DB::one("SELECT id, name, role, is_active FROM users WHERE id = ?", [$userId]);
        if ($dbUser) {
            if (isset($dbUser['is_active']) && (int)$dbUser['is_active'] === 0) {
                logoutUser();
                if (function_exists('jsonError')) {
                    jsonError('Akun dinonaktifkan', 403);
                }
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                die(json_encode(['success' => false, 'error' => 'Forbidden', 'message' => 'Akun dinonaktifkan', 'code' => 403]));
            }
            $_SESSION['user_name'] = $dbUser['name'];
            $_SESSION['user_role'] = $dbUser['role'];
            return [
                'id'   => $userId,
                'name' => $dbUser['name'],
                'role' => $dbUser['role'],
            ];
        }
        // User tidak lagi ada di database (terhapus)
        logoutUser();
        if (function_exists('jsonError')) {
            jsonError('Akun tidak ditemukan', 401);
        }
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode(['success' => false, 'error' => 'Unauthorized', 'message' => 'Akun tidak ditemukan', 'code' => 401]));
    } catch (\Throwable $e) {
        // Fallback hanya jika query DB gagal sementara
    }

    return [
        'id'   => $userId,
        'name' => $_SESSION['user_name']  ?? '',
        'role' => $_SESSION['user_role']  ?? 'user',
    ];
}

function requireAdmin(): array {
    $user = requireAuth();
    if ($user['role'] !== 'admin') {
        if (function_exists('jsonError')) jsonError('Forbidden — admin only', 403);
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode(['success' => false, 'error' => 'Forbidden', 'message' => 'Forbidden — admin only', 'code' => 403]));
    }
    return $user;
}

function requirePengajar(): array {
    $user = requireAuth();
    if (!in_array($user['role'], ['pengajar', 'admin'])) {
        if (function_exists('jsonError')) jsonError('Hanya pengajar yang dapat mengakses fitur ini', 403);
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode(['success' => false, 'error' => 'Forbidden', 'message' => 'Hanya pengajar yang dapat mengakses fitur ini', 'code' => 403]));
    }
    return $user;
}

function isPengajar(): bool {
    $user = getCurrentUser();
    return $user !== null && in_array($user['role'] ?? '', ['pengajar', 'admin']);
}

function isLoggedIn(): bool {
    startSecureSession();
    return !empty($_SESSION['user_id']);
}

function getCurrentUser(): ?array {
    startSecureSession();
    if (empty($_SESSION['user_id'])) return null;
    $userId = (int) $_SESSION['user_id'];
    try {
        $dbUser = DB::one("SELECT id, name, role, is_active FROM users WHERE id = ?", [$userId]);
        if ($dbUser) {
            if (isset($dbUser['is_active']) && (int)$dbUser['is_active'] === 0) {
                return null;
            }
            $_SESSION['user_name'] = $dbUser['name'];
            $_SESSION['user_role'] = $dbUser['role'];
            return [
                'id'   => $userId,
                'name' => $dbUser['name'],
                'role' => $dbUser['role'],
            ];
        }
        return null;
    } catch (\Throwable $e) {}

    return [
        'id'   => $userId,
        'name' => $_SESSION['user_name'] ?? '',
        'role' => $_SESSION['user_role'] ?? 'user',
    ];
}

// ============================================
// Ambil nama kota dari IP (untuk user anonim)
// ============================================
function getCityFromIp(string $ip): string {
    if ($ip === '127.0.0.1' || $ip === '::1'
        || str_starts_with($ip, '192.168.')
        || str_starts_with($ip, '10.')) {
        return 'Lokal';
    }
    try {
        $ctx  = stream_context_create(['http' => ['timeout' => 2]]);
        $json = @file_get_contents("http://ip-api.com/json/{$ip}?fields=city,status", false, $ctx);
        if ($json) {
            $data = json_decode($json, true);
            if (!empty($data['city']) && ($data['status'] ?? '') === 'success') {
                return $data['city'];
            }
        }
    } catch (\Throwable $e) {}
    return 'Indonesia';
}

// ============================================
// Buat atau ambil user anonim berdasarkan IP
// Nama: "Anonim <Kota>" — is_active = 0
// ============================================
function getOrCreateAnonUser(): array {
    startSecureSession();

    // Sudah ada di session browser ini?
    if (!empty($_SESSION['anon_user_id'])) {
        return [
            'id'   => (int) $_SESSION['anon_user_id'],
            'name' => $_SESSION['anon_user_name'],
            'role' => 'user',
        ];
    }

    // Ambil IP klien
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP']
       ?? $_SERVER['HTTP_X_FORWARDED_FOR']
       ?? $_SERVER['REMOTE_ADDR']
       ?? '0.0.0.0';
    $ip = trim(explode(',', $ip)[0]);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
    }

    $anonEmail = 'anon_' . md5($ip) . '@quizb.guest';

    // Cek apakah sudah ada untuk IP ini
    $existing = DB::one(
        "SELECT id, name FROM users WHERE email = ?",
        [$anonEmail]
    );

    if ($existing) {
        $_SESSION['anon_user_id']   = $existing['id'];
        $_SESSION['anon_user_name'] = $existing['name'];
        return ['id' => (int)$existing['id'], 'name' => $existing['name'], 'role' => 'user'];
    }

    // Buat user anonim baru
    $city  = getCityFromIp($ip);
    $name  = 'Anonim ' . $city;
    $hash  = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);

    try {
        DB::execute(
            "INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?,?,?,'user',0)",
            [$name, $anonEmail, $hash]
        );
        $userId = (int) DB::lastId();
        recordEventIp('user', $userId);
    } catch (\Throwable $e) {
        // Jika terjadi race condition (duplicate email), ambil user yang sudah terbentuk
        $existing = DB::one(
            "SELECT id, name FROM users WHERE email = ?",
            [$anonEmail]
        );
        if ($existing) {
            $userId = (int) $existing['id'];
            $name   = $existing['name'];
        } else {
            throw $e;
        }
    }

    $_SESSION['anon_user_id']   = $userId;
    $_SESSION['anon_user_name'] = $name;

    return ['id' => $userId, 'name' => $name, 'role' => 'user'];
}

// ============================================
// Ambil user (login atau anonim) — tanpa 401
// ============================================
function getCurrentUserOrAnon(): array {
    startSecureSession();
    if (!empty($_SESSION['user_id'])) {
        return [
            'id'      => (int) $_SESSION['user_id'],
            'name'    => $_SESSION['user_name'],
            'role'    => $_SESSION['user_role'],
            'is_anon' => false,
        ];
    }
    $anon = getOrCreateAnonUser();
    $anon['is_anon'] = true;
    return $anon;
}

function loginUser(array $user, bool $is_impersonation = false): void {
    startSecureSession();
    
    // Simpan original admin id jika sedang impersonate
    if ($is_impersonation) {
        if (empty($_SESSION['impersonate_original_admin'])) {
            $_SESSION['impersonate_original_admin'] = $_SESSION['user_id'];
        }
    } else {
        unset($_SESSION['impersonate_original_admin']);
    }

    session_regenerate_id(true);
    $_SESSION['user_id']   = $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
    // Hapus anon session setelah login
    unset($_SESSION['anon_user_id'], $_SESSION['anon_user_name']);
}

function logoutUser(): void {
    startSecureSession();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']
        );
    }
    session_destroy();
}
