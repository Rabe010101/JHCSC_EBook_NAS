<?php
/**
 * student/stream.php — Protected E-Book File Streamer
 * Streams a .pdf or .epub file from the NAS drive ONLY if the logged-in user
 * holds an active, non-expired digital loan (`ebook_loans`).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/loan_helper.php';
require_once __DIR__ . '/../includes/nas_helper.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    http_response_code(403);
    exit('Access denied.');
}

$studentId = (int) ($_SESSION['student_id'] ?? 0);
$loanId    = (int) ($_GET['loan_id'] ?? 0);

// Release session lock immediately so concurrent AJAX bookmark updates never block
session_write_close();

expireOverdueLoans($pdo);

$stmt = $pdo->prepare("
    SELECT el.loan_id, e.file_path, e.title
    FROM ebook_loans el
    INNER JOIN ebooks e ON e.ebook_id = el.ebook_id
    WHERE el.loan_id = ? AND el.student_id = ? AND el.status = 'active' AND el.expires_at > NOW()
    LIMIT 1
");
$stmt->execute([$loanId, $studentId]);
$row = $stmt->fetch();

$filePath = $row ? resolveEbookPhysicalPath($row['file_path']) : '';

if (!$row || empty($filePath) || !is_file($filePath)) {
    http_response_code(404);
    exit('E-Book file not found or digital loan has expired.');
}
$ext      = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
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
