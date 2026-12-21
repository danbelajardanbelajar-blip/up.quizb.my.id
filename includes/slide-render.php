<?php
// ============================================
// includes/slide-render.php — Render slide PowerPoint menjadi gambar (LibreOffice → PDF → JPEG)
// Membutuhkan paket server: libreoffice-impress-nogui dan poppler-utils (pdftoppm).
// ============================================

const SLIDE_RENDER_TIMEOUT = 80;    // detik untuk konversi LibreOffice (di bawah batas nginx 120 dtk)
const SLIDE_RENDER_WIDTH   = 1600;  // lebar gambar slide (px), cukup tajam untuk zoom

class SlideRenderException extends RuntimeException {}

function slideRenderTools(): array {
    static $tools = null;
    if ($tools !== null) return $tools;
    $find = function (array $names): ?string {
        foreach ($names as $n) {
            foreach (['/usr/bin/', '/usr/local/bin/', '/opt/libreoffice/program/'] as $dir) {
                if (is_executable($dir . $n)) return $dir . $n;
            }
        }
        return null;
    };
    return $tools = [
        'soffice'  => $find(['soffice', 'libreoffice']),
        'pdftoppm' => $find(['pdftoppm']),
        'timeout'  => $find(['timeout']),
    ];
}

function slideRenderAvailable(): bool {
    $t = slideRenderTools();
    return $t['soffice'] !== null && $t['pdftoppm'] !== null && function_exists('exec');
}

function _slideRmTree(string $dir): void {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($dir);
}

/**
 * Render berkas .pptx menjadi JPEG per halaman (urutan slide yang tidak disembunyikan).
 * Mengembalikan daftar path absolut JPEG di direktori kerja sementara; pemanggil wajib
 * memanggil slideRenderCleanup($result['workdir']) setelah memindahkan berkas.
 */
function slideRenderDeck(string $pptxPath): array {
    if (!slideRenderAvailable()) throw new SlideRenderException('Perender slide (LibreOffice) belum tersedia di server.');
    $t = slideRenderTools();
    $work = rtrim(sys_get_temp_dir(), '/') . '/quizb-render-' . bin2hex(random_bytes(8));
    if (!@mkdir($work . '/profile', 0700, true)) throw new SlideRenderException('Folder kerja render tidak dapat dibuat.');
    try {
        $deck = $work . '/deck.pptx';
        if (!@copy($pptxPath, $deck)) throw new SlideRenderException('Berkas presentasi tidak dapat disalin untuk dirender.');

        // Profil LibreOffice terpisah per proses agar render paralel tidak saling mengunci.
        $cmd = ($t['timeout'] ? escapeshellarg($t['timeout']) . ' -k 5 ' . SLIDE_RENDER_TIMEOUT . ' ' : '')
             . 'env HOME=' . escapeshellarg($work) . ' ' . escapeshellarg($t['soffice'])
             . ' --headless --norestore --nolockcheck --nodefault --nofirststartwizard'
             . ' ' . escapeshellarg('-env:UserInstallation=file://' . $work . '/profile')
             . ' --convert-to pdf --outdir ' . escapeshellarg($work) . ' ' . escapeshellarg($deck) . ' 2>&1';
        $out = []; $code = 0;
        exec($cmd, $out, $code);
        $pdf = $work . '/deck.pdf';
        if (!is_file($pdf) || filesize($pdf) < 100) {
            error_log('[slide-render] soffice exit ' . $code . ': ' . substr(implode(' ', $out), 0, 400));
            throw new SlideRenderException($code === 124 ? 'Render slide melebihi batas waktu. Coba berkas dengan ukuran lebih kecil.' : 'LibreOffice gagal merender presentasi ini.');
        }

        $cmd = ($t['timeout'] ? escapeshellarg($t['timeout']) . ' 120 ' : '')
             . escapeshellarg($t['pdftoppm']) . ' -jpeg -jpegopt quality=85 -scale-to-x ' . SLIDE_RENDER_WIDTH . ' -scale-to-y -1 '
             . escapeshellarg($pdf) . ' ' . escapeshellarg($work . '/page') . ' 2>&1';
        $out = []; $code = 0;
        exec($cmd, $out, $code);
        $pages = glob($work . '/page-*.jpg') ?: [];
        natsort($pages);
        $pages = array_values($pages);
        if (!$pages) {
            error_log('[slide-render] pdftoppm exit ' . $code . ': ' . substr(implode(' ', $out), 0, 400));
            throw new SlideRenderException('Halaman slide gagal diubah menjadi gambar.');
        }
        return ['workdir' => $work, 'pages' => $pages];
    } catch (Throwable $e) {
        _slideRmTree($work);
        throw $e;
    }
}

function slideRenderCleanup(string $workdir): void {
    if (str_contains($workdir, '/quizb-render-')) _slideRmTree($workdir);
}

/**
 * Pasangkan halaman PDF ke nomor slide asli. LibreOffice tidak mengekspor slide tersembunyi,
 * jadi halaman dipetakan ke slide yang tidak disembunyikan secara berurutan.
 * $hidden: [nomor slide asli (1-based) => bool]. Mengembalikan [nomor slide asli => path halaman].
 */
function slideRenderMapPages(array $pages, array $hidden, int $slideCount): array {
    $visible = [];
    for ($n = 1; $n <= $slideCount; $n++) if (empty($hidden[$n])) $visible[] = $n;
    if (count($pages) === count($visible)) return array_combine($visible, $pages);
    if (count($pages) === $slideCount) return array_combine(range(1, $slideCount), $pages);
    throw new SlideRenderException('Jumlah halaman hasil render (' . count($pages) . ') tidak cocok dengan jumlah slide (' . count($visible) . ').');
}
