<?php
// ============================================
// includes/app-version.php — Wajib update aplikasi Android (HTTP 426)
// ============================================
//
// Aplikasi Android mengirim `User-Agent: QuizB-Android/<versionName>` pada setiap request (sejak sebelum 1.0.5).
// Bila versi minimum diatur, request Android di bawah versi itu ditolak dengan HTTP 426 Upgrade Required.
//  - APK >= 1.0.11 menampilkan layar kunci "Pembaruan Diperlukan" + Google Play In-App Updates.
//  - APK lama menampilkan `message` sebagai pesan error biasa.
// Klien web (tanpa penanda QuizB-Android) tidak pernah terpengaruh.
//
// Pengaturan (prioritas tertinggi lebih dulu):
//  1. environment variable QUIZB_ANDROID_MIN_VERSION
//  2. config/app-version.php (tidak di-commit; contoh: config/app-version.example.php)
// Kosong/tidak diatur = gerbang nonaktif.

const QUIZB_ANDROID_STORE_URL = 'https://play.google.com/store/apps/details?id=id.my.quizb.android';
const QUIZB_VERSION_PATTERN = '/^\d+(?:\.\d+){0,3}$/';

function appVersionConfig(): array {
    $path = __DIR__ . '/../config/app-version.php';
    $config = is_file($path) ? require $path : [];
    if (!is_array($config)) {
        $config = [];
    }
    $env = getenv('QUIZB_ANDROID_MIN_VERSION');
    if (is_string($env) && trim($env) !== '') {
        $config['android_min_version'] = trim($env);
    }
    return $config;
}

/** True bila request berasal dari aplikasi Android QuizB (berdasarkan User-Agent). */
function isQuizbAndroidUserAgent(?string $userAgent): bool {
    return is_string($userAgent) && stripos($userAgent, 'QuizB-Android') !== false;
}

/** Versi dari "QuizB-Android/1.0.11"; null bila bukan aplikasi Android atau formatnya tidak dikenali. */
function androidAppVersion(?string $userAgent): ?string {
    if (!is_string($userAgent)
        || !preg_match('#(?:^|[\s;(])QuizB-Android/(\d+(?:\.\d+){0,3})(?=$|[\s;)])#i', $userAgent, $m)) {
        return null;
    }
    return $m[1];
}

/**
 * Mengembalikan detail penolakan bila request Android wajib update, atau null bila request boleh lanjut.
 * Fungsi murni (tanpa I/O) agar mudah diuji.
 */
function androidUpdateRequirement(?string $userAgent, array $config): ?array {
    $min = trim((string)($config['android_min_version'] ?? ''));
    if ($min === '') {
        return null; // Gerbang nonaktif.
    }
    if (!preg_match(QUIZB_VERSION_PATTERN, $min)) {
        // Salah konfigurasi tidak boleh memblokir semua pengguna.
        error_log('[app-version] android_min_version tidak valid, gerbang dinonaktifkan: ' . $min);
        return null;
    }
    if (!isQuizbAndroidUserAgent($userAgent)) {
        return null; // Web dan klien lain tidak terpengaruh.
    }
    $current = androidAppVersion($userAgent);
    // Penanda Android dengan versi yang tidak bisa dibaca diperlakukan sebagai versi lama.
    if ($current !== null && version_compare($current, $min, '>=')) {
        return null;
    }
    $custom = trim((string)($config['android_update_message'] ?? ''));
    $message = $custom !== '' ? $custom
        : 'Versi aplikasi QuizB Anda' . ($current !== null ? ' (' . $current . ')' : '')
          . ' sudah tidak didukung. Perbarui ke versi ' . $min
          . ' atau lebih baru di Google Play Store untuk melanjutkan.';
    return [
        'min_version' => $min,
        'current_version' => $current,
        'message' => $message,
        'store_url' => QUIZB_ANDROID_STORE_URL,
    ];
}

/** Dipanggil oleh api.php sebelum routing; menghentikan request dengan HTTP 426 bila wajib update. */
function enforceAndroidMinimumVersion(): void {
    $requirement = androidUpdateRequirement($_SERVER['HTTP_USER_AGENT'] ?? null, appVersionConfig());
    if ($requirement === null) {
        return;
    }
    jsonResponse([
        'success' => false,
        'error' => $requirement['message'],
        'message' => $requirement['message'],
        'code' => 426,
        'update_required' => true,
        'min_version' => $requirement['min_version'],
        'current_version' => $requirement['current_version'],
        'store_url' => $requirement['store_url'],
    ], 426);
}
