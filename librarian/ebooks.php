<?php
/**
 * librarian/ebooks.php — E-Book Catalog & Upload Management (Pure NAS)
 * Uploads, edits, and archives `.pdf`/`.epub` files directly on `NAS_STORAGE_PATH`
 * using Book Codes (`[CAMPUS]-[SUBJECT_CODE]-[SEQ]`) and live embedded metadata.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/nas_helper.php';
require_once __DIR__ . '/includes/ebook_modals.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'librarian') {
    header('Location: ../index.php');
    exit;
}

$librarianId = (int) ($_SESSION['librarian_id'] ?? 1);
$successMsg  = '';
$errorMsg    = '';

// Fast AJAX endpoints for live automated PDF & EPUB metadata inspection
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ajaxAction = $_POST['action'] ?? '';

    if ($ajaxAction === 'inspect_ebook_metadata') {
        header('Content-Type: application/json; charset=UTF-8');
        if (empty($_FILES['ebook_file']['tmp_name']) || ($_FILES['ebook_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            echo json_encode(['ok' => false, 'message' => 'Could not inspect the selected file (check PHP upload size limit).']);
            exit;
        }
        $origName = basename((string) ($_FILES['ebook_file']['name'] ?? ''));
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext !== 'pdf' && $ext !== 'epub') {
            echo json_encode(['ok' => false, 'message' => 'Only .pdf and .epub files are supported.']);
            exit;
        }
        $payload = buildEbookMetadataPreviewPayload($_FILES['ebook_file']['tmp_name'], $origName, true);
        $payload['duplicates'] = [];
        echo json_encode($payload);
        exit;
    }

    if ($ajaxAction === 'check_duplicate_ebook') {
        header('Content-Type: application/json; charset=UTF-8');
        $dups = findPotentialDuplicateEbooks(
            (string) ($_POST['title'] ?? ''),
            (string) ($_POST['author'] ?? ''),
            (string) ($_POST['isbn'] ?? ''),
            (string) ($_POST['filename'] ?? ''),
            (string) ($_POST['exclude_book_code'] ?? '')
        );
        echo json_encode(['ok' => true, 'duplicates' => $dups]);
        exit;
    }

    if ($ajaxAction === 'read_ebook_file_metadata') {
        header('Content-Type: application/json; charset=UTF-8');
        $bookCode = trim((string) ($_POST['book_code'] ?? ''));
        $entry    = $bookCode !== '' ? findNasBookEntryByCode($bookCode) : null;
        if (!$entry || !is_file($entry['file_path'])) {
            echo json_encode(['ok' => false, 'message' => 'Physical NAS file not found on disk.']);
            exit;
        }
        echo json_encode(buildEbookMetadataPreviewPayload($entry['file_path'], $entry['filename']));
        exit;
    }
}

autoDiscoverNasBooks($pdo, $librarianId);

function formatDuplicateReasonLabel(string $reasons): string {
    $parts = array_filter(array_map(static function (string $part): string {
        $p = trim($part);
        if (stripos($p, 'Same ') === 0) {
            $p = trim(substr($p, 5));
        }
        return $p;
    }, explode(',', $reasons)));
    return !empty($parts) ? implode(', ', $parts) : 'Match';
}

function formatDuplicateCatalogMessage(array $dups, string $confirmHint): string {
    $items = [];
    foreach ($dups as $dup) {
        $label = formatDuplicateReasonLabel((string) ($dup['reasons'] ?? ''));
        $items[] = $label . ': ' . ($dup['title'] ?? 'Untitled');
    }
    return 'Duplicate found — ' . implode('; ', $items) . '. ' . $confirmHint;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        setFlashToast(
            'error',
            'Upload exceeded the server limit (' . ini_get('post_max_size') . '). For large files, copy the file directly into the NAS storage folder so it auto-imports with metadata.'
        );
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'ebooks.php'));
        exit;
    }

    $action = $_POST['action'] ?? '';

    // 1. Upload a new E-Book (.pdf or .epub) directly into NAS storage with embedded metadata
    if ($action === 'upload_ebook') {
        $title       = mb_substr(trim($_POST['title'] ?? ''), 0, 255);
        $rawSubject  = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($_POST['subject'] ?? ''))), 0, 100);
        $author      = mb_substr(trim($_POST['author'] ?? ''), 0, 255);
        $publisher   = mb_substr(trim($_POST['publisher'] ?? ''), 0, 255);
        $yearEd      = mb_substr(trim($_POST['year_published_edition'] ?? ''), 0, 100);
        $language    = mb_substr(trim($_POST['language'] ?? ''), 0, 50);
        $isbn        = mb_substr(trim($_POST['isbn'] ?? ''), 0, 50);
        $tags        = normalizeBookTagsString((string) ($_POST['tags'] ?? ''), 500);
        $description = trim($_POST['description'] ?? '');

        if ($rawSubject === '') {
            $errorMsg = 'Please enter a Subject.';
        } elseif (!empty($_FILES['ebook_file']['error']) && in_array((int) $_FILES['ebook_file']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $errorMsg = 'Upload exceeded the server limit (' . ini_get('upload_max_filesize') . '). For very large files, copy the file directly into the NAS storage folder.';
        } elseif (empty($_FILES['ebook_file']['name']) || $_FILES['ebook_file']['error'] !== UPLOAD_ERR_OK) {
            $errorMsg = 'Please select a valid .pdf or .epub file to upload.';
        } else {
            $origName = basename($_FILES['ebook_file']['name']);
            $tmpFile  = $_FILES['ebook_file']['tmp_name'];
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            if ($ext !== 'pdf' && $ext !== 'epub') {
                $errorMsg = 'Only .pdf and .epub e-book files are supported.';
            } else {
                $isLockedUpload = ($ext === 'pdf') ? isPdfEncrypted($tmpFile) : isEpubLocked($tmpFile);
                if ($isLockedUpload) {
                    $errorMsg = 'Upload rejected ("' . $origName . '"): password-protected e-books are not accepted right now.';
                } else {
                    $confirmDuplicate = ($_POST['confirm_duplicate'] ?? '0') === '1';
                    if (!$confirmDuplicate) {
                        $metaInspectedPre = ($_POST['meta_inspected'] ?? '0') === '1';
                        $preMeta   = readEbookMetadata($tmpFile, false, '', $ext);
                        $dupTitle  = $title !== '' ? $title : ((!$metaInspectedPre && !empty($preMeta['title'])) ? $preMeta['title'] : cleanBookTitleFromFilename($origName));
                        $dupAuthor = ($author !== '' || $metaInspectedPre) ? $author : (string) ($preMeta['author'] ?? '');
                        $dupIsbn   = ($isbn !== '' || $metaInspectedPre) ? $isbn : (string) ($preMeta['isbn'] ?? '');
                        $dups      = findPotentialDuplicateEbooks($dupTitle, $dupAuthor, $dupIsbn, $origName);
                        if (!empty($dups)) {
                            $errorMsg = formatDuplicateCatalogMessage($dups, 'Confirm upload if adding a separate copy is intentional.');
                        }
                    }
                }

                if ($errorMsg === '') {
                    $absNasBase = getNasBasePath();
                    if (!is_dir($absNasBase)) {
                        @mkdir($absNasBase, 0777, true);
                    }

                    $fullNasFilePath = '';
                    try {
                        $resolvedSubj    = resolveSubjectCodeForBook($rawSubject);
                        $bookCode        = allocateNextSubjectBookCode($resolvedSubj['subject_code']);
                        $targetFileName  = $bookCode . '.' . $ext;
                        $fullNasFilePath = $absNasBase . '/' . $targetFileName;

                        if (!move_uploaded_file($tmpFile, $fullNasFilePath)) {
                            $errorMsg = 'Could not save the e-book file to NAS storage.';
                        } else {
                            $metaInspected = ($_POST['meta_inspected'] ?? '0') === '1';
                            $embedded      = readEbookMetadata($fullNasFilePath, false);

                            $finalTitle     = $title !== '' ? $title : ((!$metaInspected && !empty($embedded['title'])) ? $embedded['title'] : cleanBookTitleFromFilename($origName));
                            $finalSubject   = $resolvedSubj['subject_name'];
                            $finalAuthor    = ($author !== '' || $metaInspected) ? $author : (string) ($embedded['author'] ?? '');
                            $finalPublisher = ($publisher !== '' || $metaInspected) ? $publisher : (string) ($embedded['publisher'] ?? '');
                            $finalYearEd    = ($yearEd !== '' || $metaInspected) ? $yearEd : (string) ($embedded['year_published_edition'] ?? '');
                            $finalLanguage  = ($language !== '' || $metaInspected) ? $language : (string) ($embedded['language'] ?? '');
                            $finalIsbn      = ($isbn !== '' || $metaInspected) ? $isbn : (string) ($embedded['isbn'] ?? '');
                            $finalTags      = ($tags !== '' || $metaInspected) ? $tags : normalizeBookTagsString((string) ($embedded['tags'] ?? ''), 500);
                            $finalDesc      = ($description !== '' || $metaInspected) ? $description : (string) ($embedded['description'] ?? '');

                            $writeRes = writeEbookMetadata($fullNasFilePath, [
                                'title'                  => $finalTitle,
                                'subject'                => $finalSubject,
                                'author'                 => $finalAuthor,
                                'publisher'              => $finalPublisher,
                                'year_published_edition' => $finalYearEd,
                                'language'               => $finalLanguage,
                                'isbn'                   => $finalIsbn,
                                'tags'                   => $finalTags,
                                'description'            => $finalDesc,
                            ]);

                            if (!empty($writeRes['locked'])) {
                                @unlink($fullNasFilePath);
                                $errorMsg = 'Upload rejected ("' . $origName . '"): ' . ($writeRes['message'] ?? 'password-protected e-books are not accepted right now.');
                            } else {
                                // Write-Through update to `cache/metadata_index.json`
                                upsertNasMetadataCacheEntry($bookCode, $fullNasFilePath, 'active', [
                                    'title'                  => $finalTitle,
                                    'subject'                => $finalSubject,
                                    'author'                 => $finalAuthor,
                                    'year_published_edition' => $finalYearEd,
                                    'isbn'                   => $finalIsbn,
                                    'tags'                   => $finalTags,
                                ]);

                                if (empty($writeRes['ok'])) {
                                    setFlashToast(
                                        'warning',
                                        'Saved "' . $finalTitle . '" [' . $bookCode . '] to NAS storage, but embedded metadata could not be updated: ' . ($writeRes['message'] ?? 'Unknown write error.')
                                    );
                                } else {
                                    $successMsg = 'Added "' . $finalTitle . '" [' . $bookCode . '] (' . $finalSubject . ') to NAS storage as ' . $targetFileName . '.';
                                }
                            }
                        }
                    } catch (Throwable $e) {
                        if ($fullNasFilePath !== '' && is_file($fullNasFilePath)) {
                            @unlink($fullNasFilePath);
                        }
                        $errorMsg = 'Upload failed: ' . $e->getMessage();
                    }
                }
            }
        }
    }

    // 2. Edit E-Book Metadata directly inside the NAS file (and rename code if Subject changed)
    elseif ($action === 'edit_ebook') {
        $bookCode    = trim((string) ($_POST['book_code'] ?? ''));
        $title       = mb_substr(trim($_POST['title'] ?? ''), 0, 255);
        $rawSubject  = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($_POST['subject'] ?? ''))), 0, 100);
        $author      = mb_substr(trim($_POST['author'] ?? ''), 0, 255);
        $publisher   = mb_substr(trim($_POST['publisher'] ?? ''), 0, 255);
        $yearEd      = mb_substr(trim($_POST['year_published_edition'] ?? ''), 0, 100);
        $language    = mb_substr(trim($_POST['language'] ?? ''), 0, 50);
        $isbn        = mb_substr(trim($_POST['isbn'] ?? ''), 0, 50);
        $tags        = normalizeBookTagsString((string) ($_POST['tags'] ?? ''), 500);
        $description = trim($_POST['description'] ?? '');

        $existingEntry = $bookCode !== '' ? findNasBookEntryByCode($bookCode) : null;

        if (!$existingEntry || $title === '' || $rawSubject === '') {
            $errorMsg = 'Title and Subject are required.';
        } else {
            $physPath = $existingEntry['file_path'];
            if (!is_file($physPath)) {
                $errorMsg = 'Physical NAS file not found on disk.';
            } elseif (isEbookFileLocked($physPath)) {
                $errorMsg = 'Cannot modify "' . $existingEntry['filename'] . '": password-protected e-books are not accepted right now.';
            } else {
                $resolvedSubj = resolveSubjectCodeForBook($rawSubject);
                $subject      = $resolvedSubj['subject_name'];

                $writeRes = writeEbookMetadata($physPath, [
                    'title'                  => $title,
                    'subject'                => $subject,
                    'author'                 => $author,
                    'publisher'              => $publisher,
                    'year_published_edition' => $yearEd,
                    'language'               => $language,
                    'isbn'                   => $isbn,
                    'tags'                   => $tags,
                    'description'            => $description,
                ]);

                if (!empty($writeRes['locked']) || empty($writeRes['ok'])) {
                    $errorMsg = $writeRes['message'] ?? 'Failed writing metadata into NAS file.';
                } else {
                    $finalCode = $existingEntry['book_code'];
                    $finalPath = $physPath;
                    if (strcasecmp($existingEntry['subject_code'], $resolvedSubj['subject_code']) !== 0) {
                        $newCode = allocateNextSubjectBookCode($resolvedSubj['subject_code']);
                        $newPath = renameNasEbookFileToCode($physPath, $newCode);
                        if ($newPath !== $physPath) {
                            syncBookCodeRenameInDb($pdo, $existingEntry['book_code'], $newCode);
                            $finalCode = $newCode;
                            $finalPath = $newPath;
                        }
                    }

                    // Write-Through update (and old-code eviction if Subject changed) in `cache/metadata_index.json`
                    upsertNasMetadataCacheEntry(
                        $finalCode,
                        $finalPath,
                        $existingEntry['status'],
                        [
                            'title'                  => $title,
                            'subject'                => $subject,
                            'author'                 => $author,
                            'year_published_edition' => $yearEd,
                            'isbn'                   => $isbn,
                            'tags'                   => $tags,
                        ],
                        $existingEntry['book_code']
                    );

                    $successMsg = 'Updated "' . $title . '" [' . $finalCode . '] directly in NAS file and synced cache.';
                }
            }
        }
    }

    // 3. Quick Toggle Active / Archived Status (`NAS_STORAGE_PATH/` <-> `NAS_STORAGE_PATH/_archived/`)
    elseif ($action === 'toggle_status') {
        $bookCode  = trim((string) ($_POST['book_code'] ?? ''));
        $newStatus = ($_POST['new_status'] ?? 'active') === 'archived' ? 'archived' : 'active';
        if ($bookCode !== '') {
            if (toggleNasEbookStatus($bookCode, $newStatus)) {
                $successMsg = 'E-book [' . strtoupper($bookCode) . '] moved to ' . ucfirst($newStatus) . ' on NAS.';
            } else {
                $errorMsg = 'Could not update status for ' . strtoupper($bookCode) . ' on NAS storage.';
            }
        }
    }

    if ($errorMsg !== '') {
        setFlashToast('error', $errorMsg);
    } elseif ($successMsg !== '') {
        setFlashToast('success', $successMsg);
    }
    $redirectUrl = !empty($_POST['return_url']) ? $_POST['return_url'] : ($_SERVER['HTTP_REFERER'] ?? 'ebooks.php');
    header('Location: ' . $redirectUrl);
    exit;
}

// Filter & Pagination Parameters
$currentTab    = ($_GET['tab'] ?? ($_GET['status'] ?? 'active')) === 'archived' ? 'archived' : 'active';
$searchQuery   = trim($_GET['q'] ?? '');
$filterSubject = trim($_GET['subject'] ?? ($_GET['cat'] ?? ''));
$filterFormat  = strtolower(trim($_GET['format'] ?? ''));
$initPage      = max(1, (int) ($_GET['page'] ?? 1));
$pageSize      = 10;

// Query NAS via Single-Source Metadata Cache Engine
$catalogResult = queryNasCatalog([
    'status'    => $currentTab,
    'subject'   => $filterSubject,
    'format'    => $filterFormat,
    'q'         => $searchQuery,
    'page'      => $initPage,
    'page_size' => $pageSize,
]);

// AJAX endpoint (`ebooks.php?ajax=catalog&...`) for real-time Librarian NAS search & pagination
if (($_GET['ajax'] ?? '') === 'catalog') {
    ob_start();
    foreach ($catalogResult['books'] as $book) {
        $toggleReturnUrl = 'ebooks.php?tab=' . ($book['status'] === 'active' ? 'active' : 'archived')
            . ($filterSubject !== '' ? '&subject=' . urlencode($filterSubject) : '');
        renderLibrarianBookTableRow($book, $toggleReturnUrl, true, true);
    }
    $rowsHtml = ob_get_clean();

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
        'html'          => $rowsHtml,
        'count_text'    => $countText,
        'total_matched' => $totalMatched,
        'page'          => $clampedPage,
        'total_pages'   => (int) $catalogResult['total_pages'],
        'search_mode'   => $catalogResult['search_mode'],
        'files_scanned' => (int) $catalogResult['files_scanned'],
        'elapsed_ms'    => $catalogResult['elapsed_ms'],
    ]);
    exit;
}

// Fast filename-level counts for Active / Archived tabs
$allNasEntries       = listNasEbookEntries('all');
$ebooksActiveCount   = 0;
$ebooksArchivedCount = 0;
foreach ($allNasEntries as $ne) {
    if ($ne['status'] === 'active') {
        $ebooksActiveCount++;
    } else {
        $ebooksArchivedCount++;
    }
}

$subjects            = getDistinctBookSubjects();
$establishedSubjects = getAllEstablishedSubjects();

$ebooks       = $catalogResult['books'];
$totalMatched = (int) $catalogResult['total_matched'];
$clampedPage  = (int) $catalogResult['page'];
$totalPages   = (int) $catalogResult['total_pages'];
$startIdx     = ($clampedPage - 1) * $pageSize;
$endIdx       = min($startIdx + $pageSize, $totalMatched);
$countText    = $totalMatched > $pageSize
    ? (($startIdx + 1) . '–' . $endIdx . ' of ' . $totalMatched)
    : (string) $totalMatched;

$activeNav = 'ebooks';
$pageTitle = 'E-Books Catalog Management — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <div class="page-header">
        <div>
            <h1 class="page-title">E-Books Catalog Management</h1>
        </div>
    </div>

    <div class="card">
        <!-- Active / Archived E-Book Tabs -->
        <div class="tab-nav" id="libCatalogTabs">
            <button type="button" class="tab-nav-btn <?= $currentTab === 'active' ? 'active' : '' ?>" data-lib-tab="active">
                Active E-Books <span class="tab-pill-count"><?= $ebooksActiveCount ?></span>
            </button>
            <button type="button" class="tab-nav-btn tab-archived <?= $currentTab === 'archived' ? 'active' : '' ?>" data-lib-tab="archived">
                Archived <span class="tab-pill-count"><?= $ebooksArchivedCount ?></span>
            </button>
        </div>

        <!-- Two-Speed Pure NAS Search & Filter Bar -->
        <form method="GET" action="ebooks.php" class="filter-bar ebooks-filter-bar" id="libCatalogFilterForm">
            <input type="hidden" name="status" id="libFilterStatus" value="<?= htmlspecialchars($currentTab) ?>">
            <input
                type="text"
                name="q"
                id="libFilterQ"
                placeholder="Search by book code (e.g. DUM-IT100-0001) or title, author, tags, ISBN..."
                value="<?= htmlspecialchars($searchQuery) ?>"
                autocomplete="off"
            >

            <select name="subject" id="libFilterSubject">
                <option value="">All Subjects</option>
                <?php foreach ($subjects as $subjOpt): ?>
                    <option value="<?= htmlspecialchars($subjOpt) ?>" <?= strcasecmp($filterSubject, $subjOpt) === 0 ? 'selected' : '' ?>>
                        <?= htmlspecialchars($subjOpt) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="format" id="libFilterFormat">
                <option value="">All Formats</option>
                <option value="pdf" <?= $filterFormat === 'pdf' ? 'selected' : '' ?>>PDF Only</option>
                <option value="epub" <?= $filterFormat === 'epub' ? 'selected' : '' ?>>EPUB Only</option>
            </select>
        </form>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem; gap: 0.75rem; flex-wrap: wrap;">
            <div style="display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap; font-size: 0.82rem; color: var(--text-muted);">
                <span>Showing <strong id="libCountText"><?= htmlspecialchars($countText) ?></strong> e-book(s) in NAS catalog</span>
                <span id="libTimingBadge" style="font-size: 0.76rem; color: var(--primary); font-weight: 600;">
                    <?php if ($searchQuery !== '' || $filterSubject !== '' || $filterFormat !== ''): ?>
                        <?= 'Metadata cache &bull; ' . number_format((float) $catalogResult['elapsed_ms'], 1) . ' ms' ?>
                    <?php endif; ?>
                </span>
            </div>
            <div id="libUploadActionWrap" style="<?= $currentTab === 'archived' ? 'display: none;' : '' ?>">
                <button type="button" class="btn btn-green" onclick="document.getElementById('uploadModal').classList.add('open')">
                    + Add New E-book
                </button>
            </div>
        </div>

        <?php if (empty($allNasEntries)): ?>
            <div style="padding: 2.5rem 1rem; text-align: center; color: var(--text-muted);">
                No e-books found on NAS storage. Click <strong>+ Add New E-book</strong> above to upload one.
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table ebooks-catalog-table">
                    <thead>
                        <tr>
                            <th class="col-title">Title of Book/Reference &amp; Metadata</th>
                            <th class="col-code">Book Code</th>
                            <th class="col-subject">Subject</th>
                            <th class="col-format">Format &amp; NAS Status</th>
                            <th class="col-status">Status</th>
                            <th class="col-actions" style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="ebooks-tbody">
                        <?php foreach ($ebooks as $book): ?>
                            <?php
                            $toggleReturnUrl = 'ebooks.php?tab=' . ($book['status'] === 'active' ? 'active' : 'archived')
                                . ($filterSubject !== '' ? '&subject=' . urlencode($filterSubject) : '');
                            renderLibrarianBookTableRow($book, $toggleReturnUrl, true, true);
                            ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div id="libEmptyState" style="<?= $totalMatched === 0 ? '' : 'display: none;' ?> padding: 2.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                    No e-books match your search or filter.
                </div>
            </div>
            <div class="pagination-bar" id="libPaginationBar"></div>
        <?php endif; ?>
    </div>
</main>

<?php renderUploadEbookModal('uploadModal', $establishedSubjects); ?>
<?php renderViewEbookModal(); ?>
<?php renderEditEbookModal($establishedSubjects); ?>

<script>
(function () {
    const form = document.getElementById('libCatalogFilterForm');
    const statusEl = document.getElementById('libFilterStatus');
    const qEl = document.getElementById('libFilterQ');
    const subjEl = document.getElementById('libFilterSubject');
    const fmtEl = document.getElementById('libFilterFormat');
    const tbody = document.getElementById('ebooks-tbody');
    const emptyEl = document.getElementById('libEmptyState');
    const countEl = document.getElementById('libCountText');
    const timingEl = document.getElementById('libTimingBadge');
    const paginationEl = document.getElementById('libPaginationBar');
    const uploadWrap = document.getElementById('libUploadActionWrap');
    const tabBtns = document.querySelectorAll('[data-lib-tab]');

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
            if (currentPage > 1) fetchPage(currentPage - 1);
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
                    if (currentPage !== p) fetchPage(p);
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
            if (currentPage < totalPages) fetchPage(currentPage + 1);
        });
        controls.appendChild(nextBtn);

        paginationEl.appendChild(controls);
    }

    async function fetchPage(targetPage) {
        if (!tbody) return;
        if (activeAbort) {
            try { activeAbort.abort(); } catch (e) {}
        }
        activeAbort = new AbortController();

        const stVal = statusEl ? statusEl.value : 'active';
        const qVal = qEl ? qEl.value.trim() : '';
        const sVal = subjEl ? subjEl.value.trim() : '';
        const fVal = fmtEl ? fmtEl.value.trim() : '';

        if (timingEl) {
            timingEl.textContent = qVal ? 'Searching metadata cache...' : 'Loading catalog...';
        }
        tbody.style.opacity = '0.5';

        const params = new URLSearchParams();
        params.set('ajax', 'catalog');
        params.set('status', stVal);
        if (qVal) params.set('q', qVal);
        if (sVal) params.set('subject', sVal);
        if (fVal) params.set('format', fVal);
        if (targetPage > 1) params.set('page', String(targetPage));

        try {
            const res = await fetch('ebooks.php?' + params.toString(), {
                signal: activeAbort.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();
            if (!data || !data.ok) return;

            currentPage = data.page || 1;
            totalPages = data.total_pages || 1;
            totalMatched = data.total_matched || 0;

            tbody.innerHTML = data.html || '';
            tbody.style.opacity = '1';
            if (countEl) countEl.textContent = data.count_text || '0';
            if (emptyEl) emptyEl.style.display = totalMatched === 0 ? '' : 'none';

            if (timingEl) {
                if (qVal || sVal || fVal) {
                    timingEl.innerHTML = 'Metadata cache &bull; ' + Number(data.elapsed_ms).toFixed(1) + ' ms';
                } else {
                    timingEl.textContent = '';
                }
            }

            try {
                const url = new URL(window.location);
                url.searchParams.set('tab', stVal);
                if (qVal) url.searchParams.set('q', qVal); else url.searchParams.delete('q');
                if (sVal) url.searchParams.set('subject', sVal); else url.searchParams.delete('subject');
                if (fVal) url.searchParams.set('format', fVal); else url.searchParams.delete('format');
                if (currentPage > 1) url.searchParams.set('page', String(currentPage)); else url.searchParams.delete('page');
                window.history.replaceState({}, '', url);
            } catch (e) {}

            renderPagination();
            if (typeof window.initLiveBookCovers === 'function') {
                window.initLiveBookCovers(tbody);
            }
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            tbody.style.opacity = '1';
        }
    }

    tabBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const tab = btn.getAttribute('data-lib-tab') || 'active';
            tabBtns.forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');
            if (statusEl) statusEl.value = tab;
            if (uploadWrap) uploadWrap.style.display = tab === 'archived' ? 'none' : '';
            fetchPage(1);
        });
    });

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (debounceTimer) clearTimeout(debounceTimer);
            fetchPage(1);
        });
    }
    if (qEl) {
        qEl.addEventListener('input', function () {
            if (debounceTimer) clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () { fetchPage(1); }, 280);
        });
    }
    [subjEl, fmtEl].forEach(function (sel) {
        if (sel) sel.addEventListener('change', function () { fetchPage(1); });
    });

    renderPagination();
})();
</script>
</body>
</html>
