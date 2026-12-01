<?php
/**
 * librarian/subjects.php — Established Subjects Registry, Code Prefixes & Campus Assignment
 * Subjects are registered here (Name, Code Prefix, Campus) and selected strictly via dropdown
 * when cataloging e-books—keeping `NAS_STORAGE` flat while synchronizing file metadata cleanly.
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

// Automatically discover any new .pdf/.epub files placed in NAS_STORAGE_PATH
autoDiscoverNasBooks($pdo, $librarianId);
$campuses            = getJhcscCampuses();
$establishedSubjects = getAllEstablishedSubjects($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Add Established Subject (Name + Code Prefix + Campus)
    if ($action === 'add_subject') {
        $subjName = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($_POST['subject_name'] ?? ''))), 0, 100);
        $subjCode = sanitizeSubjectCode((string) ($_POST['subject_code'] ?? ''));
        $campus   = normalizeJhcscBookCampus((string) ($_POST['campus'] ?? ''));

        if ($subjName === '' || $subjCode === '' || $campus === '') {
            $errorMsg = 'Campus, Subject Name, and Code Prefix are required.';
        } else {
            $dupName = $pdo->prepare("
                SELECT COUNT(*)
                FROM subjects
                WHERE LOWER(TRIM(subject_name)) = LOWER(?) AND LOWER(TRIM(campus)) = LOWER(?)
            ");
            $dupName->execute([$subjName, $campus]);

            $dupCode = $pdo->prepare("
                SELECT COUNT(*)
                FROM subjects
                WHERE LOWER(TRIM(subject_code)) = LOWER(?) AND LOWER(TRIM(campus)) = LOWER(?)
            ");
            $dupCode->execute([$subjCode, $campus]);

            if ((int) $dupName->fetchColumn() > 0) {
                $errorMsg = '"' . $subjName . '" already exists for ' . $campus . '.';
            } elseif ((int) $dupCode->fetchColumn() > 0) {
                $errorMsg = 'Code prefix "' . $subjCode . '" is already used in ' . $campus . '.';
            } else {
                $ins = $pdo->prepare("
                    INSERT INTO subjects (subject_name, subject_code, campus)
                    VALUES (?, ?, ?)
                ");
                $ins->execute([$subjName, $subjCode, $campus]);
                $successMsg = 'Added subject "' . $subjName . '" (' . $subjCode . ') for ' . $campus . '.';
            }
        }
    }

    // 2. Edit Subject (syncs Subject Name, Code Prefix, Campus across DB & linked NAS files)
    elseif ($action === 'edit_subject') {
        $subjectId = (int) ($_POST['subject_id'] ?? 0);
        $subjName  = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($_POST['subject_name'] ?? ''))), 0, 100);
        $subjCode  = sanitizeSubjectCode((string) ($_POST['subject_code'] ?? ''));
        $campus    = normalizeJhcscBookCampus((string) ($_POST['campus'] ?? ''));

        if ($subjectId <= 0 || $subjName === '' || $subjCode === '' || $campus === '') {
            $errorMsg = 'Campus, Subject Name, and Code Prefix are required.';
        } else {
            $curStmt = $pdo->prepare("SELECT * FROM subjects WHERE subject_id = ? LIMIT 1");
            $curStmt->execute([$subjectId]);
            $existingSubj = $curStmt->fetch();

            if (!$existingSubj) {
                $errorMsg = 'Subject record not found.';
            } else {
                $dupName = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM subjects
                    WHERE subject_id != ? AND LOWER(TRIM(subject_name)) = LOWER(?) AND LOWER(TRIM(campus)) = LOWER(?)
                ");
                $dupName->execute([$subjectId, $subjName, $campus]);

                $dupCode = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM subjects
                    WHERE subject_id != ? AND LOWER(TRIM(subject_code)) = LOWER(?) AND LOWER(TRIM(campus)) = LOWER(?)
                ");
                $dupCode->execute([$subjectId, $subjCode, $campus]);

                if ((int) $dupName->fetchColumn() > 0) {
                    $errorMsg = '"' . $subjName . '" already exists for ' . $campus . '.';
                } elseif ((int) $dupCode->fetchColumn() > 0) {
                    $errorMsg = 'Code prefix "' . $subjCode . '" is already used in ' . $campus . '.';
                } else {
                    $nameOrCampusChanged = (
                        $existingSubj['subject_name'] !== $subjName ||
                        $existingSubj['campus'] !== $campus
                    );
                    $prefixChanged = (
                        $existingSubj['subject_code'] !== $subjCode ||
                        $existingSubj['campus'] !== $campus
                    );

                    $upd = $pdo->prepare("
                        UPDATE subjects
                        SET subject_name = ?, subject_code = ?, campus = ?
                        WHERE subject_id = ?
                    ");
                    $upd->execute([$subjName, $subjCode, $campus, $subjectId]);

                    $linkedStmt = $pdo->prepare("SELECT * FROM ebooks WHERE subject_id = ? ORDER BY ebook_id ASC");
                    $linkedStmt->execute([$subjectId]);
                    $linkedBooks = $linkedStmt->fetchAll();

                    if ($prefixChanged && !empty($linkedBooks)) {
                        $updCodeStmt = $pdo->prepare("UPDATE ebooks SET book_code = ?, file_path = ? WHERE ebook_id = ?");
                        $seqCursor   = max(1, (int) ($existingSubj['next_seq'] ?? 1));
                        $seqUpdated  = false;
                        foreach ($linkedBooks as &$b) {
                            $seqNum = parseEbookCodeSequence((string) ($b['book_code'] ?? ''));
                            if ($seqNum <= 0) {
                                $seqNum = $seqCursor++;
                                $seqUpdated = true;
                            }
                            $updatedBookCode = formatEbookCode($campus, $subjCode, $seqNum);
                            $oldPath         = (string) $b['file_path'];
                            $physPath        = resolveEbookPhysicalPath($oldPath);
                            $newPath         = $oldPath;
                            if ($physPath !== '' && is_file($physPath)) {
                                $oldBase = pathinfo($physPath, PATHINFO_FILENAME);
                                if (strcasecmp($oldBase, (string) ($b['book_code'] ?? '')) === 0) {
                                    $newPath = renameNasEbookFileToCode($physPath, $updatedBookCode);
                                }
                            }
                            $updCodeStmt->execute([$updatedBookCode, $newPath, (int) $b['ebook_id']]);
                            $b['file_path'] = $newPath;
                            $b['book_code'] = $updatedBookCode;
                        }
                        unset($b);
                        if ($seqUpdated) {
                            $pdo->prepare("UPDATE subjects SET next_seq = ? WHERE subject_id = ?")->execute([$seqCursor, $subjectId]);
                        }
                    }

                    $fileWarnings = 0;
                    if ($nameOrCampusChanged && !empty($linkedBooks)) {
                        foreach ($linkedBooks as $b) {
                            $physPath = resolveEbookPhysicalPath((string) $b['file_path']);
                            if (is_file($physPath) && !isEbookFileLocked($physPath)) {
                                $wRes = writeEbookMetadata($physPath, [
                                    'title'                  => (string) ($b['title'] ?? ''),
                                    'subject'                => $subjName,
                                    'campus'                 => $campus,
                                    'author'                 => (string) ($b['author'] ?? ''),
                                    'publisher'              => (string) ($b['publisher'] ?? ''),
                                    'year_published_edition' => (string) ($b['year_published_edition'] ?? ''),
                                    'language'               => (string) ($b['language'] ?? ''),
                                    'isbn'                   => (string) ($b['isbn'] ?? ''),
                                    'tags'                   => (string) ($b['tags'] ?? ''),
                                    'description'            => (string) ($b['description'] ?? ''),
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
                    if ($fileWarnings > 0) {
                        setFlashToast(
                            'warning',
                            'Updated "' . $subjName . '" (' . $subjCode . ' — ' . $campus . ') in database, but ' . $fileWarnings . ' linked file(s) could not be updated on disk.'
                        );
                    } else {
                        $syncNote = $bookCnt > 0 ? (' across ' . $bookCnt . ' linked e-book(s)') : '';
                        $successMsg = 'Updated subject "' . $subjName . '" (' . $subjCode . ' — ' . $campus . ')' . $syncNote . '.';
                    }
                }
            }
        }
    }

    // 3. Delete Established Subject (only allowed when 0 e-books reference it)
    elseif ($action === 'delete_subject') {
        $subjectId = (int) ($_POST['subject_id'] ?? 0);
        if ($subjectId > 0) {
            $curStmt = $pdo->prepare("SELECT subject_name, campus FROM subjects WHERE subject_id = ? LIMIT 1");
            $curStmt->execute([$subjectId]);
            $subjRow = $curStmt->fetch();

            if (!$subjRow) {
                $errorMsg = 'Subject not found.';
            } else {
                $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM ebooks WHERE subject_id = ?");
                $cntStmt->execute([$subjectId]);
                $bookCnt = (int) $cntStmt->fetchColumn();

                if ($bookCnt > 0) {
                    $errorMsg = 'Cannot delete "' . $subjRow['subject_name'] . ' — ' . $subjRow['campus'] . '": ' . $bookCnt . ' e-book(s) are still assigned to it.';
                } else {
                    $del = $pdo->prepare("DELETE FROM subjects WHERE subject_id = ?");
                    $del->execute([$subjectId]);
                    $successMsg = 'Deleted subject "' . $subjRow['subject_name'] . ' — ' . $subjRow['campus'] . '".';
                }
            }
        }
    }

    if ($errorMsg !== '') {
        setFlashToast('error', $errorMsg);
    } elseif ($successMsg !== '') {
        setFlashToast('success', $successMsg);
    }
    header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'subjects.php'));
    exit;
}

// Fetch all established subjects along with linked e-book counts
$subjects = $pdo->query("
    SELECT s.subject_id,
           s.subject_name,
           s.subject_code,
           s.campus,
           s.created_at,
           COUNT(e.ebook_id) AS ebook_count,
           SUM(CASE WHEN e.status = 'active' THEN 1 ELSE 0 END) AS active_count
    FROM subjects s
    LEFT JOIN ebooks e ON e.subject_id = s.subject_id
    GROUP BY s.subject_id, s.subject_name, s.subject_code, s.campus, s.created_at
    ORDER BY FIELD(s.campus, 'Main Campus', 'Pagadian Campus', 'Dumingag Campus', 'Canuto MS Enerio Campus'),
             s.campus ASC,
             s.subject_name ASC
")->fetchAll();

// Check if viewing books of a specific subject (`subjects.php?view=<subject_id>`)
$viewParam    = trim((string) ($_GET['view'] ?? ''));
$filterCampus = trim((string) ($_GET['campus'] ?? ''));
if ($filterCampus !== '' && !in_array($filterCampus, $campuses, true)) {
    $normC = normalizeJhcscBookCampus($filterCampus);
    $filterCampus = $normC !== '' ? $normC : '';
}
$searchQuery  = trim($_GET['q'] ?? '');
$viewSubject  = null;
$subjectBooks = [];

if ($viewParam !== '') {
    if (ctype_digit($viewParam)) {
        $targetSid = (int) $viewParam;
        foreach ($subjects as $s) {
            if ((int) $s['subject_id'] === $targetSid) {
                $viewSubject = $s;
                break;
            }
        }
    } else {
        foreach ($subjects as $s) {
            if (strcasecmp((string) $s['subject_name'], $viewParam) === 0) {
                if ($filterCampus === '' || strcasecmp((string) $s['campus'], $filterCampus) === 0) {
                    $viewSubject = $s;
                    break;
                }
            }
        }
    }

    if (!$viewSubject) {
        setFlashToast('error', 'Subject not found.');
        header('Location: subjects.php');
        exit;
    }

    $stmtBooks = $pdo->prepare("
        SELECT e.*,
               s.subject_name AS subject,
               s.subject_code,
               s.campus,
               l.first_name AS lib_first,
               l.last_name AS lib_last
        FROM ebooks e
        INNER JOIN subjects s ON s.subject_id = e.subject_id
        LEFT JOIN librarians l ON l.librarian_id = e.librarian_id
        WHERE e.subject_id = ?
        ORDER BY e.title ASC
    ");
    $stmtBooks->execute([(int) $viewSubject['subject_id']]);
    $subjectBooks = $stmtBooks->fetchAll();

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
                    <a href="subjects.php<?= $filterCampus !== '' ? ('?campus=' . urlencode($filterCampus)) : '' ?>" class="btn btn-sm btn-secondary">&larr; Back to Subjects</a>
                </div>
                <h1 class="page-title" style="display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap;">
                    <?= htmlspecialchars($viewSubject['subject_name']) ?>
                    <span class="code-pill"><?= htmlspecialchars($viewSubject['subject_code']) ?></span>
                    <span class="badge badge-blue"><?= htmlspecialchars($viewSubject['campus']) ?></span>
                </h1>
            </div>
        </div>

        <div class="card">
            <!-- Active / Archived E-Book Tabs -->
            <div class="tab-nav">
                <button type="button" class="tab-nav-btn <?= $currentTab === 'active' ? 'active' : '' ?>" data-status-tab="active">
                    Active E-Books <span class="tab-pill-count"><?= $subjActiveCount ?></span>
                </button>
                <button type="button" class="tab-nav-btn tab-archived <?= $currentTab === 'archived' ? 'active' : '' ?>" data-status-tab="archived">
                    Archived <span class="tab-pill-count"><?= $subjArchivedCount ?></span>
                </button>
            </div>

            <!-- Live Search & Format Filter Bar -->
            <form method="GET" action="subjects.php" class="filter-bar" data-live-filter-form="#subject-books-tbody" data-page-size="10">
                <input type="hidden" name="view" value="<?= (int) $viewSubject['subject_id'] ?>">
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
                    Showing <strong data-search-count><?= htmlspecialchars($initialSubjTableState['count_text']) ?></strong> e-book(s) in <strong><?= htmlspecialchars($viewSubject['subject_name'] . ' — ' . $viewSubject['campus']) ?></strong>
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
                            <th class="col-campus">Campus</th>
                            <th class="col-format">Format &amp; NAS Status</th>
                            <th class="col-status">Status</th>
                            <th class="col-actions" style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="subject-books-tbody">
                        <tr data-search-empty style="<?= $initialSubjTableState['show_empty'] ? '' : 'display: none;' ?>">
                            <td colspan="6" style="padding: 2.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                <span data-empty-msg data-item-type="e-books"><?= htmlspecialchars($initialSubjTableState['empty_message']) ?></span>
                            </td>
                        </tr>
                        <?php foreach ($subjectBooks as $book): ?>
                            <?php
                            $isInitiallyVisible = isset($initialSubjTableState['visible_ids'][(int) $book['ebook_id']]);
                            $toggleReturnUrl = 'subjects.php?view=' . (int) $viewSubject['subject_id']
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
            $matchesCamp = ($filterCampus === '' || strcasecmp((string) $sRow['campus'], $filterCampus) === 0);
            $blob = mb_strtolower($sRow['subject_name'] . ' ' . $sRow['subject_code'] . ' ' . $sRow['campus'], 'UTF-8');
            $matchesText = ($normMainQ === '' || strpos($blob, $normMainQ) !== false);
            if ($matchesCamp && $matchesText) {
                $initialMainSubjCount++;
            }
        }
        ?>
        <div class="page-header">
            <div>
                <h1 class="page-title">Subjects</h1>
            </div>
            <div>
                <button type="button" class="btn btn-green" onclick="openAddSubjectModal()">+ Add Subject</button>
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
                    placeholder="Type to search by subject name, code, or campus..."
                    value="<?= htmlspecialchars($searchQuery) ?>"
                    autocomplete="off"
                >
                <select name="campus" style="min-width: 170px;">
                    <option value="">All Campuses</option>
                    <?php foreach ($campuses as $campOpt): ?>
                        <option value="<?= htmlspecialchars($campOpt) ?>" <?= strcasecmp($filterCampus, $campOpt) === 0 ? 'selected' : '' ?>>
                            <?= htmlspecialchars($campOpt) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <?php if (empty($subjects)): ?>
                <div style="padding: 2.25rem 1.5rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                    No subjects registered yet. Click <strong>+ Add Subject</strong> above to establish your first Subject and Campus.
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Subject Name</th>
                                <th>Code</th>
                                <th>Campus</th>
                                <th>E-Books</th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="subjects-tbody">
                            <tr data-search-empty style="<?= $initialMainSubjCount === 0 ? '' : 'display: none;' ?>">
                                <td colspan="5" style="padding: 2.25rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                    <span data-empty-msg data-item-type="subjects">No subjects match your search or campus filter.</span>
                                </td>
                            </tr>
                            <?php foreach ($subjects as $subj): ?>
                                <?php
                                $count      = (int) $subj['ebook_count'];
                                $subjName   = (string) $subj['subject_name'];
                                $subjCode   = (string) $subj['subject_code'];
                                $subjCampus = (string) $subj['campus'];
                                $blob       = $subjName . ' ' . $subjCode . ' ' . $subjCampus;
                                $isVisible  = ($filterCampus === '' || strcasecmp($subjCampus, $filterCampus) === 0)
                                    && ($normMainQ === '' || strpos(mb_strtolower($blob, 'UTF-8'), $normMainQ) !== false);
                                $editPayload = htmlspecialchars(json_encode([
                                    'subject_id'   => (int) $subj['subject_id'],
                                    'subject_name' => $subjName,
                                    'subject_code' => $subjCode,
                                    'campus'       => $subjCampus,
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                $viewHref = 'subjects.php?view=' . (int) $subj['subject_id']
                                    . ($filterCampus !== '' ? '&campus=' . urlencode($filterCampus) : '');
                                ?>
                                <tr
                                    data-search-item
                                    data-campus="<?= htmlspecialchars($subjCampus) ?>"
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
                                        <span class="badge badge-blue"><?= htmlspecialchars($subjCampus) ?></span>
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

                                            <?php if ($count === 0): ?>
                                                <form method="POST" action="subjects.php" style="display: inline;" onsubmit="return handleDeleteSubjectSubmit(event, this, <?= htmlspecialchars(json_encode($subjName . ' — ' . $subjCampus), ENT_QUOTES) ?>)">
                                                    <input type="hidden" name="action" value="delete_subject">
                                                    <input type="hidden" name="subject_id" value="<?= (int) $subj['subject_id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-danger-outline">Delete</button>
                                                </form>
                                            <?php endif; ?>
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

<!-- Add Subject Modal -->
<div class="modal-backdrop" id="addSubjectModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Add New Subject</h3>
            <button type="button" class="modal-close" onclick="closeAddSubjectModal()">&times;</button>
        </div>
        <form method="POST" action="subjects.php">
            <input type="hidden" name="action" value="add_subject">

            <div class="form-group">
                <label for="add_subject_campus">Campus <span class="opt">(Required)</span></label>
                <select id="add_subject_campus" name="campus" required>
                    <option value="">-- Select Campus --</option>
                    <?php foreach ($campuses as $campOpt): ?>
                        <option value="<?= htmlspecialchars($campOpt) ?>"><?= htmlspecialchars($campOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="add_subject_name">Subject Name <span class="opt">(Required)</span></label>
                    <input
                        type="text"
                        id="add_subject_name"
                        name="subject_name"
                        maxlength="100"
                        required
                        placeholder="e.g. Nursing, Information Technology"
                        oninput="suggestSubjectCodePrefix(this.value)"
                    >
                </div>

                <div class="form-group">
                    <label for="add_subject_code">Code Prefix <span class="opt">(Required)</span></label>
                    <input
                        type="text"
                        id="add_subject_code"
                        name="subject_code"
                        maxlength="20"
                        required
                        pattern="[A-Za-z0-9_-]+"
                        placeholder="e.g. NURS, IT"
                        style="text-transform: uppercase;"
                        oninput="this.dataset.manual='1'; this.value=this.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '');"
                    >
                </div>
            </div>

            <p style="font-size: 0.76rem; color: var(--text-muted); margin-top: -0.25rem;">
                Pre-added Subjects appear in the Add/Edit E-Book dropdown as <strong>Subject Name — Campus</strong> and are written into each book's embedded metadata.
            </p>

            <div style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1.25rem;">
                <button type="button" class="btn btn-secondary" onclick="closeAddSubjectModal()">Cancel</button>
                <button type="submit" class="btn btn-green">Save Subject</button>
            </div>
        </form>
    </div>
</div>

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

            <div class="form-group">
                <label for="edit_subject_campus">Campus <span class="opt">(Required)</span></label>
                <select id="edit_subject_campus" name="campus" required>
                    <option value="">-- Select Campus --</option>
                    <?php foreach ($campuses as $campOpt): ?>
                        <option value="<?= htmlspecialchars($campOpt) ?>"><?= htmlspecialchars($campOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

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
                Saving updates all e-books assigned to this Subject in the catalog and syncs their embedded file metadata.
            </p>

            <div style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1.25rem;">
                <button type="button" class="btn btn-secondary" onclick="closeEditSubjectModal()">Cancel</button>
                <button type="submit" class="btn btn-green">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
    function suggestSubjectCodePrefix(subjName) {
        const codeInput = document.getElementById('add_subject_code');
        if (!codeInput || codeInput.dataset.manual === '1') return;
        const stopWords = new Set(['of', 'and', 'the', 'in', 'for', 'to', 'on', 'with', 'a', 'an']);
        const rawWords = String(subjName || '').trim().split(/[^A-Za-z0-9]+/).filter(Boolean);
        let sigWords = rawWords.filter(function (w) { return !stopWords.has(w.toLowerCase()); });
        if (sigWords.length === 0) sigWords = rawWords;
        if (sigWords.length === 0) {
            codeInput.value = '';
            return;
        }
        let code = '';
        if (sigWords.length === 1) {
            code = sigWords[0].slice(0, 4).toUpperCase();
        } else {
            code = sigWords.map(function (w) { return w.charAt(0).toUpperCase(); }).join('');
            if (code.length < 2) {
                code = sigWords[0].slice(0, 4).toUpperCase();
            }
        }
        codeInput.value = code.slice(0, 12);
    }

    function openAddSubjectModal() {
        const campSel = document.getElementById('add_subject_campus');
        const mainFilter = document.querySelector('#subjects-tbody') ? document.querySelector('select[name="campus"]') : null;
        if (campSel) {
            campSel.value = (mainFilter && mainFilter.value) ? mainFilter.value : '';
        }
        const nameEl = document.getElementById('add_subject_name');
        const codeEl = document.getElementById('add_subject_code');
        if (nameEl) nameEl.value = '';
        if (codeEl) {
            codeEl.value = '';
            codeEl.dataset.manual = '0';
        }
        document.getElementById('addSubjectModal').classList.add('open');
        setTimeout(function () {
            if (campSel && !campSel.value) campSel.focus();
            else if (nameEl) nameEl.focus();
        }, 50);
    }

    function closeAddSubjectModal() {
        document.getElementById('addSubjectModal').classList.remove('open');
    }

    function openEditSubjectModal(subj) {
        document.getElementById('edit_subject_id').value = subj.subject_id || '';
        document.getElementById('edit_subject_name').value = subj.subject_name || '';
        document.getElementById('edit_subject_code').value = subj.subject_code || '';
        document.getElementById('edit_subject_campus').value = subj.campus || 'Main Campus';
        document.getElementById('editSubjectModal').classList.add('open');
        setTimeout(function () { document.getElementById('edit_subject_name').focus(); }, 50);
    }

    function closeEditSubjectModal() {
        document.getElementById('editSubjectModal').classList.remove('open');
    }

    async function handleDeleteSubjectSubmit(event, form, label) {
        event.preventDefault();
        const ok = (typeof Toast !== 'undefined' && typeof Toast.confirm === 'function')
            ? await Toast.confirm({
                title: 'Delete Subject',
                message: 'Delete "' + label + '"? Only empty subjects with 0 books can be deleted.',
                confirmText: 'Delete',
                cancelText: 'Cancel',
                danger: true
            })
            : window.confirm('Delete "' + label + '"?');
        if (ok) {
            form.submit();
        }
        return false;
    }
</script>
</body>
</html>
