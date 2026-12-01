<?php
/**
 * includes/loan_helper.php — Digital Loan Expiration, Borrowing, Bookmarks & Favorites
 * Works with `ebook_loans`, `reading_logs`, and `student_favorites`.
 */

/**
 * Automatically mark any digital loan whose `expires_at` timestamp has passed as 'expired'.
 */
function expireOverdueLoans(PDO $pdo): void {
    $pdo->exec("UPDATE ebook_loans SET status = 'expired' WHERE status = 'active' AND expires_at <= NOW()");
}

/**
 * Borrow an e-book for a given number of days (default: 7 days).
 * If the student already has an active loan for this e-book, returns the existing loan_id.
 * Also initializes a row in `reading_logs` (last_page = 1).
 */
function borrowEbook(PDO $pdo, int $studentId, int $ebookId, int $days = 7): int {
    expireOverdueLoans($pdo);

    // Fixed 1-week (7 days) digital borrowing rule
    $days = 7;

    // Check if an active loan already exists for this student + e-book
    $chk = $pdo->prepare("
        SELECT loan_id
        FROM ebook_loans
        WHERE student_id = ? AND ebook_id = ? AND status = 'active' AND expires_at > NOW()
        LIMIT 1
    ");
    $chk->execute([$studentId, $ebookId]);
    $existingId = $chk->fetchColumn();
    if ($existingId) {
        return (int) $existingId;
    }

    // Insert new timed digital loan
    $ins = $pdo->prepare("
        INSERT INTO ebook_loans (student_id, ebook_id, borrowed_at, expires_at, status)
        VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY), 'active')
    ");
    $ins->execute([$studentId, $ebookId, $days]);
    $newLoanId = (int) $pdo->lastInsertId();

    return $newLoanId;
}

/**
 * Toggle an e-book in `student_favorites`. Returns true if added, false if removed.
 */
function toggleFavoriteEbook(PDO $pdo, int $studentId, int $ebookId): bool {
    $chk = $pdo->prepare("SELECT favorite_id FROM student_favorites WHERE student_id = ? AND ebook_id = ? LIMIT 1");
    $chk->execute([$studentId, $ebookId]);
    $favId = $chk->fetchColumn();

    if ($favId) {
        $del = $pdo->prepare("DELETE FROM student_favorites WHERE favorite_id = ?");
        $del->execute([(int) $favId]);
        return false;
    } else {
        $ins = $pdo->prepare("INSERT INTO student_favorites (student_id, ebook_id, created_at) VALUES (?, ?, NOW())");
        $ins->execute([$studentId, $ebookId]);
        return true;
    }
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
