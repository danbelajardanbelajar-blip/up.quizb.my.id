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
// Cadangan bila model utama sibuk/menggantung: varian lite lebih jarang kelebihan beban.
const QUIZB_GEMINI_FALLBACK_MODELS = ['gemini-flash-lite-latest', 'gemini-flash-latest'];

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

    $model = (string)(($saved['model'] ?? '') !== '' ? $saved['model'] : (getenv('GEMINI_MODEL') ?: ''));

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
 * Tahan gangguan sisi Google: tiap percobaan dibatasi 'attempt_timeout' detik (bawaan 40), lalu
 * berpindah ke model cadangan / kunci lain dan mencoba lagi, semuanya dalam batas total 'deadline'
 * detik (bawaan 95, di bawah batas nginx 120 dtk) agar permintaan tidak pernah berakhir 502.
 */
function geminiGenerate(array $parts, array $opts = []): array {
    $cfg = geminiConfig();
    if (empty($cfg['keys'])) throw new GeminiException('Gemini API belum dikonfigurasi di server.');

    $started  = microtime(true);
    $deadline = (float)($opts['deadline'] ?? 95);
    $perTry   = (float)($opts['attempt_timeout'] ?? 40);
    $models = array_values(array_unique(array_merge([$opts['model'] ?? $cfg['model']], QUIZB_GEMINI_FALLBACK_MODELS)));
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

    $remaining = fn() => $deadline - (microtime(true) - $started);
    $last = 'Gemini tidak memberi jawaban.';
    $deadKeys = []; $deadModels = [];
    for ($round = 0; $round < 3; $round++) {
        foreach ($cfg['keys'] as $ki => $key) {
            if (isset($deadKeys[$ki])) continue;
            foreach ($models as $model) {
                if (isset($deadModels[$model])) continue;
                $left = $remaining();
                if ($left < 8) break 3;
                $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent');
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT        => (int)max(5, min($perTry, $left - 2)),
                ]);
                $raw    = curl_exec($ch);
                $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $errNo  = curl_errno($ch);
                curl_close($ch);

                if ($raw === false) {
                    $last = $errNo === CURLE_OPERATION_TIMEDOUT
                        ? 'Gemini tidak merespons tepat waktu (server Google sedang lambat).'
                        : 'Koneksi ke Gemini gagal.';
                    error_log('[gemini] ' . $model . ' curl errno ' . $errNo);
                    continue;
                }
                $json = json_decode((string)$raw, true);
                if ($status === 404) { $deadModels[$model] = true; $last = 'Model Gemini tidak tersedia.'; continue; }
                if ($status === 401 || $status === 403) { $deadKeys[$ki] = true; $last = 'Kunci Gemini ditolak oleh Google.'; continue 2; }
                if ($status === 429) { $last = 'Kuota Gemini sedang penuh. Coba lagi beberapa saat.'; continue 2; }
                if ($status >= 500) {
                    $last = 'Server Gemini sedang sibuk (kelebihan permintaan di Google).';
                    error_log('[gemini] ' . $model . ' HTTP ' . $status . ' ' . substr(preg_replace('/\s+/', ' ', (string)$raw), 0, 200));
                    continue;
                }
                if ($status >= 400 || !is_array($json)) {
                    $last = 'Gemini mengembalikan galat (' . $status . ').';
                    error_log('[gemini] ' . $model . ' HTTP ' . $status . ' ' . substr(preg_replace('/\s+/', ' ', (string)$raw), 0, 300));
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
        if (count($deadKeys) >= count($cfg['keys'])) break;
        // Jeda singkat sebelum putaran berikutnya (lonjakan beban di Google biasanya sementara).
        if ($remaining() > 12) usleep(2000000);
    }
    throw new GeminiException($last);
}
