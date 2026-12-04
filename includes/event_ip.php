<?php
// Mencatat IP pembuat user, soal, dan pengerjaan kuis untuk laporan WhatsApp.
// Tabel notify_event_ips dibuat sekali di database; tanpa DDL di sini agar transaksi tidak ter-commit.
// Panggil setelah ID baru diambil: INSERT ini mengubah nilai lastInsertId.
function recordEventIp(string $entity, int $entityId): void {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($entityId < 1 || !filter_var($ip, FILTER_VALIDATE_IP)) return;
    try {
        DB::execute(
            'INSERT INTO notify_event_ips (entity, entity_id, ip) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE ip = VALUES(ip)',
            [$entity, $entityId, $ip]
        );
    } catch (\Throwable $e) {
        error_log('[EventIp] ' . $e->getMessage());
    }
}
