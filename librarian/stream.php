<?php
/**
 * librarian/stream.php — Librarian E-Book File Streamer (Pure NAS via `code`)
 * Streams a .pdf or .epub file directly from NAS storage by `book_code`.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/nas_helper.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'librarian') {
    http_response_code(403);
    exit('Access denied.');
}

$bookCode = trim((string) ($_GET['code'] ?? ($_GET['book_code'] ?? ($_GET['ebook_id'] ?? ''))));

// Release session lock so streaming never blocks concurrent requests
session_write_close();

$entry    = $bookCode !== '' ? findNasBookEntryByCode($bookCode) : null;
$filePath = $entry ? $entry['file_path'] : '';

if (!$entry || empty($filePath) || !is_file($filePath)) {
    http_response_code(404);
    exit('E-Book file not found on library NAS storage.');
}
$ext      = strtolower($entry['ext']);
$mime     = ($ext === 'epub') ? 'application/epub+zip' : 'application/pdf';
$size     = filesize($filePath);

header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline; filename="' . rawurlencode(basename($filePath)) . '"');

$start  = 0;
$end    = $size - 1;
$length = $size;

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
