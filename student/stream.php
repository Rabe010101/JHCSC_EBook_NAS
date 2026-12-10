<?php
/**
 * student/stream.php — Protected E-Book File Streamer
 * Streams a .pdf or .epub file from the NAS drive ONLY if the logged-in user
 * holds an active, non-expired digital loan (`ebook_loans.book_code`).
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

if ($loanId <= 0) {
    http_response_code(400);
    exit('Invalid or missing loan ID. Please borrow the e-book before opening the reader.');
}

expireOverdueLoans($pdo);

$stmt = $pdo->prepare("
    SELECT loan_id, book_code
    FROM ebook_loans
    WHERE loan_id = ? AND student_id = ? AND status = 'active' AND expires_at > NOW()
    LIMIT 1
");
$stmt->execute([$loanId, $studentId]);
$row = $stmt->fetch();

$entry    = $row ? findNasBookEntryByCode((string) $row['book_code']) : null;
$filePath = $entry ? $entry['file_path'] : '';

if (!$row || !$entry || empty($filePath) || !is_file($filePath)) {
    http_response_code(404);
    exit('E-Book file not found or digital loan has expired.');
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
