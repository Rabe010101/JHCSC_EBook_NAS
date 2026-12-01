<?php
/**
 * librarian/ebooks.php — E-Book Catalog & Upload Management (`ebooks` table)
 * Allows Librarians to upload new .pdf/.epub files into flat NAS storage,
 * edit e-book metadata (including Subject)/covers, and manage active/archived status.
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

// Fast AJAX endpoints for live automated PDF & EPUB metadata inspection (skip full NAS scan)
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
        if (empty($payload['locked'])) {
            $candTitle = trim((string) ($payload['metadata']['title'] ?? '')) !== ''
                ? (string) $payload['metadata']['title']
                : (string) ($payload['fallback_title'] ?? '');
            $payload['duplicates'] = findPotentialDuplicateEbooks(
                $pdo,
                $candTitle,
                (string) ($payload['metadata']['author'] ?? ''),
                (string) ($payload['metadata']['isbn'] ?? ''),
                $origName
            );
        } else {
            $payload['duplicates'] = [];
        }
        echo json_encode($payload);
        exit;
    }

    if ($ajaxAction === 'check_duplicate_ebook') {
        header('Content-Type: application/json; charset=UTF-8');
        $dups = findPotentialDuplicateEbooks(
            $pdo,
            (string) ($_POST['title'] ?? ''),
            (string) ($_POST['author'] ?? ''),
            (string) ($_POST['isbn'] ?? ''),
            (string) ($_POST['filename'] ?? ''),
            (int) ($_POST['exclude_ebook_id'] ?? 0)
        );
        echo json_encode(['ok' => true, 'duplicates' => $dups]);
        exit;
    }

    if ($ajaxAction === 'read_ebook_file_metadata') {
        header('Content-Type: application/json; charset=UTF-8');
        $ebookId = (int) ($_POST['ebook_id'] ?? 0);
        if ($ebookId <= 0) {
            echo json_encode(['ok' => false, 'message' => 'Invalid e-book ID.']);
            exit;
        }
        $stmt = $pdo->prepare("
            SELECT *
            FROM ebooks
            WHERE ebook_id = ?
            LIMIT 1
        ");
        $stmt->execute([$ebookId]);
        $row = $stmt->fetch();
        if (!$row) {
            echo json_encode(['ok' => false, 'message' => 'E-book record not found.']);
            exit;
        }
        $physPath = resolveEbookPhysicalPath($row['file_path']);
        if (!is_file($physPath)) {
            echo json_encode(['ok' => false, 'message' => 'Physical NAS file not found on disk.']);
            exit;
        }
        echo json_encode(buildEbookMetadataPreviewPayload($physPath, basename($physPath)));
        exit;
    }
}

autoDiscoverNasBooks($pdo, $librarianId);

// Helper to handle optional cover image upload
function handleCoverUpload(array $fileInput, ?string &$errOut): ?string {
    if (empty($fileInput['name']) || $fileInput['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($fileInput['error'] !== UPLOAD_ERR_OK) {
        $errOut = 'Cover image upload failed (Error code ' . (int) $fileInput['error'] . ').';
        return null;
    }
    $ext = strtolower(pathinfo($fileInput['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        $errOut = 'Cover image must be a JPG, PNG, or WEBP file.';
        return null;
    }
    $coverDir = __DIR__ . '/../assets/uploads/covers';
    if (!is_dir($coverDir)) {
        @mkdir($coverDir, 0777, true);
    }
    $fileName = 'cover_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destAbs  = $coverDir . '/' . $fileName;
    if (!move_uploaded_file($fileInput['tmp_name'], $destAbs)) {
        $errOut = 'Failed to save uploaded cover image.';
        return null;
    }
    return 'assets/uploads/covers/' . $fileName;
}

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

    // 1. Upload a new E-Book (.pdf or .epub) into flat NAS storage
    if ($action === 'upload_ebook') {
        $title       = mb_substr(trim($_POST['title'] ?? ''), 0, 255);
        $subjectId   = (int) ($_POST['subject_id'] ?? 0);
        $author      = mb_substr(trim($_POST['author'] ?? ''), 0, 255);
        $publisher   = mb_substr(trim($_POST['publisher'] ?? ''), 0, 255);
        $yearEd      = mb_substr(trim($_POST['year_published_edition'] ?? ''), 0, 100);
        $language    = mb_substr(trim($_POST['language'] ?? ''), 0, 50);
        $isbn        = mb_substr(trim($_POST['isbn'] ?? ''), 0, 50);
        $tags        = normalizeBookTagsString((string) ($_POST['tags'] ?? ''), 500);
        $description = trim($_POST['description'] ?? '');

        $subjectRow = null;
        if ($subjectId > 0) {
            $sLookup = $pdo->prepare("SELECT subject_id, subject_name, subject_code, campus FROM subjects WHERE subject_id = ? LIMIT 1");
            $sLookup->execute([$subjectId]);
            $subjectRow = $sLookup->fetch() ?: null;
        }

        if ($subjectId <= 0 || !$subjectRow) {
            $errorMsg = 'Please select an established Subject from the list.';
        } elseif (!empty($_FILES['ebook_file']['error']) && in_array((int) $_FILES['ebook_file']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $errorMsg = 'Upload exceeded the server limit (' . ini_get('upload_max_filesize') . '). For very large files, copy the file directly into the NAS storage folder so it auto-imports with metadata.';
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
                    $dups = [];
                    if (!$confirmDuplicate) {
                        $metaInspectedPre = ($_POST['meta_inspected'] ?? '0') === '1';
                        $preMeta = readEbookMetadata($tmpFile, false, '', $ext);
                        $dupTitle  = $title !== '' ? $title : ((!$metaInspectedPre && !empty($preMeta['title'])) ? $preMeta['title'] : cleanBookTitleFromFilename($origName));
                        $dupAuthor = ($author !== '' || $metaInspectedPre) ? $author : (string) ($preMeta['author'] ?? '');
                        $dupIsbn   = ($isbn !== '' || $metaInspectedPre) ? $isbn : (string) ($preMeta['isbn'] ?? '');
                        $dups      = findPotentialDuplicateEbooks($pdo, $dupTitle, $dupAuthor, $dupIsbn, $origName);
                    }

                    if (!empty($dups)) {
                        $errorMsg = formatDuplicateCatalogMessage($dups, 'Confirm upload if adding a separate copy is intentional.');
                    }
                }

                if ($errorMsg === '') {
                    $absNasBase = rtrim(str_replace('\\', '/', NAS_STORAGE_PATH), '/');
                    if (!is_dir($absNasBase)) {
                        @mkdir($absNasBase, 0777, true);
                    }

                    $autoCover         = ($_POST['auto_cover'] ?? '0') === '1';
                    $coverPath         = handleCoverUpload($_FILES['cover_image'] ?? [], $errorMsg);
                    $renderedCoverPath = ($errorMsg === '' && $coverPath === null && $autoCover)
                        ? saveRenderedCoverDataUrl($_POST['rendered_cover_data'] ?? '', 'p1_' . time() . '_' . bin2hex(random_bytes(3)))
                        : null;

                    if ($errorMsg === '') {
                        $fullNasFilePath = '';
                        try {
                            $pdo->beginTransaction();
                            $bookCode       = allocateNextSubjectBookCode($pdo, (int) $subjectRow['subject_id']);
                            $targetFileName = $bookCode . '.' . $ext;
                            $fullNasFilePath = $absNasBase . '/' . $targetFileName;
                            if (file_exists($fullNasFilePath)) {
                                $targetFileName  = $bookCode . '_' . time() . '.' . $ext;
                                $fullNasFilePath = $absNasBase . '/' . $targetFileName;
                            }

                            if (!move_uploaded_file($tmpFile, $fullNasFilePath)) {
                                $pdo->rollBack();
                                foreach ([$coverPath, $renderedCoverPath] as $cleanupRel) {
                                    if ($cleanupRel !== null && is_file(__DIR__ . '/../' . $cleanupRel)) {
                                        @unlink(__DIR__ . '/../' . $cleanupRel);
                                    }
                                }
                                $errorMsg = 'Could not save the e-book file to NAS storage.';
                            } else {
                                // Extract embedded cover for EPUBs only when optional auto-cover is checked and no custom/rendered cover exists
                                $metaInspected         = ($_POST['meta_inspected'] ?? '0') === '1';
                                $shouldExtractEmbedded = ($coverPath === null && $renderedCoverPath === null && $autoCover);
                                $embedded = readEbookMetadata($fullNasFilePath, $shouldExtractEmbedded, md5(strtolower($targetFileName)));

                                $finalTitle     = $title !== '' ? $title : ((!$metaInspected && !empty($embedded['title'])) ? $embedded['title'] : cleanBookTitleFromFilename($origName));
                                $finalSubject   = (string) $subjectRow['subject_name'];
                                $finalCampus    = (string) $subjectRow['campus'];
                                $finalAuthor    = ($author !== '' || $metaInspected) ? $author : (string) ($embedded['author'] ?? '');
                                $finalPublisher = ($publisher !== '' || $metaInspected) ? $publisher : (string) ($embedded['publisher'] ?? '');
                                $finalYearEd    = ($yearEd !== '' || $metaInspected) ? $yearEd : (string) ($embedded['year_published_edition'] ?? '');
                                $finalLanguage  = ($language !== '' || $metaInspected) ? $language : (string) ($embedded['language'] ?? '');
                                $finalIsbn      = ($isbn !== '' || $metaInspected) ? $isbn : (string) ($embedded['isbn'] ?? '');
                                $finalTags      = ($tags !== '' || $metaInspected) ? $tags : normalizeBookTagsString((string) ($embedded['tags'] ?? ''), 500);
                                $finalDesc      = ($description !== '' || $metaInspected) ? $description : (string) ($embedded['description'] ?? '');
                                $finalCover     = $coverPath ?? $renderedCoverPath ?? ($shouldExtractEmbedded ? ($embedded['cover_image'] ?? null) : null);

                                $uploadedCoverAbs = ($coverPath !== null) ? (__DIR__ . '/../' . $coverPath) : null;
                                $writeRes = writeEbookMetadata($fullNasFilePath, [
                                    'title'                  => $finalTitle,
                                    'subject'                => $finalSubject,
                                    'campus'                 => $finalCampus,
                                    'author'                 => $finalAuthor,
                                    'publisher'              => $finalPublisher,
                                    'year_published_edition' => $finalYearEd,
                                    'language'               => $finalLanguage,
                                    'isbn'                   => $finalIsbn,
                                    'tags'                   => $finalTags,
                                    'description'            => $finalDesc,
                                ], $uploadedCoverAbs);

                                if (!empty($writeRes['locked'])) {
                                    @unlink($fullNasFilePath);
                                    foreach ([$coverPath, $renderedCoverPath] as $cleanupRel) {
                                        if ($cleanupRel !== null && is_file(__DIR__ . '/../' . $cleanupRel)) {
                                            @unlink(__DIR__ . '/../' . $cleanupRel);
                                        }
                                    }
                                    $pdo->rollBack();
                                    $errorMsg = 'Upload rejected ("' . $origName . '"): ' . ($writeRes['message'] ?? 'password-protected e-books are not accepted right now.');
                                } else {
                                    $ins = $pdo->prepare("
                                        INSERT INTO ebooks
                                            (subject_id, book_code, librarian_id, title, author, publisher, year_published_edition, language, isbn, tags, description, file_path, cover_image, status)
                                        VALUES
                                            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
                                    ");
                                    $ins->execute([
                                        (int) $subjectRow['subject_id'],
                                        $bookCode,
                                        $librarianId,
                                        $finalTitle,
                                        $finalAuthor !== '' ? $finalAuthor : null,
                                        $finalPublisher !== '' ? $finalPublisher : null,
                                        $finalYearEd !== '' ? $finalYearEd : null,
                                        $finalLanguage !== '' ? $finalLanguage : null,
                                        $finalIsbn !== '' ? $finalIsbn : null,
                                        $finalTags !== '' ? $finalTags : null,
                                        $finalDesc !== '' ? $finalDesc : null,
                                        $fullNasFilePath,
                                        $finalCover
                                    ]);
                                    $pdo->commit();

                                    if (empty($writeRes['ok'])) {
                                        setFlashToast(
                                            'warning',
                                            'Added "' . $finalTitle . '" [' . $bookCode . '] to catalog database, but embedded file metadata could not be updated: ' . ($writeRes['message'] ?? 'Unknown write error.')
                                        );
                                    } else {
                                        $successMsg = 'Added "' . $finalTitle . '" [' . $bookCode . '] (' . $finalSubject . ') to NAS storage as ' . $targetFileName . '.';
                                    }
                                }
                            }
                        } catch (Throwable $e) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            if ($fullNasFilePath !== '' && is_file($fullNasFilePath)) {
                                @unlink($fullNasFilePath);
                            }
                            foreach ([$coverPath, $renderedCoverPath] as $cleanupRel) {
                                if ($cleanupRel !== null && is_file(__DIR__ . '/../' . $cleanupRel)) {
                                    @unlink(__DIR__ . '/../' . $cleanupRel);
                                }
                            }
                            $errorMsg = 'Upload failed: ' . $e->getMessage();
                        }
                    }
                }
            }
        }
    }

    // 2. Edit E-Book Metadata (syncs both Database and NAS file)
    elseif ($action === 'edit_ebook') {
        $ebookId     = (int) ($_POST['ebook_id'] ?? 0);
        $title       = mb_substr(trim($_POST['title'] ?? ''), 0, 255);
        $subjectId   = (int) ($_POST['subject_id'] ?? 0);
        $author      = mb_substr(trim($_POST['author'] ?? ''), 0, 255);
        $publisher   = mb_substr(trim($_POST['publisher'] ?? ''), 0, 255);
        $yearEd      = mb_substr(trim($_POST['year_published_edition'] ?? ''), 0, 100);
        $language    = mb_substr(trim($_POST['language'] ?? ''), 0, 50);
        $isbn        = mb_substr(trim($_POST['isbn'] ?? ''), 0, 50);
        $tags        = normalizeBookTagsString((string) ($_POST['tags'] ?? ''), 500);
        $description = trim($_POST['description'] ?? '');

        $subjectRow = null;
        if ($subjectId > 0) {
            $sLookup = $pdo->prepare("SELECT subject_id, subject_name, subject_code, campus FROM subjects WHERE subject_id = ? LIMIT 1");
            $sLookup->execute([$subjectId]);
            $subjectRow = $sLookup->fetch() ?: null;
        }

        if ($ebookId <= 0 || $title === '' || !$subjectRow) {
            $errorMsg = 'Title of Book/Reference and an established Subject are required.';
        } else {
            $subject = (string) $subjectRow['subject_name'];
            $campus  = (string) $subjectRow['campus'];
            $bookStmt = $pdo->prepare("
                SELECT *
                FROM ebooks
                WHERE ebook_id = ?
                LIMIT 1
            ");
            $bookStmt->execute([$ebookId]);
            $existingBook = $bookStmt->fetch();

            if (!$existingBook) {
                $errorMsg = 'E-Book record not found.';
            } else {
                $physPath   = resolveEbookPhysicalPath($existingBook['file_path']);
                $fileOnDisk = is_file($physPath);

                $confirmDuplicate = ($_POST['confirm_duplicate'] ?? '0') === '1';
                $dups = $confirmDuplicate ? [] : findPotentialDuplicateEbooks($pdo, $title, $author, $isbn, '', $ebookId);

                if ($fileOnDisk && isEbookFileLocked($physPath)) {
                    $errorMsg = 'Cannot modify "' . $existingBook['title'] . '": password-protected e-books are not accepted right now.';
                } elseif (!empty($dups)) {
                    $errorMsg = formatDuplicateCatalogMessage($dups, 'Confirm save if keeping duplicate metadata is intentional.');
                } else {
                    $newCover = handleCoverUpload($_FILES['cover_image'] ?? [], $errorMsg);
                    if ($errorMsg === '') {
                        if ($fileOnDisk) {
                            $newCoverAbs = ($newCover !== null) ? (__DIR__ . '/../' . $newCover) : null;
                            $writeRes = writeEbookMetadata($physPath, [
                                'title'                  => $title,
                                'subject'                => $subject,
                                'campus'                 => $campus,
                                'author'                 => $author,
                                'publisher'              => $publisher,
                                'year_published_edition' => $yearEd,
                                'language'               => $language,
                                'isbn'                   => $isbn,
                                'tags'                   => $tags,
                                'description'            => $description,
                            ], $newCoverAbs);

                            if (!empty($writeRes['locked'])) {
                                $errorMsg = $writeRes['message'];
                            } elseif (empty($writeRes['ok'])) {
                                $errorMsg = $writeRes['message'];
                            }
                        }

                        if ($errorMsg === '') {
                            $subjectChanged = ((int) $existingBook['subject_id'] !== (int) $subjectRow['subject_id']);
                            $newBookCode    = (string) ($existingBook['book_code'] ?? '');
                            $newFilePath    = (string) $existingBook['file_path'];

                            try {
                                $pdo->beginTransaction();
                                if ($subjectChanged || $newBookCode === '') {
                                    $newBookCode = allocateNextSubjectBookCode($pdo, (int) $subjectRow['subject_id']);
                                    if ($fileOnDisk) {
                                        $oldBase = pathinfo($physPath, PATHINFO_FILENAME);
                                        $wasCodedOrWeb = ($existingBook['book_code'] === '' || strcasecmp($oldBase, (string) $existingBook['book_code']) === 0);
                                        if ($wasCodedOrWeb) {
                                            $newFilePath = renameNasEbookFileToCode($physPath, $newBookCode);
                                        }
                                    }
                                }

                                $coverSql = $newCover !== null ? ', cover_image = ?' : '';
                                $upd = $pdo->prepare("
                                    UPDATE ebooks
                                    SET subject_id = ?, book_code = ?, file_path = ?, title = ?, author = ?, publisher = ?, year_published_edition = ?, language = ?, isbn = ?, tags = ?, description = ?{$coverSql}
                                    WHERE ebook_id = ?
                                ");
                                $updParams = [
                                    (int) $subjectRow['subject_id'],
                                    $newBookCode,
                                    $newFilePath,
                                    $title,
                                    $author !== '' ? $author : null,
                                    $publisher !== '' ? $publisher : null,
                                    $yearEd !== '' ? $yearEd : null,
                                    $language !== '' ? $language : null,
                                    $isbn !== '' ? $isbn : null,
                                    $tags !== '' ? $tags : null,
                                    $description !== '' ? $description : null,
                                ];
                                if ($newCover !== null) {
                                    $updParams[] = $newCover;
                                }
                                $updParams[] = $ebookId;
                                $upd->execute($updParams);
                                $pdo->commit();
                                $successMsg = $fileOnDisk
                                    ? ('Updated "' . $title . '" [' . $newBookCode . '] in database and NAS file.')
                                    : ('Updated database metadata for "' . $title . '" [' . $newBookCode . '] (physical NAS file currently offline/missing).');
                            } catch (Throwable $e) {
                                if ($pdo->inTransaction()) {
                                    $pdo->rollBack();
                                }
                                $errorMsg = 'Failed saving e-book changes: ' . $e->getMessage();
                            }
                        }
                    }
                }
            }
        }
    }

    // 3. Quick Toggle Active / Archived Status
    elseif ($action === 'toggle_status') {
        $ebookId   = (int) ($_POST['ebook_id'] ?? 0);
        $newStatus = ($_POST['new_status'] ?? 'active') === 'archived' ? 'archived' : 'active';
        if ($ebookId > 0) {
            $upd = $pdo->prepare("UPDATE ebooks SET status = ? WHERE ebook_id = ?");
            $upd->execute([$newStatus, $ebookId]);
            $successMsg = 'E-book status updated to ' . ucfirst($newStatus) . '.';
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

// Fetch distinct Subjects, established Subject rows & Campuses for Filters & Modals
$subjects            = getDistinctBookSubjects($pdo);
$establishedSubjects = getAllEstablishedSubjects($pdo);
$campuses            = getJhcscCampuses();

// Filter Parameters (used for initial state; live-search.js filters client-side in real time)
$searchQuery   = trim($_GET['q'] ?? '');
$filterSubject = trim($_GET['subject'] ?? ($_GET['cat'] ?? ''));
$filterCampus  = trim($_GET['campus'] ?? '');
$filterFormat  = strtolower(trim($_GET['format'] ?? ''));

$stmtEbooks = $pdo->query("
    SELECT e.*,
           s.subject_name AS subject,
           s.subject_code,
           s.campus,
           l.first_name AS lib_first,
           l.last_name AS lib_last
    FROM ebooks e
    INNER JOIN subjects s ON s.subject_id = e.subject_id
    INNER JOIN librarians l ON l.librarian_id = e.librarian_id
    ORDER BY e.ebook_id DESC
");
$ebooks = $stmtEbooks->fetchAll();

$ebooksActiveCount = 0;
$ebooksArchivedCount = 0;
foreach ($ebooks as $b) {
    if ($b['status'] === 'active') {
        $ebooksActiveCount++;
    } else {
        $ebooksArchivedCount++;
    }
}
$currentTab = ($_GET['tab'] ?? 'active') === 'archived' ? 'archived' : 'active';
$initPage = max(1, (int) ($_GET['page'] ?? 1));
$initialTableState = prepareInitialBookTableState(
    $ebooks,
    $currentTab,
    $filterSubject,
    $filterFormat,
    $searchQuery,
    $initPage,
    10,
    $filterCampus
);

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
        <div class="tab-nav">
            <button type="button" class="tab-nav-btn <?= $currentTab === 'active' ? 'active' : '' ?>" data-status-tab="active">
                Active E-Books <span class="tab-pill-count"><?= $ebooksActiveCount ?></span>
            </button>
            <button type="button" class="tab-nav-btn tab-archived <?= $currentTab === 'archived' ? 'active' : '' ?>" data-status-tab="archived">
                Archived <span class="tab-pill-count"><?= $ebooksArchivedCount ?></span>
            </button>
        </div>

        <!-- Live Search & Filter Bar (Status dropdown replaced by tabs) -->
        <form method="GET" action="ebooks.php" class="filter-bar ebooks-filter-bar" data-live-filter-form="#ebooks-tbody" data-page-size="10">
            <input type="hidden" name="status" value="<?= htmlspecialchars($currentTab) ?>">
            <input
                type="text"
                name="q"
                placeholder="Search by title, code, subject, tags, campus, author, publisher, year/edition, ISBN, or filename..."
                value="<?= htmlspecialchars($searchQuery) ?>"
                autocomplete="off"
            >

            <select name="subject">
                <option value="">All Subjects</option>
                <?php foreach ($subjects as $subjOpt): ?>
                    <option value="<?= htmlspecialchars($subjOpt) ?>" <?= strcasecmp($filterSubject, $subjOpt) === 0 ? 'selected' : '' ?>>
                        <?= htmlspecialchars($subjOpt) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="campus">
                <option value="">All Campuses</option>
                <?php foreach ($campuses as $campOpt): ?>
                    <option value="<?= htmlspecialchars($campOpt) ?>" <?= strcasecmp($filterCampus, $campOpt) === 0 ? 'selected' : '' ?>>
                        <?= htmlspecialchars($campOpt) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="format">
                <option value="">All Formats</option>
                <option value="pdf" <?= $filterFormat === 'pdf' ? 'selected' : '' ?>>PDF Only</option>
                <option value="epub" <?= $filterFormat === 'epub' ? 'selected' : '' ?>>EPUB Only</option>
            </select>
        </form>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem; gap: 0.75rem; flex-wrap: wrap;">
            <div style="font-size: 0.82rem; color: var(--text-muted);">
                Showing <strong data-search-count><?= htmlspecialchars($initialTableState['count_text']) ?></strong> e-book(s) in catalog
            </div>
            <div data-active-tab-action style="<?= $currentTab === 'archived' ? 'display: none;' : '' ?>">
                <button type="button" class="btn btn-green" onclick="document.getElementById('uploadModal').classList.add('open')">
                    + Add New E-book
                </button>
            </div>
        </div>

        <?php if (empty($ebooks)): ?>
            <div style="padding: 2.5rem 1rem; text-align: center; color: var(--text-muted);">
                No e-books found. Click <strong>+ Add New E-book</strong> above to add one.
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table ebooks-catalog-table">
                    <thead>
                        <tr>
                            <th class="col-title">Title of Book/Reference &amp; Metadata</th>
                            <th class="col-code">Book Code</th>
                            <th class="col-subject">Subject</th>
                            <th class="col-campus">Campus</th>
                            <th class="col-format">Format &amp; NAS Status</th>
                            <th class="col-status">Status</th>
                            <th class="col-actions" style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="ebooks-tbody">
                        <tr data-search-empty style="<?= $initialTableState['show_empty'] ? '' : 'display: none;' ?>">
                            <td colspan="7" style="padding: 2.75rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                                <span data-empty-msg data-item-type="e-books"><?= htmlspecialchars($initialTableState['empty_message']) ?></span>
                            </td>
                        </tr>
                        <?php foreach ($ebooks as $book): ?>
                            <?php
                            $isInitiallyVisible = isset($initialTableState['visible_ids'][(int) $book['ebook_id']]);
                            $toggleReturnUrl = 'ebooks.php?tab=' . ($book['status'] === 'active' ? 'active' : 'archived')
                                . ($filterSubject !== '' ? '&subject=' . urlencode($filterSubject) : '')
                                . ($filterCampus !== '' ? '&campus=' . urlencode($filterCampus) : '');
                            renderLibrarianBookTableRow($book, $toggleReturnUrl, $isInitiallyVisible, true);
                            ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="pagination-bar" data-pagination style="display: none;"></div>
        <?php endif; ?>
    </div>
</main>

<?php renderUploadEbookModal('uploadModal', $establishedSubjects); ?>
<?php renderViewEbookModal(); ?>
<?php renderEditEbookModal($establishedSubjects); ?>
</body>
</html>
