<?php
// ============================================
// includes/user_activity.php — User & Guest Activity Log Helpers
// ============================================

function ensureUserActivityLogsTable(): void {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    DB::execute("
        CREATE TABLE IF NOT EXISTS user_activity_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL DEFAULT 0,
            visitor_id VARCHAR(64) NOT NULL DEFAULT '',
            event_type VARCHAR(32) NOT NULL DEFAULT 'button_click',
            page_route VARCHAR(255) NOT NULL DEFAULT '',
            target_label VARCHAR(255) NOT NULL DEFAULT '',
            target_element VARCHAR(120) NOT NULL DEFAULT '',
            meta_json TEXT NULL,
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            user_agent VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ual_user_created (user_id, created_at),
            INDEX idx_ual_visitor_created (visitor_id, created_at),
            INDEX idx_ual_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    try {
        $col = DB::one("SHOW COLUMNS FROM user_activity_logs LIKE 'visitor_id'");
        if (!$col) {
            DB::execute("
                ALTER TABLE user_activity_logs
                MODIFY COLUMN user_id INT UNSIGNED NOT NULL DEFAULT 0,
                ADD COLUMN visitor_id VARCHAR(64) NOT NULL DEFAULT '' AFTER user_id,
                ADD INDEX idx_ual_visitor_created (visitor_id, created_at)
            ");
        }
    } catch (\Throwable $e) {
        // Abaikan jika sudah sesuai atau sedang dalam transaksi
    }
}

function recordUserActivityEvents(int $userId, array $events, string $visitorId = ''): int {
    if (empty($events)) return 0;
    if ($userId < 0) $userId = 0;
    ensureUserActivityLogsTable();

    $allowedTypes = ['page_view', 'menu_click', 'button_click', 'action'];
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $vid = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorId), 0, 64);

    $pdo  = DB::conn();
    $stmt = $pdo->prepare("
        INSERT INTO user_activity_logs
            (user_id, visitor_id, event_type, page_route, target_label, target_element, meta_json, ip_address, user_agent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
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

        $stmt->execute([$userId, $vid, $type, $route, $label, $element, $metaJson, $ip, $ua]);
        $count++;
    }

    return $count;
}

/** Deteksi apakah request berasal dari aplikasi native Android QuizB. */
function isAndroidApiClient(): bool {
    return (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'id.my.quizb.android')
        || (!empty($_SERVER['HTTP_X_APP_PLATFORM']) && strtolower((string)$_SERVER['HTTP_X_APP_PLATFORM']) === 'android')
        || (isset($_SERVER['HTTP_USER_AGENT']) && stripos((string)$_SERVER['HTTP_USER_AGENT'], 'QuizB-Android') !== false);
}

/**
 * Rekam aksi penting dari endpoint backend (mis. submit quiz/tugas dari web maupun Android)
 * agar tetap tercatat di user_activity_logs meski klien tidak memanggil activity.track.
 */
function recordServerActivityAction(
    array $user,
    string $pageRoute,
    string $targetLabel,
    array $meta = [],
    string $eventType = 'action',
    string $targetElement = 'api'
): int {
    if (($user['role'] ?? '') === 'admin') {
        return 0;
    }

    $userId = max(0, (int)($user['id'] ?? 0));
    if (!isset($meta['client'])) {
        $meta['client'] = isAndroidApiClient() ? 'android' : 'web';
    }

    $visitorId = (string)($_COOKIE['quizb_vid'] ?? '');
    if ($visitorId === '' && $userId === 0) {
        $visitorId = session_id() ?: '';
    }

    try {
        return recordUserActivityEvents($userId, [[
            'event_type'     => $eventType,
            'page_route'     => $pageRoute,
            'target_label'   => $targetLabel,
            'target_element' => $targetElement,
            'meta'           => $meta,
        ]], $visitorId);
    } catch (\Throwable $e) {
        error_log('[user_activity] Failed to record server action: ' . $e->getMessage());
        return 0;
    }
}
