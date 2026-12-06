<?php
/**
 * student/loans.php — My Borrowed Books (`ebook_loans` & `reading_logs` via `book_code`)
 * Displays active timed digital loans with resume bookmarks, plus expired loan history.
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

$hydratedCache = [];
$resolveBook   = static function (string $code) use (&$hydratedCache): ?array {
    $norm = strtoupper(trim($code));
    if ($norm === '') {
        return null;
    }
    if (!array_key_exists($norm, $hydratedCache)) {
        $hydratedCache[$norm] = getCachedNasBookByCode($norm);
    }
    return $hydratedCache[$norm];
};

// Fetch Active Loans (`status = 'active'` and `expires_at > NOW()`)
$stmtActive = $pdo->prepare("
    SELECT el.loan_id,
           el.book_code,
           el.borrowed_at,
           el.expires_at,
           el.status AS loan_status,
           rl.log_id,
           COALESCE(rl.last_page, 1) AS last_page,
           rl.last_read_at
    FROM ebook_loans el
    LEFT JOIN reading_logs rl ON rl.loan_id = el.loan_id
    WHERE el.student_id = ? AND el.status = 'active' AND el.expires_at > NOW()
    ORDER BY COALESCE(rl.last_read_at, el.borrowed_at) DESC
");
$stmtActive->execute([$studentId]);

$activeLoans   = [];
$activeLoanMap = [];
foreach ($stmtActive->fetchAll() as $row) {
    $book = $resolveBook((string) $row['book_code']);
    if (!$book) {
        continue;
    }
    $merged = array_merge($book, $row);
    $merged['has_read'] = !empty($row['log_id']);
    $codeKey = strtoupper((string) $book['book_code']);
    $activeLoans[] = $merged;
    $activeLoanMap[$codeKey] = $merged;
}

// Fetch Expired Loan History (`status = 'expired'`)
$stmtExpired = $pdo->prepare("
    SELECT el.loan_id,
           el.book_code,
           el.borrowed_at,
           el.expires_at,
           el.status AS loan_status,
           rl.log_id,
           COALESCE(rl.last_page, 1) AS last_page,
           rl.last_read_at
    FROM ebook_loans el
    LEFT JOIN reading_logs rl ON rl.loan_id = el.loan_id
    WHERE el.student_id = ? AND el.status = 'expired'
    ORDER BY el.expires_at DESC
    LIMIT 25
");
$stmtExpired->execute([$studentId]);

$expiredLoans = [];
foreach ($stmtExpired->fetchAll() as $row) {
    $book = $resolveBook((string) $row['book_code']);
    if (!$book) {
        continue;
    }
    $expiredLoans[] = array_merge($book, $row);
}

// Fetch favorites map for this student: BOOK_CODE => true
$favMap = [];
$stmtMyFavs = $pdo->prepare("SELECT book_code FROM student_favorites WHERE student_id = ?");
$stmtMyFavs->execute([$studentId]);
foreach ($stmtMyFavs->fetchAll(PDO::FETCH_COLUMN) as $favCode) {
    $favMap[strtoupper((string) $favCode)] = true;
}

$activeNav = 'loans';
$pageTitle = 'My Borrowed Books — JHCSC E-Books';
$currentTab = ($_GET['tab'] ?? 'active') === 'expired' ? 'expired' : 'active';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <div class="page-header">
        <div>
            <h1 class="page-title">My Borrowed Books</h1>
        </div>
    </div>

    <!-- Active / Expired Tabs -->
    <div class="tab-nav" style="margin-bottom: 1.35rem;">
        <button type="button" class="tab-nav-btn <?= $currentTab === 'active' ? 'active' : '' ?>" id="tabBtnActive" data-status-tab="active" onclick="switchLoanTab('active')">
            Active Books <span class="tab-pill-count"><?= count($activeLoans) ?></span>
        </button>
        <button type="button" class="tab-nav-btn tab-archived <?= $currentTab === 'expired' ? 'active' : '' ?>" id="tabBtnExpired" data-status-tab="expired" onclick="switchLoanTab('expired')">
            Expired Books <span class="tab-pill-count"><?= count($expiredLoans) ?></span>
        </button>
    </div>

    <!-- Active Borrowed Books Panel (Card Grid) -->
    <div id="panelActive" style="<?= $currentTab === 'active' ? '' : 'display: none;' ?>">
        <?php if (empty($activeLoans)): ?>
            <div class="card" style="padding: 2.75rem 1.5rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                <h3 style="font-size: 1.05rem; color: var(--text); margin-bottom: 0.35rem;">No Active Borrowed Books</h3>
                <p style="font-size: 0.88rem; margin-bottom: 1.15rem;">
                    You don't have any active borrowed books right now.
                </p>
                <a href="browse.php" class="btn btn-green">Explore Catalog</a>
            </div>
        <?php else: ?>
            <div class="ebook-grid" id="student-active-loans-grid">
                <?php foreach ($activeLoans as $loan): ?>
                    <?php
                    $codeKey  = strtoupper((string) $loan['book_code']);
                    $activeLn = $activeLoanMap[$codeKey] ?? null;
                    renderStudentEbookCard($loan, [
                        'active_loan' => $activeLn,
                        'is_fav'      => isset($favMap[$codeKey]),
                    ]);
                    ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Expired Loans Panel (Card Grid) -->
    <div id="panelExpired" style="<?= $currentTab === 'expired' ? '' : 'display: none;' ?>">
        <?php if (empty($expiredLoans)): ?>
            <div class="card" style="padding: 2.75rem 1.5rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                No expired digital loans yet.
            </div>
        <?php else: ?>
            <div class="ebook-grid" id="student-expired-loans-grid">
                <?php foreach ($expiredLoans as $loan): ?>
                    <?php
                    $codeKey  = strtoupper((string) $loan['book_code']);
                    $activeLn = $activeLoanMap[$codeKey] ?? null;
                    renderStudentEbookCard($loan, [
                        'active_loan'  => $activeLn,
                        'expired_loan' => $activeLn ? null : [
                            'expires_at' => $loan['expires_at'],
                            'has_read'   => !empty($loan['log_id']),
                            'last_page'  => (int) ($loan['last_page'] ?? 1),
                        ],
                        'is_fav'       => isset($favMap[$codeKey]),
                    ]);
                    ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</main>

<?php renderStudentBookDetailModal(['defaultIsFav' => false, 'removeCardOnUnfav' => false]); ?>

<script>
function switchLoanTab(tab) {
    const btnActive = document.getElementById('tabBtnActive');
    const btnExpired = document.getElementById('tabBtnExpired');
    const panelActive = document.getElementById('panelActive');
    const panelExpired = document.getElementById('panelExpired');

    if (tab === 'active') {
        btnActive.classList.add('active');
        btnExpired.classList.remove('active');
        panelActive.style.display = '';
        panelExpired.style.display = 'none';
        if (typeof window.initLiveBookCovers === 'function') window.initLiveBookCovers(panelActive);
    } else {
        btnActive.classList.remove('active');
        btnExpired.classList.add('active');
        panelActive.style.display = 'none';
        panelExpired.style.display = '';
        if (typeof window.initLiveBookCovers === 'function') window.initLiveBookCovers(panelExpired);
    }

    try {
        const url = new URL(window.location);
        if (tab === 'expired') {
            url.searchParams.set('tab', 'expired');
        } else {
            url.searchParams.delete('tab');
        }
        window.history.replaceState({}, '', url);
    } catch (e) {}
}
</script>
</body>
</html>
