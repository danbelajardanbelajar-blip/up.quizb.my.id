<?php
// Mencatat IP pembuat user, soal, dan pengerjaan kuis untuk laporan WhatsApp.
// Tabel notify_event_ips dibuat sekali di database; tanpa DDL di sini agar transaksi tidak ter-commit.
// Panggil setelah ID baru diambil: INSERT ini mengubah nilai lastInsertId.
function recordEventIp(string $entity, int $entityId): void {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($entityId < 1 || !filter_var($ip, FILTER_VALIDATE_IP)) return;
    try {
        DB::execute(
            'INSERT INTO notify_event_ips (entity, entity_id, ip, is_admin) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ip = VALUES(ip), is_admin = VALUES(is_admin)',
            [$entity, $entityId, $ip, isAdminSession($_SESSION ?? []) ? 1 : 0]
        );
    } catch (\Throwable $e) {
        error_log('[EventIp] ' . $e->getMessage());
    }
}

// Admin yang sedang menyamar sebagai pengguna lain tetap dianggap admin.
function isAdminSession(array $session): bool {
    return !empty($session['user_id'])
        && (($session['user_role'] ?? '') === 'admin' || !empty($session['impersonate_original_admin']));
}

function reportSkipAction(array $session, bool $hasCookie): ?string {
    if (isAdminSession($session)) return $hasCookie ? null : 'set';
    return $hasCookie ? 'clear' : null;
}

// Cookie "wa_skip" membuat nginx tidak menghitung kunjungan browser admin pada laporan WhatsApp.
// Dievaluasi saat header dikirim agar login/logout pada permintaan yang sama ikut terbaca.
function registerReportSkipCookie(): void {
    header_register_callback(function () {
        $action = reportSkipAction($_SESSION ?? [], isset($_COOKIE['wa_skip']));
        if ($action === null) return;
        setcookie('wa_skip', $action === 'set' ? '1' : '', [
            'expires'  => $action === 'set' ? time() + 31536000 : time() - 42000,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    });
}
