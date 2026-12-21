<?php
// ============================================
// includes/pptx.php — Ekstraksi slide dari berkas PowerPoint (.pptx)
// Membaca judul, isi teks (poin/tabel), catatan pembicara, dan gambar raster per slide
// tanpa LibreOffice. Format lama .ppt (biner) tidak didukung.
// ============================================

const PPTX_MAX_SLIDES        = 150;
const PPTX_MAX_XML_BYTES     = 5 * 1024 * 1024;
const PPTX_MAX_IMAGE_BYTES   = 6 * 1024 * 1024;
const PPTX_MAX_IMAGES_SLIDE  = 4;
const PPTX_NS = [
    'p' => 'http://schemas.openxmlformats.org/presentationml/2006/main',
    'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
    'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
    'rel' => 'http://schemas.openxmlformats.org/package/2006/relationships',
];

class PptxException extends RuntimeException {}

function _pptxRead(ZipArchive $zip, string $name, int $limit): ?string {
    $stat = $zip->statName($name);
    if ($stat === false) return null;
    if ((int)$stat['size'] > $limit) throw new PptxException('Bagian berkas terlalu besar: ' . basename($name));
    $data = $zip->getFromName($name);
    return $data === false ? null : $data;
}

function _pptxDom(?string $xml): ?DOMXPath {
    if ($xml === null || $xml === '') return null;
    $dom = new DOMDocument();
    // LIBXML_NONET: jangan memuat entitas eksternal.
    if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) return null;
    $xp = new DOMXPath($dom);
    foreach (PPTX_NS as $prefix => $uri) $xp->registerNamespace($prefix, $uri);
    return $xp;
}

/** Normalisasi path relatif target relasi terhadap direktori sumber. */
function _pptxResolve(string $baseDir, string $target): string {
    if (str_starts_with($target, '/')) return ltrim($target, '/');
    $parts = [];
    foreach (explode('/', $baseDir . '/' . $target) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($parts); continue; }
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function _pptxRels(ZipArchive $zip, string $partPath): array {
    $dir = dirname($partPath);
    $relsPath = $dir . '/_rels/' . basename($partPath) . '.rels';
    $xp = _pptxDom(_pptxRead($zip, $relsPath, PPTX_MAX_XML_BYTES));
    $out = [];
    if (!$xp) return $out;
    foreach ($xp->query('//rel:Relationship') as $rel) {
        /** @var DOMElement $rel */
        if ($rel->getAttribute('TargetMode') === 'External') continue;
        $out[$rel->getAttribute('Id')] = [
            'type'   => $rel->getAttribute('Type'),
            'target' => _pptxResolve($dir, $rel->getAttribute('Target')),
        ];
    }
    return $out;
}

function _pptxCleanText(string $s): string {
    $s = preg_replace('/[\x{00A0}\x{2007}\x{202F}]/u', ' ', $s);
    $s = preg_replace('/[ \t]+/u', ' ', $s);
    return trim($s);
}

/** Kumpulan baris teks dari node (paragraf a:p), dengan indentasi untuk level poin. */
function _pptxParagraphs(DOMXPath $xp, DOMNode $ctx): array {
    $lines = [];
    foreach ($xp->query('.//a:p', $ctx) as $p) {
        $text = '';
        foreach ($xp->query('.//a:t|.//a:br', $p) as $node) {
            $text .= $node->localName === 'br' ? ' ' : $node->textContent;
        }
        $text = _pptxCleanText($text);
        if ($text === '') continue;
        $lvl = 0;
        $pPr = $xp->query('./a:pPr', $p)->item(0);
        if ($pPr instanceof DOMElement && $pPr->hasAttribute('lvl')) $lvl = min(4, (int)$pPr->getAttribute('lvl'));
        $lines[] = str_repeat('  ', $lvl) . $text;
    }
    return $lines;
}

/**
 * Uraikan berkas .pptx. Mengembalikan daftar slide:
 * [ ['slide_no'=>1,'hidden'=>false,'title'=>..,'body'=>..,'notes'=>..,'images'=>[['ext'=>'png','data'=>bytes], ...]], ... ]
 * 'hidden' = slide disembunyikan di PowerPoint (show="0"); LibreOffice tidak merendernya.
 */
function pptxExtractSlides(string $path): array {
    if (!class_exists('ZipArchive')) throw new PptxException('Ekstensi ZIP PHP tidak tersedia di server.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new PptxException('Berkas bukan PowerPoint .pptx yang valid. Simpan ulang sebagai .pptx lalu unggah kembali.');

    try {
        $presPath = 'ppt/presentation.xml';
        $pres = _pptxDom(_pptxRead($zip, $presPath, PPTX_MAX_XML_BYTES));
        if (!$pres) throw new PptxException('Struktur presentasi tidak ditemukan. Pastikan berkas berformat .pptx.');
        $presRels = _pptxRels($zip, $presPath);

        $slidePaths = [];
        foreach ($pres->query('//p:sldIdLst/p:sldId') as $sid) {
            /** @var DOMElement $sid */
            $rid = $sid->getAttributeNS(PPTX_NS['r'], 'id');
            if (isset($presRels[$rid])) $slidePaths[] = $presRels[$rid]['target'];
        }
        if (!$slidePaths) throw new PptxException('Presentasi tidak memiliki slide.');
        if (count($slidePaths) > PPTX_MAX_SLIDES) throw new PptxException('Maksimal ' . PPTX_MAX_SLIDES . ' slide per berkas.');

        $slides = [];
        foreach ($slidePaths as $i => $slidePath) {
            $xp = _pptxDom(_pptxRead($zip, $slidePath, PPTX_MAX_XML_BYTES));
            if (!$xp) continue;
            $rels = _pptxRels($zip, $slidePath);
            $rootEl = $xp->document->documentElement;
            $hidden = $rootEl instanceof DOMElement && $rootEl->getAttribute('show') === '0';

            $titleLines = [];
            $bodyLines  = [];
            $tree = $xp->query('//p:cSld/p:spTree')->item(0);
            if ($tree) {
                foreach ($xp->query('.//p:sp', $tree) as $sp) {
                    $ph = $xp->query('./p:nvSpPr/p:nvPr/p:ph', $sp)->item(0);
                    $phType = $ph instanceof DOMElement ? $ph->getAttribute('type') : '';
                    if (in_array($phType, ['sldNum', 'dt', 'ftr'], true)) continue;
                    $lines = _pptxParagraphs($xp, $sp);
                    if (in_array($phType, ['title', 'ctrTitle'], true)) $titleLines = array_merge($titleLines, $lines);
                    else $bodyLines = array_merge($bodyLines, $lines);
                }
                // Tabel (graphicFrame) — tiap baris tabel digabung dengan " | ".
                foreach ($xp->query('.//a:tbl/a:tr', $tree) as $tr) {
                    $cells = [];
                    foreach ($xp->query('./a:tc', $tr) as $tc) $cells[] = implode(' ', array_map('trim', _pptxParagraphs($xp, $tc)));
                    $row = trim(implode(' | ', $cells), " |");
                    if ($row !== '') $bodyLines[] = $row;
                }
            }

            $notes = '';
            $images = [];
            foreach ($rels as $rel) {
                if (str_ends_with($rel['type'], '/notesSlide') && $notes === '') {
                    $nx = _pptxDom(_pptxRead($zip, $rel['target'], PPTX_MAX_XML_BYTES));
                    if ($nx) {
                        $noteLines = [];
                        foreach ($nx->query('//p:sp') as $sp) {
                            $ph = $nx->query('./p:nvSpPr/p:nvPr/p:ph', $sp)->item(0);
                            if ($ph instanceof DOMElement && $ph->getAttribute('type') !== 'body') continue;
                            $noteLines = array_merge($noteLines, _pptxParagraphs($nx, $sp));
                        }
                        $notes = implode("\n", $noteLines);
                    }
                }
            }
            // Gambar mengikuti urutan kemunculan p:pic di slide.
            foreach ($xp->query('//p:pic/p:blipFill/a:blip') as $blip) {
                if (count($images) >= PPTX_MAX_IMAGES_SLIDE) break;
                /** @var DOMElement $blip */
                $rid = $blip->getAttributeNS(PPTX_NS['r'], 'embed');
                $target = $rels[$rid]['target'] ?? '';
                $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
                if ($ext === 'jpeg') $ext = 'jpg';
                if (!in_array($ext, ['png', 'jpg', 'gif', 'webp'], true)) continue;
                $stat = $zip->statName($target);
                if ($stat === false || (int)$stat['size'] > PPTX_MAX_IMAGE_BYTES || (int)$stat['size'] < 200) continue;
                $data = $zip->getFromName($target);
                if ($data === false) continue;
                $hash = sha1($data);
                if (isset($images[$hash])) continue;
                $images[$hash] = ['ext' => $ext, 'data' => $data];
            }

            $slides[] = [
                'slide_no' => $i + 1,
                'hidden'   => $hidden,
                'title'    => mb_substr(_pptxCleanText(implode(' ', $titleLines)), 0, 250),
                'body'     => mb_substr(implode("\n", $bodyLines), 0, 20000),
                'notes'    => mb_substr($notes, 0, 8000),
                'images'   => array_values($images),
            ];
        }
        if (!$slides) throw new PptxException('Tidak ada slide yang dapat dibaca dari berkas ini.');
        return $slides;
    } finally {
        $zip->close();
    }
}
