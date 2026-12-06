<?php
/**
 * librarian/subjects.php — Pure-Book Subjects Directory, Code Prefixes & Campus Assignment
 * Derived 100% from `cache/metadata_index.json` (zero `.subjects/` folder on NAS).
 * New subjects are created automatically when uploading an e-book; existing subjects can be edited here.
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

autoDiscoverNasBooks($pdo, $librarianId);
$establishedSubjects = getAllEstablishedSubjects();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Edit Subject (updates linked NAS filenames, loan/favorite `book_code`s, embedded file metadata & cache)
    if ($action === 'edit_subject') {
        $oldSubjKey = strtoupper(trim((string) ($_POST['subject_id'] ?? '')));
        $subjName   = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($_POST['subject_name'] ?? ''))), 0, 100);
        $subjCode   = sanitizeSubjectCode((string) ($_POST['subject_code'] ?? ''));

        $existingSubj = $oldSubjKey !== '' ? findEstablishedSubjectByKey($oldSubjKey) : null;

        if (!$existingSubj || $subjName === '' || $subjCode === '') {
            $errorMsg = 'Subject Name and Code Prefix are required.';
        } else {
            $dupName = false;
            $dupCode = false;
            foreach ($establishedSubjects as $s) {
                if (strcasecmp($s['subject_key'], $existingSubj['subject_key']) === 0) {
                    continue;
                }
                if (strcasecmp($s['subject_name'], $subjName) === 0) {
                    $dupName = true;
                }
                if (strcasecmp($s['subject_code'], $subjCode) === 0) {
                    $dupCode = true;
                }
            }

            if ($dupName) {
                $errorMsg = '"' . $subjName . '" already exists.';
            } elseif ($dupCode) {
                $errorMsg = 'Code prefix "' . $subjCode . '" is already in use by another subject.';
            } else {
                $nameChanged   = ($existingSubj['subject_name'] !== $subjName);
                $prefixChanged = (strcasecmp($existingSubj['subject_code'], $subjCode) !== 0);

                // Collect linked NAS books directly from the single-source metadata cache
                $linkedBooks = queryNasCatalog([
                    'status'      => 'all',
                    'subject_key' => $existingSubj['subject_key'],
                    'page_size'   => 0,
                ])['books'];

                $fileWarnings = 0;
                foreach ($linkedBooks as $idx => $bookRow) {
                    $curPath     = (string) ($bookRow['file_path'] ?? '');
                    $oldBookCode = (string) ($bookRow['book_code'] ?? '');
                    $parsedOld   = parseBookCodeParts($oldBookCode);

                    if ($prefixChanged) {
                        $seqNum      = $parsedOld['seq'] > 0 ? $parsedOld['seq'] : ($idx + 1);
                        $updatedCode = formatEbookCode($subjCode, $seqNum);
                        $newPath     = renameNasEbookFileToCode($curPath, $updatedCode);
                        if ($newPath !== $curPath) {
                            syncBookCodeRenameInDb($pdo, $oldBookCode, $updatedCode);
                            $curPath = $newPath;
                        }
                    }

                    if ($nameChanged) {
                        if (is_file($curPath) && !isEbookFileLocked($curPath)) {
                            $curMeta = readEbookMetadata($curPath, false);
                            $wRes = writeEbookMetadata($curPath, [
                                'title'                  => (string) ($curMeta['title'] ?? cleanBookTitleFromFilename(basename($curPath))),
                                'subject'                => $subjName,
                                'author'                 => (string) ($curMeta['author'] ?? ''),
                                'publisher'              => (string) ($curMeta['publisher'] ?? ''),
                                'year_published_edition' => (string) ($curMeta['year_published_edition'] ?? ''),
                                'language'               => (string) ($curMeta['language'] ?? ''),
                                'isbn'                   => (string) ($curMeta['isbn'] ?? ''),
                                'tags'                   => (string) ($curMeta['tags'] ?? ''),
                                'description'            => (string) ($curMeta['description'] ?? ''),
                            ]);
                            if (empty($wRes['ok'])) {
                                $fileWarnings++;
                            }
                        } else {
                            $fileWarnings++;
                        }
                    }
                }

                $bookCnt = count($linkedBooks);
                invalidateNasMetadataCacheMemory();
                getSynchronizedNasMetadataCache(true);
                if ($fileWarnings > 0) {
                    setFlashToast(
                        'warning',
                        'Updated "' . $subjName . '" (' . $subjCode . '), but ' . $fileWarnings . ' linked NAS file(s) could not be updated.'
                    );
                } else {
                    $syncNote   = $bookCnt > 0 ? (' across ' . $bookCnt . ' linked NAS e-book(s)') : '';
                    $successMsg = 'Updated subject "' . $subjName . '" (' . $subjCode . ')' . $syncNote . '.';
                }
            }
        }
    }

    if ($errorMsg !== '') {
        setFlashToast('error', $errorMsg);
    } elseif ($successMsg !== '') {
        setFlashToast('success', $successMsg);
    }
    header('Location: subjects.php');
    exit;
}

// Refresh subjects list with live NAS counts
$subjects            = getAllEstablishedSubjects();
$establishedSubjects = $subjects;

// Check if viewing books of a specific subject (`subjects.php?view=IT100`)
$viewParam    = trim((string) ($_GET['view'] ?? ''));
$searchQuery  = trim($_GET['q'] ?? '');
$viewSubject  = null;
$subjectBooks = [];

if ($viewParam !== '') {
    $normView = strtoupper($viewParam);
    if (preg_match('/^(?:MAIN|PAG|DUM|CMSEC?)-([A-Za-z0-9_-]+)$/i', $normView, $vm)) {
        $normView = strtoupper($vm[1]);
    }
    foreach ($subjects as $s) {
        if (strcasecmp($s['subject_key'], $normView) === 0 || strcasecmp((string) $s['subject_name'], $viewParam) === 0) {
            $viewSubject = $s;
            break;
        }
    }

    if (!$viewSubject) {
        setFlashToast('error', 'Subject not found.');
        header('Location: subjects.php');
        exit;
    }

    $subjQueryRes = queryNasCatalog([
        'status'      => 'all',
        'subject_key' => $viewSubject['subject_key'],
        'page_size'   => 0,
    ]);
    $subjectBooks = $subjQueryRes['books'];

    $subjActiveCount   = 0;
    $subjArchivedCount = 0;
    foreach ($subjectBooks as $b) {
        if ($b['status'] === 'active') {
            $subjActiveCount++;
        } else {
            $subjArchivedCount++;
        }
    }
    $currentTab   = ($_GET['tab'] ?? 'active') === 'archived' ? 'archived' : 'active';
    $filterFormat = strtolower(trim($_GET['format'] ?? ''));
    $initPage     = max(1, (int) ($_GET['page'] ?? 1));
    $initialSubjTableState = prepareInitialBookTableState(
        $subjectBooks,
        $currentTab,
        '',
        $filterFormat,
        $searchQuery,
        $initPage,
        10
    );
}

$activeNav = 'subjects';
$pageTitle = $viewSubject
    ? ($viewSubject['subject_name'] . ' — Subjects — JHCSC E-Books')
    : 'Subjects — JHCSC E-Books';
require_once __DIR__ . '/includes/header.php';
?>

<main class="container">
    <?php if ($viewSubject): ?>
        <!-- Dedicated Single-Subject Books View -->
        <div class="page-header">
            <div>
                <div style="margin-bottom: 0.45rem;">
                    <a href="subjects.php" class="btn btn-sm btn-secondary">&larr; Back to Subjects</a>
                </div>
                <h1 class="page-title" style="display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap;">
                    <?= htmlspecialchars($viewSubject['subject_name']) ?>
                    <span class="code-pill"><?= htmlspecialchars($viewSubject['subject_code']) ?></span>
                </h1>
            </div>
        </div>

        <div class="card">
            <div class="tab-nav">
                <button type="button" class="tab-nav-btn <?= $currentTab === 'active' ? 'active' : '' ?>" data-status-tab="active">
                    Active E-Books <span class="tab-pill-count"><?= $subjActiveCount ?></span>
                </button>
                <button type="button" class="tab-nav-btn tab-archived <?= $currentTab === 'archived' ? 'active' : '' ?>" data-status-tab="archived">
                    Archived <span class="tab-pill-count"><?= $subjArchivedCount ?></span>
                </button>
            </div>

            <form method="GET" action="subjects.php" class="filter-bar" data-live-filter-form="#subject-books-tbody" data-page-size="10">
                <input type="hidden" name="view" value="<?= htmlspecialchars($viewSubject['subject_key']) ?>">
                <input type="hidden" name="status" value="<?= htmlspecialchars($currentTab) ?>">
                <input
                    type="text"
                    name="q"
                    placeholder="Search books in <?= htmlspecialchars($viewSubject['subject_name']) ?>..."
                    value="<?= htmlspecialchars($searchQuery) ?>"
                    autocomplete="off"
                >
                <select name="format" style="min-width: 140px;">
                    <option value="">All Formats</option>
                    <option value="pdf" <?= $filterFormat === 'pdf' ? 'selected' : '' ?>>PDF Only</option>
                    <option value="epub" <?= $filterFormat === 'epub' ? 'selected' : '' ?>>EPUB Only</option>
                </select>
            </form>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem; gap: 0.75rem; flex-wrap: wrap;">
                <div style="font-size: 0.82rem; color: var(--text-muted);">
                    Showing <strong data-search-count><?= htmlspecialchars($initialSubjTableState['count_text']) ?></strong> e-book(s) in <strong><?= htmlspecialchars($viewSubject['subject_name']) ?></strong>
                </div>
                <div data-active-tab-action style="<?= $currentTab === 'archived' ? 'display: none;' : '' ?>">
                    <button type="button" class="btn btn-green" onclick="document.getElementById('uploadSubjectBookModal').classList.add('open')">
                        + Add New E-book
                    </button>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table ebooks-catalog-table">
                    <thead>
                        <tr>
                            <th class="col-title">Title of Book/Reference &amp; Metadata</th>
                            <th class="col-code">Book Code</th>
                            <th class="col-format">Format &amp; NAS Status</th>
                            <th class="col-status">Status</th>
                            <th class="col-actions" style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="subject-books-tbody">
                        <tr data-search-empty style="<?= $initialSubjTableState['show_empty'] ? '' : 'display: none;' ?>">
                            <td colspan="5" style="padding: 2.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                <span data-empty-msg data-item-type="e-books"><?= htmlspecialchars($initialSubjTableState['empty_message']) ?></span>
                            </td>
                        </tr>
                        <?php foreach ($subjectBooks as $book): ?>
                            <?php
                            $bCode = (string) ($book['book_code'] ?? '');
                            $isInitiallyVisible = isset($initialSubjTableState['visible_ids'][$bCode]);
                            $toggleReturnUrl = 'subjects.php?view=' . urlencode($viewSubject['subject_key'])
                                . '&tab=' . ($book['status'] === 'active' ? 'active' : 'archived');
                            renderLibrarianBookTableRow($book, $toggleReturnUrl, $isInitiallyVisible, false);
                            ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar" data-pagination style="display: none;"></div>
        </div>

        <?php renderUploadEbookModal('uploadSubjectBookModal', $establishedSubjects, $viewSubject); ?>
        <?php renderViewEbookModal(); ?>
        <?php renderEditEbookModal($establishedSubjects); ?>
    <?php else: ?>
        <!-- Main Subjects Registry View -->
        <?php
        $initialMainSubjCount = 0;
        $normMainQ = mb_strtolower($searchQuery, 'UTF-8');
        foreach ($subjects as $sRow) {
            $blob = mb_strtolower($sRow['subject_name'] . ' ' . $sRow['subject_code'], 'UTF-8');
            if ($normMainQ === '' || strpos($blob, $normMainQ) !== false) {
                $initialMainSubjCount++;
            }
        }
        ?>
        <div class="page-header">
            <div>
                <h1 class="page-title">Subjects</h1>
                <p style="font-size: 0.84rem; color: var(--text-muted); margin-top: 0.25rem;">
                    Subjects are created automatically when uploading e-books. Click <strong>Edit</strong> to customize any subject's name or code prefix.
                </p>
            </div>
        </div>

        <div class="card">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
                <h2 style="font-size: 1.05rem; font-weight: 700;">Library Subjects (<span data-search-count><?= $initialMainSubjCount ?></span>)</h2>
            </div>

            <form method="GET" action="subjects.php" class="filter-bar" data-live-filter-form="#subjects-tbody">
                <input
                    type="text"
                    name="q"
                    placeholder="Type to search by subject name or code..."
                    value="<?= htmlspecialchars($searchQuery) ?>"
                    autocomplete="off"
                >
            </form>

            <?php if (empty($subjects)): ?>
                <div style="padding: 2.25rem 1.5rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                    No subjects yet. Upload an e-book on the <a href="ebooks.php" style="color: var(--primary); font-weight: 600;">E-Books</a> page to automatically establish its Subject.
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Subject Name</th>
                                <th>Code</th>
                                <th>E-Books</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="subjects-tbody">
                            <tr data-search-empty style="<?= $initialMainSubjCount === 0 ? '' : 'display: none;' ?>">
                                <td colspan="4" style="padding: 2.25rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                    <span data-empty-msg data-item-type="subjects">No subjects match your search.</span>
                                </td>
                            </tr>
                            <?php foreach ($subjects as $subj): ?>
                                <?php
                                $count    = (int) $subj['ebook_count'];
                                $subjKey  = (string) $subj['subject_key'];
                                $subjName = (string) $subj['subject_name'];
                                $subjCode = (string) $subj['subject_code'];
                                $blob     = $subjName . ' ' . $subjCode;
                                $isVisible = ($normMainQ === '' || strpos(mb_strtolower($blob, 'UTF-8'), $normMainQ) !== false);
                                $editPayload = htmlspecialchars((string) json_encode([
                                    'subject_id'   => $subjKey,
                                    'subject_name' => $subjName,
                                    'subject_code' => $subjCode,
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                $viewHref = 'subjects.php?view=' . urlencode($subjKey);
                                ?>
                                <tr
                                    data-search-item
                                    data-search-text="<?= htmlspecialchars($blob) ?>"
                                    <?= $isVisible ? '' : 'style="display: none;"' ?>
                                >
                                    <td style="font-weight: 600;">
                                        <?= htmlspecialchars($subjName) ?>
                                    </td>
                                    <td>
                                        <span class="code-pill"><?= htmlspecialchars($subjCode) ?></span>
                                    </td>
                                    <td>
                                        <span class="badge <?= $count > 0 ? 'badge-green' : 'badge-gray' ?>">
                                            <?= $count ?> <?= $count === 1 ? 'book' : 'books' ?>
                                        </span>
                                    </td>
                                    <td style="text-align: right;">
                                        <div style="display: inline-flex; gap: 0.4rem;">
                                            <a href="<?= htmlspecialchars($viewHref) ?>" class="btn btn-sm btn-secondary">
                                                View Books
                                            </a>

                                            <button
                                                type="button"
                                                class="btn btn-sm btn-secondary"
                                                onclick='openEditSubjectModal(<?= $editPayload ?>)'
                                            >
                                                Edit
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</main>

<!-- Edit Subject Modal -->
<div class="modal-backdrop" id="editSubjectModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Edit Subject</h3>
            <button type="button" class="modal-close" onclick="closeEditSubjectModal()">&times;</button>
        </div>
        <form method="POST" action="subjects.php">
            <input type="hidden" name="action" value="edit_subject">
            <input type="hidden" id="edit_subject_id" name="subject_id" value="">

            <div class="form-row">
                <div class="form-group">
                    <label for="edit_subject_name">Subject Name <span class="opt">(Required)</span></label>
                    <input type="text" id="edit_subject_name" name="subject_name" maxlength="100" required>
                </div>

                <div class="form-group">
                    <label for="edit_subject_code">Code Prefix <span class="opt">(Required)</span></label>
                    <input
                        type="text"
                        id="edit_subject_code"
                        name="subject_code"
                        maxlength="20"
                        required
                        pattern="[A-Za-z0-9_-]+"
                        style="text-transform: uppercase;"
                        oninput="this.value=this.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '');"
                    >
                </div>
            </div>

            <p style="font-size: 0.76rem; color: var(--text-muted); margin-top: -0.25rem;">
                Saving updates linked NAS Book Codes and syncs embedded file metadata automatically.
            </p>

            <div style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1.25rem;">
                <button type="button" class="btn btn-secondary" onclick="closeEditSubjectModal()">Cancel</button>
                <button type="submit" class="btn btn-green">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openEditSubjectModal(subj) {
        document.getElementById('edit_subject_id').value = subj.subject_id || '';
        document.getElementById('edit_subject_name').value = subj.subject_name || '';
        document.getElementById('edit_subject_code').value = subj.subject_code || '';
        document.getElementById('editSubjectModal').classList.add('open');
        setTimeout(function () { document.getElementById('edit_subject_name').focus(); }, 50);
    }

    function closeEditSubjectModal() {
        document.getElementById('editSubjectModal').classList.remove('open');
    }
</script>
</body>
</html>
