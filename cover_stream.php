<?php
/**
 * cover_stream.php — Option 3 Live Cover Byte-Range & Embedded EPUB Cover Streamer
 *
 * Zero cover files stored on disk or NAS:
 * - For `.epub` files: streams the embedded cover image bytes directly out of the `.epub` ZIP in memory.
 * - For `.pdf` files: streams HTTP Byte-Ranges (`206 Partial Content`) so `pdf.js` can render Page 1 live.
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/nas_helper.php';

if (empty($_SESSION['role']) || !in_array($_SESSION['role'], ['student', 'librarian'], true)) {
    http_response_code(403);
    exit('Access denied.');
}

$bookCode = trim((string) ($_GET['code'] ?? ''));

// Release session lock immediately so multiple cover renders run concurrently without blocking
session_write_close();

$entry = findNasBookEntryByCode($bookCode);
if (!$entry || empty($entry['file_path']) || !is_file($entry['file_path'])) {
    http_response_code(404);
    exit('Book file not found on NAS.');
}

$filePath = $entry['file_path'];
$ext      = strtolower($entry['ext']);

// 1. EPUB: Stream internal cover image straight from the ZIP archive in memory (no disk writes)
if ($ext === 'epub') {
    if (!class_exists('ZipArchive') || isEpubLocked($filePath)) {
        http_response_code(404);
        exit;
    }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        http_response_code(404);
        exit;
    }
    $opfPath = findEpubOpfPath($zip);
    if ($opfPath === null) {
        $zip->close();
        http_response_code(404);
        exit;
    }
    $opfXml = $zip->getFromName($opfPath);
    if ($opfXml === false) {
        $zip->close();
        http_response_code(404);
        exit;
    }

    $dom = new DOMDocument();
    $prevErr = libxml_use_internal_errors(true);
    $okXml = $dom->loadXML($opfXml);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErr);

    if (!$okXml) {
        $zip->close();
        http_response_code(404);
        exit;
    }

    $xp = new DOMXPath($dom);
    $coverZipPath = findEpubCoverZipPath($zip, $xp, $opfPath);
    $coverBytes   = ($coverZipPath !== null) ? $zip->getFromName($coverZipPath) : false;
    $zip->close();

    if ($coverBytes === false || $coverBytes === '') {
        http_response_code(404);
        exit;
    }

    $imgExt = strtolower(pathinfo((string) $coverZipPath, PATHINFO_EXTENSION));
    $mime   = 'image/jpeg';
    if ($imgExt === 'png') {
        $mime = 'image/png';
    } elseif ($imgExt === 'webp') {
        $mime = 'image/webp';
    } elseif ($imgExt === 'gif') {
        $mime = 'image/gif';
    }

    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=3600');
    header('Content-Length: ' . strlen($coverBytes));
    echo $coverBytes;
    exit;
}

// 2. PDF: Stream via HTTP Byte-Ranges (`206 Partial Content`) so `pdf.js` renders Page 1 live
if (isPdfEncrypted($filePath)) {
    http_response_code(404);
    exit;
}

$size   = filesize($filePath);
$start  = 0;
$end    = $size - 1;
$length = $size;

header('Content-Type: application/pdf');
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline; filename="' . rawurlencode($entry['filename']) . '"');

if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', $_SERVER['HTTP_RANGE'], $matches)) {
    if ($matches[1] !== '') {
        $start = (int) $matches[1];
    }
    if ($matches[2] !== '') {
        $end = (int) $matches[2];
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */{$size}");
        exit;
    }
    $length = $end - $start + 1;
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
}

header('Content-Length: ' . $length);

$fp = fopen($filePath, 'rb');
if ($fp) {
    if ($start > 0) {
        fseek($fp, $start);
    }
    $remaining = $length;
    $chunkSize = 65536;
    while (!feof($fp) && $remaining > 0) {
        $read = min($chunkSize, $remaining);
        $buf  = fread($fp, $read);
        if ($buf === false) {
            break;
        }
        echo $buf;
        $remaining -= strlen($buf);
        flush();
    }
    fclose($fp);
}
exit;
