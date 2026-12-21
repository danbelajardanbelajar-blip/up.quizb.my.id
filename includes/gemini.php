<?php
// ============================================
// includes/gemini.php — Klien Google Gemini untuk QuizB
// Kunci API sama dengan proyek maktab.my.id. Urutan sumber konfigurasi:
//   1. config/gemini.php (tidak di-commit; lihat config/gemini.example.php)
//   2. variabel lingkungan GEMINI_API_KEY / GEMINI_MODEL
//   3. berkas konfigurasi maktab (QUIZB_GEMINI_MAKTAB_CONFIG atau path bawaan) bila dapat dibaca
// ============================================

const QUIZB_GEMINI_DEFAULT_MODEL = 'gemini-flash-latest';
const QUIZB_GEMINI_KEY_PATTERN   = '/^AIza[A-Za-z0-9_-]{30,100}$/';
const QUIZB_GEMINI_MODEL_PATTERN = '/^gemini-[a-z0-9._-]{1,70}$/';

class GeminiException extends RuntimeException {}

function geminiConfig(): array {
    static $cached = null;
    if ($cached !== null) return $cached;

    $file = __DIR__ . '/../config/gemini.php';
    $saved = is_file($file) ? (require $file) : [];
    if (!is_array($saved)) $saved = [];

    $keys = [];
    foreach ((array)($saved['api_keys'] ?? $saved['api_key'] ?? []) as $k) $keys[] = trim((string)$k);
    foreach (explode(',', (string)getenv('GEMINI_API_KEY')) as $k) $keys[] = trim($k);

    $model = (string)($saved['model'] ?? getenv('GEMINI_MODEL') ?: '');

    // Fallback: konfigurasi AI milik maktab.my.id (JSON {apiKey, model}).
    $maktabPath = (string)($saved['maktab_config'] ?? getenv('QUIZB_GEMINI_MAKTAB_CONFIG') ?: '/home/ubuntu/maktabah-baru/dev-data/ai-config.local.json');
    if ($maktabPath !== '' && @is_readable($maktabPath)) {
        $maktab = json_decode((string)@file_get_contents($maktabPath), true);
        if (is_array($maktab)) {
            $keys[] = trim((string)($maktab['apiKey'] ?? ''));
            if ($model === '') $model = (string)($maktab['model'] ?? '');
        }
    }

    $keys = array_values(array_unique(array_filter($keys, fn($k) => preg_match(QUIZB_GEMINI_KEY_PATTERN, $k))));
    if (!preg_match(QUIZB_GEMINI_MODEL_PATTERN, $model)) $model = QUIZB_GEMINI_DEFAULT_MODEL;

    return $cached = ['keys' => array_slice($keys, 0, 3), 'model' => $model];
}

function geminiConfigured(): bool {
    return !empty(geminiConfig()['keys']);
}

/**
 * Panggil generateContent dan kembalikan teks jawaban.
 * $parts: daftar part Gemini (['text'=>...] atau ['inline_data'=>['mime_type'=>..,'data'=>base64]]).
 */
function geminiGenerate(array $parts, array $opts = []): array {
    $cfg = geminiConfig();
    if (empty($cfg['keys'])) throw new GeminiException('Gemini API belum dikonfigurasi di server.');

    $models = array_values(array_unique([$opts['model'] ?? $cfg['model'], QUIZB_GEMINI_DEFAULT_MODEL]));
    $generation = [
        'temperature'     => $opts['temperature'] ?? 0.6,
        'maxOutputTokens' => $opts['max_tokens'] ?? 8192,
    ];
    if (!empty($opts['schema'])) {
        $generation['responseMimeType'] = 'application/json';
        $generation['responseSchema']   = $opts['schema'];
    }
    $payload = ['contents' => [['role' => 'user', 'parts' => $parts]], 'generationConfig' => $generation];
    if (!empty($opts['system'])) $payload['systemInstruction'] = ['parts' => [['text' => $opts['system']]]];
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $last = 'Gemini tidak memberi jawaban.';
    foreach ($cfg['keys'] as $key) {
        foreach ($models as $model) {
            $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => (int)($opts['timeout'] ?? 90),
            ]);
            $raw    = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err    = curl_error($ch);
            curl_close($ch);

            if ($raw === false) { $last = 'Koneksi ke Gemini gagal: ' . $err; continue; }
            $json = json_decode((string)$raw, true);
            if ($status === 404) { $last = 'Model Gemini tidak tersedia.'; continue; }
            if ($status === 429) { $last = 'Kuota Gemini sedang penuh. Coba lagi beberapa saat.'; continue 2; }
            if ($status === 401 || $status === 403) { $last = 'Kunci Gemini ditolak oleh Google.'; continue 2; }
            if ($status >= 400 || !is_array($json)) {
                $last = 'Gemini mengembalikan galat (' . $status . ').';
                error_log('[gemini] HTTP ' . $status . ' ' . substr((string)$raw, 0, 500));
                continue;
            }
            $text = '';
            foreach (($json['candidates'][0]['content']['parts'] ?? []) as $p) $text .= (string)($p['text'] ?? '');
            if (trim($text) === '') {
                $reason = $json['candidates'][0]['finishReason'] ?? ($json['promptFeedback']['blockReason'] ?? '');
                $last = 'Gemini tidak menghasilkan teks' . ($reason ? ' (' . $reason . ')' : '') . '.';
                continue;
            }
            return ['text' => $text, 'model' => $model];
        }
    }
    throw new GeminiException($last);
}
