<?php
/**
 * student/browse.php — Digital Library Catalog
 * Uses Book Codes for instant filename/subject filtering and reads live embedded
 * Document Properties (`readEbookMetadata()`) when searching Title/Author/Tags/ISBN.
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

// Handle POST Actions (Borrow E-Book or Toggle Favorite by `book_code`)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $bookCode = sanitizeBookCode((string) ($_POST['book_code'] ?? ''));

    if ($action === 'toggle_favorite' && $bookCode !== '') {
        $isFav = toggleFavoriteEbook($pdo, $studentId, $bookCode);
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'favorited' => $isFav]);
            exit;
        }
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'browse.php'));
        exit;
    }

    if ($action === 'borrow_ebook' && $bookCode !== '') {
        if (!findNasBookEntryByCode($bookCode)) {
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'message' => 'E-book not found in the library catalog.']);
                exit;
            }
            setFlashToast('error', 'E-book not found in the library catalog.');
            header('Location: browse.php');
            exit;
        }

        $loanId = borrowEbook($pdo, $studentId, $bookCode, 7);

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode([
                'ok'             => true,
                'loan_id'        => $loanId,
                'remaining_time' => '7d left',
                'last_page'      => 1,
                'message'        => 'E-book borrowed successfully! Added to My Borrowed Books.',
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

// On-demand single-book live metadata reader (`browse.php?ajax=book_detail&code=DUM-IT100-0001`)
// Reads non-cached fields (`description`, `publisher`, `language`) live from that 1 NAS file (~25 ms)
if (($_GET['ajax'] ?? '') === 'book_detail') {
    $detailCode = sanitizeBookCode((string) ($_GET['code'] ?? ''));
    session_write_close();
    header('Content-Type: application/json; charset=UTF-8');
    $fullBook = $detailCode !== '' ? getNasBookByCode($detailCode) : null;
    if (!$fullBook) {
        echo json_encode(['ok' => false]);
        exit;
    }
    echo json_encode([
        'ok'   => true,
        'book' => [
            'book_code'              => (string) ($fullBook['book_code'] ?? ''),
            'title'                  => (string) ($fullBook['title'] ?? ''),
            'author'                 => (string) ($fullBook['author'] ?? ''),
            'publisher'              => (string) ($fullBook['publisher'] ?? ''),
            'year_published_edition' => (string) ($fullBook['year_published_edition'] ?? ''),
            'language'               => (string) ($fullBook['language'] ?? ''),
            'isbn'                   => (string) ($fullBook['isbn'] ?? ''),
            'tags'                   => (string) ($fullBook['tags'] ?? ''),
            'subject'                => (string) ($fullBook['subject'] ?? ''),
            'description'            => (string) ($fullBook['description'] ?? ''),
        ],
    ]);
    exit;
}

// Fetch active loans map for this student: BOOK_CODE => ['loan_id', 'expires_at', 'last_page']
$activeLoanMap = [];
$stmtMyLoans = $pdo->prepare("
    SELECT el.book_code, el.loan_id, el.expires_at, rl.log_id, COALESCE(rl.last_page, 1) AS last_page
    FROM ebook_loans el
    LEFT JOIN reading_logs rl ON rl.loan_id = el.loan_id
    WHERE el.student_id = ? AND el.status = 'active' AND el.expires_at > NOW()
");
$stmtMyLoans->execute([$studentId]);
foreach ($stmtMyLoans->fetchAll() as $row) {
    $row['has_read'] = !empty($row['log_id']);
    $activeLoanMap[strtoupper((string) $row['book_code'])] = $row;
}

// Fetch favorites map for this student: BOOK_CODE => true
$favMap = [];
$stmtMyFavs = $pdo->prepare("SELECT book_code FROM student_favorites WHERE student_id = ?");
$stmtMyFavs->execute([$studentId]);
foreach ($stmtMyFavs->fetchAll(PDO::FETCH_COLUMN) as $favCode) {
    $favMap[strtoupper((string) $favCode)] = true;
}

// Filter & Pagination Parameters
$searchQuery   = trim($_GET['q'] ?? '');
$filterSubject = trim($_GET['subject'] ?? ($_GET['cat'] ?? ''));
$filterFormat  = strtolower(trim($_GET['format'] ?? ''));
$currentPage   = max(1, (int) ($_GET['page'] ?? 1));
$pageSize      = 12;

// Query catalog via Two-Speed Book Code + Live Metadata Engine
$catalogResult = queryNasCatalog([
    'status'    => 'active',
    'subject'   => $filterSubject,
    'format'    => $filterFormat,
    'q'         => $searchQuery,
    'page'      => $currentPage,
    'page_size' => $pageSize,
]);

// AJAX endpoint (`browse.php?ajax=catalog&q=...&subject=...&page=...`) for real-time catalog search & pagination
if (($_GET['ajax'] ?? '') === 'catalog') {
    ob_start();
    foreach ($catalogResult['books'] as $book) {
        $codeKey = strtoupper((string) $book['book_code']);
        renderStudentEbookCard($book, [
            'active_loan'          => $activeLoanMap[$codeKey] ?? null,
            'is_fav'               => isset($favMap[$codeKey]),
            'include_search_attrs' => false,
        ]);
    }
    $cardsHtml = ob_get_clean();

    $totalMatched = (int) $catalogResult['total_matched'];
    $clampedPage  = (int) $catalogResult['page'];
    $startIdx     = ($clampedPage - 1) * $pageSize;
    $endIdx       = min($startIdx + $pageSize, $totalMatched);
    $countText    = $totalMatched > $pageSize
        ? (($startIdx + 1) . '–' . $endIdx . ' of ' . $totalMatched)
        : (string) $totalMatched;

    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok'            => true,
        'html'          => $cardsHtml,
        'count_text'    => $countText,
        'total_matched' => $totalMatched,
        'total_catalog' => (int) $catalogResult['total_catalog'],
        'page'          => $clampedPage,
        'total_pages'   => (int) $catalogResult['total_pages'],
        'search_mode'   => $catalogResult['search_mode'],
        'files_scanned' => (int) $catalogResult['files_scanned'],
        'elapsed_ms'    => $catalogResult['elapsed_ms'],
    ]);
    exit;
}

$subjects     = getStudentCatalogSubjectsWithCounts();
$ebooks       = $catalogResult['books'];
$totalCatalog = (int) $catalogResult['total_catalog'];
$totalMatched = (int) $catalogResult['total_matched'];
$clampedPage  = (int) $catalogResult['page'];
$totalPages   = (int) $catalogResult['total_pages'];
$startIdx     = ($clampedPage - 1) * $pageSize;
$endIdx       = min($startIdx + $pageSize, $totalMatched);
$countText    = $totalMatched > $pageSize
    ? (($startIdx + 1) . '–' . $endIdx . ' of ' . $totalMatched)
    : (string) $totalMatched;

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
        <form method="GET" action="browse.php" class="filter-bar browse-filter-bar" id="studentCatalogFilterForm">
            <input
                type="text"
                name="q"
                id="browseSearchInput"
                placeholder="Search title, subject, author, or tags..."
                value="<?= htmlspecialchars($searchQuery) ?>"
                autocomplete="off"
            >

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
                                    <span class="subject-opt-count"><?= $totalCatalog ?></span>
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

    <?php if ($totalCatalog === 0): ?>
        <div class="card" style="text-align: center; padding: 3rem 1.5rem; color: var(--text-muted);">
            <h3 style="font-size: 1.05rem; color: var(--text); margin-bottom: 0.35rem;">No E-Books Available Yet</h3>
            <p style="font-size: 0.88rem;">Check back soon when new e-books are added to the catalog.</p>
        </div>
    <?php else: ?>
        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem; font-size: 0.84rem; color: var(--text-muted); margin-bottom: 0.85rem;">
            <div>
                Showing <strong id="browseCountText"><?= htmlspecialchars($countText) ?></strong> e-book(s)
            </div>
            <div id="browseTimingBadge" style="font-size: 0.76rem; color: var(--text-muted);"></div>
        </div>

        <div class="card" id="browseEmptyState" style="<?= $totalMatched === 0 ? '' : 'display: none;' ?> text-align: center; padding: 2.5rem 1.5rem; color: var(--text-muted); margin-bottom: 1rem;">
            No e-books match your search or filter.
        </div>

        <div class="ebook-grid" id="student-ebook-grid">
            <?php foreach ($ebooks as $book): ?>
                <?php
                $codeKey = strtoupper((string) $book['book_code']);
                renderStudentEbookCard($book, [
                    'active_loan'          => $activeLoanMap[$codeKey] ?? null,
                    'is_fav'               => isset($favMap[$codeKey]),
                    'include_search_attrs' => false,
                ]);
                ?>
            <?php endforeach; ?>
        </div>
        <div class="pagination-bar" id="browsePaginationBar" style="margin-top: 1.5rem; margin-bottom: 1.5rem;"></div>
    <?php endif; ?>
</main>

<?php renderStudentBookDetailModal(['defaultIsFav' => false, 'removeCardOnUnfav' => false]); ?>
<script>
(function () {
    const form = document.getElementById('studentCatalogFilterForm');
    const qInput = document.getElementById('browseSearchInput');
    const nativeSelect = document.getElementById('browseSubjectSelect');
    const grid = document.getElementById('student-ebook-grid');
    const countEl = document.getElementById('browseCountText');
    const timingEl = document.getElementById('browseTimingBadge');
    const emptyEl = document.getElementById('browseEmptyState');
    const paginationEl = document.getElementById('browsePaginationBar');

    let currentPage = <?= (int) $clampedPage ?>;
    let totalPages = <?= (int) $totalPages ?>;
    let totalMatched = <?= (int) $totalMatched ?>;
    const pageSize = <?= (int) $pageSize ?>;
    let debounceTimer = null;
    let activeAbort = null;

    function buildPageNumbers(current, total) {
        if (total <= 7) {
            const arr = [];
            for (let i = 1; i <= total; i++) arr.push(i);
            return arr;
        }
        const pages = [1];
        if (current > 3) pages.push('...');
        const start = Math.max(2, current - 1);
        const end = Math.min(total - 1, current + 1);
        for (let i = start; i <= end; i++) pages.push(i);
        if (current < total - 2) pages.push('...');
        pages.push(total);
        return pages;
    }

    function renderPagination() {
        if (!paginationEl) return;
        if (totalMatched <= pageSize) {
            paginationEl.style.display = 'none';
            paginationEl.innerHTML = '';
            return;
        }
        paginationEl.style.display = '';
        paginationEl.innerHTML = '';

        const info = document.createElement('div');
        info.className = 'pagination-info';
        info.textContent = 'Page ' + currentPage + ' of ' + totalPages;
        paginationEl.appendChild(info);

        const controls = document.createElement('div');
        controls.className = 'pagination-controls';

        const prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'page-btn';
        prevBtn.innerHTML = '&larr; Prev';
        prevBtn.disabled = currentPage <= 1;
        prevBtn.addEventListener('click', function () {
            if (currentPage > 1) fetchCatalogPage(currentPage - 1);
        });
        controls.appendChild(prevBtn);

        buildPageNumbers(currentPage, totalPages).forEach(function (p) {
            if (p === '...') {
                const dots = document.createElement('span');
                dots.className = 'page-dots';
                dots.textContent = '...';
                controls.appendChild(dots);
            } else {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'page-btn' + (p === currentPage ? ' active' : '');
                btn.textContent = String(p);
                btn.addEventListener('click', function () {
                    if (currentPage !== p) fetchCatalogPage(p);
                });
                controls.appendChild(btn);
            }
        });

        const nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.className = 'page-btn';
        nextBtn.innerHTML = 'Next &rarr;';
        nextBtn.disabled = currentPage >= totalPages;
        nextBtn.addEventListener('click', function () {
            if (currentPage < totalPages) fetchCatalogPage(currentPage + 1);
        });
        controls.appendChild(nextBtn);

        paginationEl.appendChild(controls);
    }

    async function fetchCatalogPage(targetPage) {
        if (!grid) return;
        if (activeAbort) {
            try { activeAbort.abort(); } catch (e) {}
        }
        activeAbort = new AbortController();

        const qVal = qInput ? qInput.value.trim() : '';
        const subjVal = nativeSelect ? nativeSelect.value.trim() : '';

        if (timingEl) {
            timingEl.textContent = qVal ? 'Searching catalog...' : 'Loading catalog...';
        }
        grid.style.opacity = '0.55';

        const params = new URLSearchParams();
        params.set('ajax', 'catalog');
        if (qVal) params.set('q', qVal);
        if (subjVal) params.set('subject', subjVal);
        if (targetPage > 1) params.set('page', String(targetPage));

        try {
            const res = await fetch('browse.php?' + params.toString(), {
                signal: activeAbort.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();
            if (!data || !data.ok) return;

            currentPage = data.page || 1;
            totalPages = data.total_pages || 1;
            totalMatched = data.total_matched || 0;

            grid.innerHTML = data.html || '';
            grid.style.opacity = '1';

            if (countEl) countEl.textContent = data.count_text || '0';
            if (emptyEl) emptyEl.style.display = totalMatched === 0 ? '' : 'none';

            if (timingEl) {
                timingEl.textContent = '';
            }

            try {
                const url = new URL(window.location);
                if (qVal) url.searchParams.set('q', qVal); else url.searchParams.delete('q');
                if (subjVal) url.searchParams.set('subject', subjVal); else url.searchParams.delete('subject');
                if (currentPage > 1) url.searchParams.set('page', String(currentPage)); else url.searchParams.delete('page');
                window.history.replaceState({}, '', url);
            } catch (e) {}

            renderPagination();
            if (typeof window.initLiveBookCovers === 'function') {
                window.initLiveBookCovers(grid);
            }
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            grid.style.opacity = '1';
        }
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (debounceTimer) clearTimeout(debounceTimer);
            fetchCatalogPage(1);
        });
    }

    if (qInput) {
        qInput.addEventListener('input', function () {
            if (debounceTimer) clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
                fetchCatalogPage(1);
            }, 280);
        });
    }

    if (nativeSelect) {
        nativeSelect.addEventListener('change', function () {
            if (debounceTimer) clearTimeout(debounceTimer);
            fetchCatalogPage(1);
        });
    }

    renderPagination();

    // Subject Picker UI
    const picker = document.getElementById('subjectPicker');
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
        if (picker.classList.contains('open')) closePicker(); else openPicker();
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
            if (e.target === backdrop) closePicker();
        });
    }
    document.addEventListener('click', function (e) {
        if (picker.classList.contains('open') && !picker.contains(e.target)) closePicker();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && picker.classList.contains('open')) closePicker();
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
