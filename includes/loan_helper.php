<?php
/**
 * includes/loan_helper.php — Digital Loan Expiration, Borrowing, Bookmarks & Favorites
 * Works with `ebook_loans` (`book_code`), `reading_logs`, and `student_favorites` (`book_code`).
 */

/**
 * Normalize and sanitize a JHCSC Book Code (e.g. "DUM-IT100-0001").
 */
function sanitizeBookCode(string $bookCode): string {
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($bookCode)));
    return substr($clean, 0, 50);
}

/**
 * Automatically mark any digital loan whose `expires_at` timestamp has passed as 'expired'.
 */
function expireOverdueLoans(PDO $pdo): void {
    $pdo->exec("UPDATE ebook_loans SET status = 'expired' WHERE status = 'active' AND expires_at <= NOW()");
}

/**
 * Borrow an e-book by `book_code` for a fixed 7-day window.
 * If the student already has an active loan for this `book_code`, returns the existing `loan_id`.
 */
function borrowEbook(PDO $pdo, int $studentId, string $bookCode, int $days = 7): int {
    expireOverdueLoans($pdo);

    $code = sanitizeBookCode($bookCode);
    if ($code === '') {
        throw new InvalidArgumentException('Invalid book code.');
    }

    // Fixed 1-week (7 days) digital borrowing rule
    $days = 7;

    // Check if an active loan already exists for this student + book_code
    $chk = $pdo->prepare("
        SELECT loan_id
        FROM ebook_loans
        WHERE student_id = ? AND book_code = ? AND status = 'active' AND expires_at > NOW()
        LIMIT 1
    ");
    $chk->execute([$studentId, $code]);
    $existingId = $chk->fetchColumn();
    if ($existingId) {
        return (int) $existingId;
    }

    // Insert new timed digital loan keyed by book_code
    $ins = $pdo->prepare("
        INSERT INTO ebook_loans (student_id, book_code, borrowed_at, expires_at, status)
        VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY), 'active')
    ");
    $ins->execute([$studentId, $code, $days]);

    return (int) $pdo->lastInsertId();
}

/**
 * Toggle an e-book by `book_code` in `student_favorites`. Returns true if added, false if removed.
 */
function toggleFavoriteEbook(PDO $pdo, int $studentId, string $bookCode): bool {
    $code = sanitizeBookCode($bookCode);
    if ($code === '') {
        return false;
    }

    $chk = $pdo->prepare("SELECT favorite_id FROM student_favorites WHERE student_id = ? AND book_code = ? LIMIT 1");
    $chk->execute([$studentId, $code]);
    $favId = $chk->fetchColumn();

    if ($favId) {
        $del = $pdo->prepare("DELETE FROM student_favorites WHERE favorite_id = ?");
        $del->execute([(int) $favId]);
        return false;
    }

    $ins = $pdo->prepare("INSERT INTO student_favorites (student_id, book_code, created_at) VALUES (?, ?, NOW())");
    $ins->execute([$studentId, $code]);
    return true;
}

/**
 * Human-readable remaining time for an active loan.
 */
function formatRemainingTime(string $expiresAt): string {
    $now = new DateTime();
    $exp = new DateTime($expiresAt);
    if ($exp <= $now) {
        return 'Expired';
    }
    $diff = $now->diff($exp);
    if ($diff->days > 0) {
        return $diff->days . 'd ' . $diff->h . 'h left';
    }
    if ($diff->h > 0) {
        return $diff->h . 'h ' . $diff->i . 'm left';
    }
    return max(1, $diff->i) . 'm left';
}