<?php
/**
 * student/browse.php — Digital Library Catalog
 * Allows users to browse/search active e-books, view book details, save favorites (`student_favorites`),
 * and borrow e-books for fixed 1-day timed digital access (`ebook_loans`).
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

// Handle POST Actions (Borrow E-Book or Toggle Favorite)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $ebookId = (int) ($_POST['ebook_id'] ?? 0);

    if ($action === 'toggle_favorite' && $ebookId > 0) {
        $isFav = toggleFavoriteEbook($pdo, $studentId, $ebookId);
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'favorited' => $isFav]);
            exit;
        }
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'browse.php'));
        exit;
    }

    if ($action === 'borrow_ebook' && $ebookId > 0) {
        // Fixed 1-week (7 days) digital loan duration
        $days   = 7;
        $loanId = borrowEbook($pdo, $studentId, $ebookId, $days);

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode([
                'ok'             => true,
                'loan_id'        => $loanId,
                'remaining_time' => '7d left',
                'last_page'      => 1,
                'message'        => 'E-book borrowed successfully! Added to My Borrowed Books.'
            ]);
            exit;
        }

        if (!empty($_POST['open_reader'])) {
            header('Location: reader.php?loan_id=' . $loanId);
            exit;
        }

        setFlashToast('success', 'E-book borrowed successfully! Added to My Borrowed Books.');
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'browse.php'));
        exit;
    }
}

if (isset($_GET['borrowed'])) {
    setFlashToast('success', 'E-book borrowed successfully! Added to My Borrowed Books.');
}

// Fetch distinct subject names + active counts cleanly (grouped across campuses) for Student filter
$subjects = $pdo->query("
    SELECT MIN(TRIM(s.subject_name)) AS subject_name,
           COUNT(e.ebook_id) AS book_count
    FROM ebooks e
    INNER JOIN subjects s ON s.subject_id = e.subject_id
    WHERE e.status = 'active' AND TRIM(s.subject_name) != ''
    GROUP BY LOWER(TRIM(s.subject_name))
    ORDER BY subject_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Filter parameters (used for initial state; live-search.js filters client-side in real time)
$searchQuery   = trim($_GET['q'] ?? '');
$filterSubject = trim($_GET['subject'] ?? ($_GET['cat'] ?? ''));
$filterFormat  = strtolower(trim($_GET['format'] ?? ''));

$stmtCatalog = $pdo->query("
    SELECT e.*,
           s.subject_name AS subject,
           s.campus
    FROM ebooks e
    INNER JOIN subjects s ON s.subject_id = e.subject_id
    WHERE e.status = 'active'
    ORDER BY e.title ASC
");
$ebooks = $stmtCatalog->fetchAll();

// Fetch active loans map for this student: ebook_id => ['loan_id', 'expires_at', 'last_page']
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

// Fetch favorites map for this student: ebook_id => true
$favMap = [];
$stmtMyFavs = $pdo->prepare("SELECT ebook_id FROM student_favorites WHERE student_id = ?");
$stmtMyFavs->execute([$studentId]);
foreach ($stmtMyFavs->fetchAll(PDO::FETCH_COLUMN) as $favEbookId) {
    $favMap[(int) $favEbookId] = true;
}

$activeNav = 'browse';
$pageTitle = 'Catalog — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <div class="page-header">
        <div>
            <h1 class="page-title">Welcome, <?= htmlspecialchars($_SESSION['first_name'] ?? '') ?>!</h1>
            <p class="page-subtitle">
                Browse, borrow, and read JHCSC Library e-books!
            </p>
        </div>
    </div>

    <!-- Live Search & Filter Bar -->
    <?php
    $selectedSubjectLabel = 'All Subjects';
    foreach ($subjects as $subjRow) {
        $sName = (string) ($subjRow['subject_name'] ?? '');
        if ($filterSubject !== '' && strcasecmp($filterSubject, $sName) === 0) {
            $selectedSubjectLabel = $sName;
            break;
        }
    }
    ?>
    <div class="card browse-filter-card">
        <form method="GET" action="browse.php" class="filter-bar browse-filter-bar" data-live-filter-form="#student-ebook-grid" data-page-size="12">
            <input
                type="text"
                name="q"
                placeholder="Search title, subject, author, or tags..."
                value="<?= htmlspecialchars($searchQuery) ?>"
                autocomplete="off"
            >

            <!-- Hidden native select keeps live-search.js & URL filters synchronized -->
            <select name="subject" id="browseSubjectSelect" class="sr-only-select" aria-hidden="true" tabindex="-1">
                <option value="">All Subjects</option>
                <?php foreach ($subjects as $subjRow): ?>
                    <?php $subjOpt = (string) ($subjRow['subject_name'] ?? ''); ?>
                    <option value="<?= htmlspecialchars($subjOpt) ?>" <?= strcasecmp($filterSubject, $subjOpt) === 0 ? 'selected' : '' ?>>
                        <?= htmlspecialchars($subjOpt) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="subject-picker" id="subjectPicker">
                <button
                    type="button"
                    class="subject-picker-trigger <?= $selectedSubjectLabel !== 'All Subjects' ? 'has-selection' : '' ?>"
                    id="subjectPickerTrigger"
                    aria-haspopup="listbox"
                    aria-expanded="false"
                >
                    <svg class="subject-picker-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                    </svg>
                    <span class="subject-picker-label" id="subjectPickerLabel"><?= htmlspecialchars($selectedSubjectLabel) ?></span>
                    <span class="subject-picker-clear" id="subjectPickerClear" title="Show All Subjects" role="button" tabindex="0" aria-label="Clear subject filter">&times;</span>
                    <svg class="subject-picker-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="6 9 12 15 18 9"></polyline>
                    </svg>
                </button>

                <div class="subject-picker-backdrop" id="subjectPickerBackdrop">
                    <div class="subject-picker-panel" role="dialog" aria-label="Filter by Subject">
                        <div class="subject-picker-handle" aria-hidden="true"></div>
                        <div class="subject-picker-head">
                            <span class="subject-picker-title">Filter by Subject</span>
                            <button type="button" class="subject-picker-close" id="subjectPickerClose" aria-label="Close">&times;</button>
                        </div>
                        <div class="subject-picker-search-wrap">
                            <input
                                type="text"
                                class="subject-picker-search"
                                id="subjectPickerSearch"
                                placeholder="Search subjects..."
                                autocomplete="off"
                            >
                        </div>
                        <div class="subject-picker-list" id="subjectPickerList" role="listbox">
                            <button
                                type="button"
                                class="subject-picker-option <?= $selectedSubjectLabel === 'All Subjects' ? 'is-selected' : '' ?>"
                                data-subject-value=""
                                data-subject-label="All Subjects"
                                role="option"
                                aria-selected="<?= $selectedSubjectLabel === 'All Subjects' ? 'true' : 'false' ?>"
                            >
                                <span class="subject-opt-text">All Subjects</span>
                                <span class="subject-opt-meta">
                                    <span class="subject-opt-count"><?= count($ebooks) ?></span>
                                    <svg class="subject-opt-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="20 6 9 17 4 12"></polyline>
                                    </svg>
                                </span>
                            </button>
                            <?php foreach ($subjects as $subjRow): ?>
                                <?php
                                $subjOpt   = (string) ($subjRow['subject_name'] ?? '');
                                $subjCount = (int) ($subjRow['book_count'] ?? 0);
                                $isSubSel  = ($filterSubject !== '' && strcasecmp($filterSubject, $subjOpt) === 0);
                                ?>
                                <button
                                    type="button"
                                    class="subject-picker-option <?= $isSubSel ? 'is-selected' : '' ?>"
                                    data-subject-value="<?= htmlspecialchars($subjOpt) ?>"
                                    data-subject-label="<?= htmlspecialchars($subjOpt) ?>"
                                    role="option"
                                    aria-selected="<?= $isSubSel ? 'true' : 'false' ?>"
                                >
                                    <span class="subject-opt-text"><?= htmlspecialchars($subjOpt) ?></span>
                                    <span class="subject-opt-meta">
                                        <span class="subject-opt-count"><?= $subjCount ?></span>
                                        <svg class="subject-opt-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                            <polyline points="20 6 9 17 4 12"></polyline>
                                        </svg>
                                    </span>
                                </button>
                            <?php endforeach; ?>
                            <div class="subject-picker-empty" id="subjectPickerEmpty" style="display: none;">
                                No subjects match your search.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <?php if (empty($ebooks)): ?>
        <div class="card" style="text-align: center; padding: 3rem 1.5rem; color: var(--text-muted);">
            <h3 style="font-size: 1.05rem; color: var(--text); margin-bottom: 0.35rem;">No E-Books Available Yet</h3>
            <p style="font-size: 0.88rem;">Check back soon when new e-books are added to the catalog.</p>
        </div>
    <?php else: ?>
        <div style="font-size: 0.84rem; color: var(--text-muted); margin-bottom: 0.85rem;">
            Showing <strong data-search-count><?= count($ebooks) ?></strong> e-book(s)
        </div>

        <div class="card" data-search-empty style="display: none; text-align: center; padding: 2.5rem 1.5rem; color: var(--text-muted); margin-bottom: 1rem;">
            <span data-empty-msg data-item-type="e-books">No e-books match your search.</span>
        </div>

        <div class="ebook-grid" id="student-ebook-grid">
            <?php foreach ($ebooks as $book): ?>
                <?php
                $ebookId = (int) $book['ebook_id'];
                renderStudentEbookCard($book, [
                    'active_loan'          => $activeLoanMap[$ebookId] ?? null,
                    'is_fav'               => isset($favMap[$ebookId]),
                    'include_search_attrs' => true,
                ]);
                ?>
            <?php endforeach; ?>
        </div>
        <div class="pagination-bar" data-pagination style="display: none; margin-top: 1.5rem; margin-bottom: 1.5rem;"></div>
    <?php endif; ?>
</main>

<?php renderStudentBookDetailModal(['defaultIsFav' => false, 'removeCardOnUnfav' => false]); ?>
<script>
(function () {
    const picker = document.getElementById('subjectPicker');
    const nativeSelect = document.getElementById('browseSubjectSelect');
    const trigger = document.getElementById('subjectPickerTrigger');
    const labelEl = document.getElementById('subjectPickerLabel');
    const clearBtn = document.getElementById('subjectPickerClear');
    const backdrop = document.getElementById('subjectPickerBackdrop');
    const closeBtn = document.getElementById('subjectPickerClose');
    const searchInput = document.getElementById('subjectPickerSearch');
    const options = Array.from(document.querySelectorAll('#subjectPickerList .subject-picker-option'));
    const emptyMsg = document.getElementById('subjectPickerEmpty');

    if (!picker || !nativeSelect || !trigger) return;

    function openPicker() {
        if (!picker.classList.contains('open')) {
            picker.classList.add('open');
            trigger.setAttribute('aria-expanded', 'true');
            if (window.innerWidth <= 640 && typeof window.setPageScrollLocked === 'function') {
                window.setPageScrollLocked(true);
            }
        }
        if (searchInput) {
            searchInput.value = '';
            filterOptions('');
            if (window.innerWidth > 640) {
                setTimeout(function () { searchInput.focus(); }, 20);
            }
        }
    }

    function closePicker() {
        if (picker.classList.contains('open')) {
            picker.classList.remove('open');
            trigger.setAttribute('aria-expanded', 'false');
            if (typeof window.setPageScrollLocked === 'function') {
                window.setPageScrollLocked(false);
            }
        }
    }

    function filterOptions(query) {
        const q = query.trim().toLowerCase();
        let visible = 0;
        options.forEach(function (opt) {
            const text = (opt.getAttribute('data-subject-label') || '').toLowerCase();
            const show = !q || text.includes(q);
            opt.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        if (emptyMsg) {
            emptyMsg.style.display = visible === 0 ? '' : 'none';
        }
    }

    function selectSubject(value, label) {
        nativeSelect.value = value;
        if (labelEl) labelEl.textContent = label || 'All Subjects';
        trigger.classList.toggle('has-selection', value !== '');
        options.forEach(function (opt) {
            const matched = (opt.getAttribute('data-subject-value') || '').toLowerCase() === value.toLowerCase();
            opt.classList.toggle('is-selected', matched);
            opt.setAttribute('aria-selected', matched ? 'true' : 'false');
        });
        nativeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        closePicker();
    }

    trigger.addEventListener('click', function () {
        if (picker.classList.contains('open')) {
            closePicker();
        } else {
            openPicker();
        }
    });

    if (clearBtn) {
        clearBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            selectSubject('', 'All Subjects');
        });
        clearBtn.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                e.stopPropagation();
                selectSubject('', 'All Subjects');
            }
        });
    }

    if (closeBtn) closeBtn.addEventListener('click', closePicker);

    if (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                closePicker();
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (picker.classList.contains('open') && !picker.contains(e.target)) {
            closePicker();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && picker.classList.contains('open')) {
            closePicker();
        }
    });

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            filterOptions(searchInput.value);
        });
    }

    options.forEach(function (opt) {
        opt.addEventListener('click', function () {
            selectSubject(
                opt.getAttribute('data-subject-value') || '',
                opt.getAttribute('data-subject-label') || 'All Subjects'
            );
        });
    });
})();
</script>
</body>
</html>
