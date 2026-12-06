<?php
/**
 * librarian/dashboard.php — Librarian Administration Overview (Pure NAS + 5 User/Loan Tables)
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/nas_helper.php';

// Protect Librarian route
if (empty($_SESSION['role']) || $_SESSION['role'] !== 'librarian') {
    header('Location: ../index.php');
    exit;
}

$librarianId = (int) ($_SESSION['librarian_id'] ?? 1);
autoDiscoverNasBooks($pdo, $librarianId);

$establishedSubjects = getAllEstablishedSubjects();
$subjectsMap         = [];
foreach ($establishedSubjects as $s) {
    $subjectsMap[$s['subject_key']] = $s;
}
$activeEntries = listNasEbookEntries('active');

// Live counts from Pure NAS + MySQL user/loan tables
$totalSubjects = count($establishedSubjects);
$totalEbooks   = count($activeEntries);
$activeLoans   = (int) $pdo->query("SELECT COUNT(*) FROM ebook_loans WHERE status = 'active' AND expires_at > NOW()")->fetchColumn();
$totalStudents = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE status = 'active'")->fetchColumn();

// Hydrate only the 6 most recently modified/added NAS e-books via the synchronized metadata cache
usort($activeEntries, static function (array $a, array $b): int {
    if ($b['mtime'] !== $a['mtime']) {
        return $b['mtime'] <=> $a['mtime'];
    }
    return strnatcasecmp($b['book_code'], $a['book_code']);
});
$recentEbooks = [];
foreach (array_slice($activeEntries, 0, 6) as $entry) {
    $cachedRow = getCachedNasBookByCode($entry['book_code']);
    if ($cachedRow) {
        $recentEbooks[] = $cachedRow;
    }
}

$activeNav = 'dashboard';
$pageTitle = 'Librarian Dashboard — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <div class="page-header">
        <div>
            <h1 class="page-title">Welcome, <?= htmlspecialchars($_SESSION['first_name'] ?? 'Librarian') ?>!</h1>
        </div>
    </div>

    <?php
    $overviewCards = [
        [
            'href'      => 'subjects.php',
            'variant'   => 'amber',
            'label'     => 'Subjects',
            'value'     => $totalSubjects,
            'title'     => 'Go to Subjects',
            'icon_path' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path><line x1="7" y1="7" x2="7.01" y2="7"></line>',
        ],
        [
            'href'      => 'ebooks.php?tab=active',
            'variant'   => 'green',
            'label'     => 'Active E-Books',
            'value'     => $totalEbooks,
            'title'     => 'Go to Active E-Books',
            'icon_path' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>',
        ],
        [
            'href'      => 'loans.php?tab=log&status=active',
            'variant'   => 'blue',
            'label'     => 'Active Digital Loans',
            'value'     => $activeLoans,
            'title'     => 'Go to Active Digital Loans',
            'icon_path' => '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>',
        ],
        [
            'href'      => 'users.php?tab=active',
            'variant'   => 'purple',
            'label'     => 'Registered Students',
            'value'     => $totalStudents,
            'title'     => 'Go to Registered Students',
            'icon_path' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path>',
        ],
    ];
    ?>

    <div class="stats-grid">
        <?php foreach ($overviewCards as $card): ?>
            <a
                href="<?= htmlspecialchars($card['href']) ?>"
                class="stat-card stat-card-<?= $card['variant'] ?>"
                title="<?= htmlspecialchars($card['title']) ?>"
            >
                <div class="stat-card-inner">
                    <div>
                        <div class="stat-label"><?= htmlspecialchars($card['label']) ?></div>
                        <div class="stat-value"><?= (int) $card['value'] ?></div>
                    </div>
                    <div class="stat-icon-box stat-icon-<?= $card['variant'] ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <?= $card['icon_path'] ?>
                        </svg>
                    </div>
                </div>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- Recently Added E-Books -->
    <div class="card" style="margin-top: 1.5rem; padding: 0; overflow: hidden;">
        <div style="padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
            <div>
                <h2 style="font-size: 1.05rem; font-weight: 700;">Recently Added E-Books</h2>
                <p style="font-size: 0.82rem; color: var(--text-muted);">
                    Latest e-books read directly from NAS storage.
                </p>
            </div>
            <a href="ebooks.php" class="btn btn-sm btn-secondary">View All E-Books &rarr;</a>
        </div>

        <?php if (empty($recentEbooks)): ?>
            <div style="padding: 2.25rem 1.5rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                No e-books in NAS storage yet. Head over to <a href="ebooks.php" style="color: var(--primary); font-weight: 600;">E-Books</a> to upload new e-books.
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Book Code</th>
                            <th>Subject</th>
                            <th>Format</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentEbooks as $book): ?>
                            <?php
                            $ext      = strtoupper((string) ($book['ext'] ?? pathinfo($book['file_path'], PATHINFO_EXTENSION)));
                            $bookCode = (string) ($book['book_code'] ?? '');
                            ?>
                            <tr data-book-code="<?= htmlspecialchars($bookCode) ?>" title="Double-click to open in reader">
                                <td style="font-weight: 600;">
                                    <a href="reader.php?code=<?= urlencode($bookCode) ?>" class="ebook-title-link">
                                        <?= htmlspecialchars($book['title']) ?>
                                    </a>
                                </td>
                                <td><span class="code-pill"><?= htmlspecialchars($bookCode) ?></span></td>
                                <td><span class="badge badge-green"><?= htmlspecialchars($book['subject']) ?></span></td>
                                <td><span class="badge <?= $ext === 'EPUB' ? 'badge-amber' : 'badge-blue' ?>"><?= htmlspecialchars($ext ?: 'FILE') ?></span></td>
                                <td>
                                    <span class="badge <?= $book['status'] === 'active' ? 'badge-green' : 'badge-gray' ?>">
                                        <?= ucfirst(htmlspecialchars($book['status'])) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
