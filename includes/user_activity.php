<?php
// ============================================
// includes/user_activity.php — User Activity Log Helpers
// ============================================

function ensureUserActivityLogsTable(): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    DB::execute("
        CREATE TABLE IF NOT EXISTS user_activity_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            event_type VARCHAR(32) NOT NULL DEFAULT 'button_click',
            page_route VARCHAR(255) NOT NULL DEFAULT '',
            target_label VARCHAR(255) NOT NULL DEFAULT '',
            target_element VARCHAR(120) NOT NULL DEFAULT '',
            meta_json TEXT NULL,
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            user_agent VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ual_user_created (user_id, created_at),
            INDEX idx_ual_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function recordUserActivityEvents(int $userId, array $events): int {
    if ($userId <= 0 || empty($events)) return 0;
    ensureUserActivityLogsTable();

    $allowedTypes = ['page_view', 'menu_click', 'button_click', 'action'];
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    $pdo  = DB::conn();
    $stmt = $pdo->prepare("
        INSERT INTO user_activity_logs
            (user_id, event_type, page_route, target_label, target_element, meta_json, ip_address, user_agent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $count = 0;
    foreach (array_slice($events, 0, 25) as $ev) {
        if (!is_array($ev)) continue;

        $type = (string)($ev['event_type'] ?? 'button_click');
        if (!in_array($type, $allowedTypes, true)) $type = 'button_click';

        $route   = mb_substr(trim((string)($ev['page_route'] ?? '')), 0, 255);
        $label   = mb_substr(trim((string)($ev['target_label'] ?? '')), 0, 255);
        $element = mb_substr(trim((string)($ev['target_element'] ?? '')), 0, 120);

        if ($route === '' && $label === '') continue;

        $metaRaw = $ev['meta'] ?? null;
        $metaJson = null;
        if (is_array($metaRaw) && !empty($metaRaw)) {
            $encoded = json_encode($metaRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $metaJson = mb_substr($encoded, 0, 1000);
            }
        }

        $stmt->execute([$userId, $type, $route, $label, $element, $metaJson, $ip, $ua]);
        $count++;
    }

    return $count;
}
