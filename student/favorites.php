<?php
/**
 * student/favorites.php — Saved Favorites (`student_favorites`)
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/loan_helper.php';
require_once __DIR__ . '/includes/book_detail_helper.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: ../index.php');
    exit;
}

$studentId = (int) ($_SESSION['student_id'] ?? 0);
expireOverdueLoans($pdo);

// Fetch favorited e-books
$stmtFavs = $pdo->prepare("
    SELECT sf.favorite_id,
           sf.created_at AS favorited_at,
           e.*,
           s.subject_name AS subject,
           s.campus
    FROM student_favorites sf
    INNER JOIN ebooks e ON e.ebook_id = sf.ebook_id
    INNER JOIN subjects s ON s.subject_id = e.subject_id
    WHERE sf.student_id = ? AND e.status = 'active'
    ORDER BY sf.created_at DESC
");
$stmtFavs->execute([$studentId]);
$favorites = $stmtFavs->fetchAll();

// Fetch active loans map for this student
$activeLoanMap = [];
$stmtMyLoans = $pdo->prepare("
    SELECT el.ebook_id, el.loan_id, el.expires_at, rl.log_id, COALESCE(rl.last_page, 1) AS last_page
    FROM ebook_loans el
    LEFT JOIN reading_logs rl ON rl.loan_id = el.loan_id
    WHERE el.student_id = ? AND el.status = 'active' AND el.expires_at > NOW()
");
$stmtMyLoans->execute([$studentId]);
foreach ($stmtMyLoans->fetchAll() as $row) {
    $row['has_read'] = !empty($row['log_id']);
    $activeLoanMap[(int) $row['ebook_id']] = $row;
}

$activeNav = 'favorites';
$pageTitle = 'Favorites — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <div class="page-header">
        <div>
            <h1 class="page-title">Saved Favorites</h1>
        </div>
    </div>

    <?php if (empty($favorites)): ?>
        <div class="card" style="text-align: center; padding: 3rem 1.5rem; color: var(--text-muted);">
            <h3 style="font-size: 1.05rem; color: var(--text); margin-bottom: 0.35rem;">No Favorites Yet</h3>
            <p style="font-size: 0.88rem; margin-bottom: 1.15rem;">
                Click the heart icon on any book in the catalog to save it here.
            </p>
            <a href="browse.php" class="btn btn-green">Explore Catalog</a>
        </div>
    <?php else: ?>
        <form data-live-filter-form="#student-fav-grid" data-page-size="12" style="display: none;"></form>

        <div class="ebook-grid" id="student-fav-grid">
            <?php foreach ($favorites as $book): ?>
                <?php
                $ebookId  = (int) $book['ebook_id'];
                renderStudentEbookCard($book, [
                    'active_loan'          => $activeLoanMap[$ebookId] ?? null,
                    'is_fav'               => true,
                    'card_id'              => 'fav-card-' . $ebookId,
                    'include_search_attrs' => true,
                ]);
                ?>
            <?php endforeach; ?>
        </div>
        <div class="pagination-bar" data-pagination style="display: none; margin-top: 1.5rem; margin-bottom: 1.5rem;"></div>
    <?php endif; ?>
</main>

<?php renderStudentBookDetailModal(['defaultIsFav' => true, 'removeCardOnUnfav' => true]); ?>
</body>
</html>
