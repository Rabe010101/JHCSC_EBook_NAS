<?php
/**
 * includes/nas_helper.php — Flat NAS Storage & Subject Metadata Synchronization Helper
 *
 * All .pdf and .epub e-books reside in the unified `NAS_STORAGE_PATH` directory.
 * Subject classification is stored inside each book's embedded metadata and `ebooks.subject`.
 */
require_once __DIR__ . '/metadata_helper.php';
require_once __DIR__ . '/campus_courses.php';

/**
 * Convert a raw filename (e.g. "Fundamentals_of_Nursing_10th_Ed.pdf") into a clean book title.
 */
function cleanBookTitleFromFilename(string $filename): string {
    $name = pathinfo($filename, PATHINFO_FILENAME);
    $name = str_replace(['_', '--'], ' ', $name);
    $name = preg_replace('/\s+/', ' ', trim($name));
    return $name !== '' ? mb_substr($name, 0, 250) : 'Untitled E-Book';
}

/**
 * Count .pdf and .epub files inside an absolute directory path.
 */
function countEbookFilesInDir(string $absDir): array {
    $counts = ['pdf' => 0, 'epub' => 0, 'total' => 0];
    if (!is_dir($absDir)) {
        return $counts;
    }

    $items = @scandir($absDir);
    if ($items === false) {
        return $counts;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $fullPath = $absDir . '/' . $item;
        if (is_file($fullPath)) {
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if ($ext === 'pdf') {
                $counts['pdf']++;
                $counts['total']++;
            } elseif ($ext === 'epub') {
                $counts['epub']++;
                $counts['total']++;
            }
        }
    }
    return $counts;
}

/**
 * Resolve the physical path to an e-book file on disk or network NAS.
 * Prioritizes active `NAS_STORAGE_PATH` directly so stale drive/UNC paths from
 * another machine never trigger slow SMB lookups.
 */
function resolveEbookPhysicalPath(string $filePath): string {
    $filePath = str_replace('\\', '/', trim($filePath));

    if (defined('NAS_STORAGE_PATH')) {
        $base     = rtrim(str_replace('\\', '/', NAS_STORAGE_PATH), '/');
        $filename = basename($filePath);

        if ($filename !== '' && $filename !== '.' && $filename !== '..') {
            $candidateFlat = $base . '/' . $filename;
            if (is_file($candidateFlat)) {
                return $candidateFlat;
            }
        }

        // Preserve any relative subpath if a file currently lives in a subfolder on NAS
        $parentDir = basename(dirname($filePath));
        if ($parentDir !== '' && $parentDir !== '.' && $parentDir !== '/' && $parentDir !== basename($base)) {
            $candidateSub = $base . '/' . $parentDir . '/' . $filename;
            if (is_file($candidateSub)) {
                return $candidateSub;
            }
        }

        if ($filePath !== '' && (stripos($filePath, $base) === 0 || strpos($filePath, '//') !== 0)) {
            if (is_file($filePath)) {
                return $filePath;
            }
        }

        return $base . '/' . $filename;
    }

    if ($filePath !== '' && strpos($filePath, '//') !== 0 && is_file($filePath)) {
        return $filePath;
    }

    return $filePath;
}

/**
 * Sanitize a manual or generated Subject Code Prefix (uppercase letters/digits/hyphens/underscores, max 20 chars).
 */
function sanitizeSubjectCode(string $code): string {
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($code)));
    return substr($clean, 0, 20);
}

/**
 * Generate a clean default Subject Code Prefix suggestion from a Subject Name (e.g. "Information Technology" -> "IT", "Nursing" -> "NURS").
 */
function suggestSubjectCodeFromName(string $subjectName): string {
    $stopWords = ['of', 'and', 'the', 'in', 'for', 'to', 'on', 'with', 'a', 'an'];
    $words = preg_split('/[^A-Za-z0-9]+/', trim($subjectName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $sigWords = [];
    foreach ($words as $w) {
        if (!in_array(strtolower($w), $stopWords, true)) {
            $sigWords[] = strtoupper($w);
        }
    }
    if (empty($sigWords)) {
        $sigWords = array_map('strtoupper', $words);
    }
    if (empty($sigWords)) {
        return 'GEN';
    }
    if (count($sigWords) === 1) {
        return substr($sigWords[0], 0, 4);
    }
    $initials = '';
    foreach ($sigWords as $sw) {
        $initials .= substr($sw, 0, 1);
    }
    if (strlen($initials) < 2) {
        $initials = substr($sigWords[0], 0, 4);
    }
    return substr($initials, 0, 12);
}

/**
 * Return all established subjects from `subjects` grouped cleanly by official JHCSC campus order.
 */
function getAllEstablishedSubjects(PDO $pdo): array {
    $rows = $pdo->query("
        SELECT subject_id, subject_name, subject_code, campus, created_at
        FROM subjects
        ORDER BY FIELD(campus, 'Main Campus', 'Pagadian Campus', 'Dumingag Campus', 'Canuto MS Enerio Campus'),
                 campus ASC,
                 subject_name ASC
    ")->fetchAll();
    return is_array($rows) ? $rows : [];
}

/**
 * Resolve an existing `subjects` row by (subject_name, campus) or create it for raw NAS auto-discovery imports.
 */
function findOrCreateSubjectRecord(PDO $pdo, string $subjectName, string $campus): int {
    $cleanSubj = mb_substr(trim(preg_replace('/\s+/', ' ', $subjectName)), 0, 100);
    if ($cleanSubj === '') {
        $cleanSubj = 'General';
    }
    $cleanCamp = normalizeJhcscBookCampus($campus);
    if ($cleanCamp === '') {
        $cleanCamp = trim($campus) !== '' ? mb_substr(trim($campus), 0, 100) : 'Main Campus';
    }

    $find = $pdo->prepare("
        SELECT subject_id
        FROM subjects
        WHERE LOWER(TRIM(subject_name)) = LOWER(?) AND LOWER(TRIM(campus)) = LOWER(?)
        LIMIT 1
    ");
    $find->execute([$cleanSubj, $cleanCamp]);
    $existingId = (int) ($find->fetchColumn() ?: 0);
    if ($existingId > 0) {
        return $existingId;
    }

    $baseCode = suggestSubjectCodeFromName($cleanSubj);
    if ($baseCode === '') {
        $baseCode = 'SUBJ';
    }
    $chkCode = $pdo->prepare("
        SELECT COUNT(*)
        FROM subjects
        WHERE LOWER(TRIM(subject_code)) = LOWER(?) AND LOWER(TRIM(campus)) = LOWER(?)
    ");
    $candCode = $baseCode;
    $suffix = 2;
    while (true) {
        $chkCode->execute([$candCode, $cleanCamp]);
        if ((int) $chkCode->fetchColumn() === 0) {
            break;
        }
        $candCode = substr($baseCode, 0, 16) . $suffix;
        $suffix++;
    }

    $ins = $pdo->prepare("
        INSERT INTO subjects (subject_name, subject_code, campus, next_seq)
        VALUES (?, ?, ?, 1)
    ");
    $ins->execute([$cleanSubj, $candCode, $cleanCamp]);
    return (int) $pdo->lastInsertId();
}

/**
 * Format a standardized JHCSC e-book code: `[CAMPUS]-[SUBJECT_CODE]-[SEQ]` (e.g. `MAIN-NURS-0001`).
 */
function formatEbookCode(string $campus, string $subjectCode, int $seq): string {
    $campShort = getJhcscCampusShortCode($campus);
    $cleanSubj = sanitizeSubjectCode($subjectCode);
    if ($cleanSubj === '') {
        $cleanSubj = 'SUBJ';
    }
    $seqNum = max(1, $seq);
    return $campShort . '-' . $cleanSubj . '-' . str_pad((string) $seqNum, 4, '0', STR_PAD_LEFT);
}

/**
 * Extract the numeric trailing sequence from an existing e-book code (e.g. `MAIN-NURS-0004` -> `4`).
 */
function parseEbookCodeSequence(string $bookCode): int {
    if (preg_match('/-(\d+)$/', trim($bookCode), $m)) {
        return max(1, (int) $m[1]);
    }
    return 0;
}

/**
 * Reserve and advance `subjects.next_seq` atomically to produce the next collision-free book code.
 * Should be called inside a database transaction (`$pdo->inTransaction()`), falling back cleanly if not.
 */
function allocateNextSubjectBookCode(PDO $pdo, int $subjectId): string {
    $lockSuffix = $pdo->inTransaction() ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare("
        SELECT subject_code, campus, next_seq
        FROM subjects
        WHERE subject_id = ?
        LIMIT 1" . $lockSuffix
    );
    $stmt->execute([$subjectId]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('Selected subject does not exist.');
    }

    $seq = max(1, (int) ($row['next_seq'] ?? 1));
    $chk = $pdo->prepare("SELECT COUNT(*) FROM ebooks WHERE book_code = ?");
    while (true) {
        $candidate = formatEbookCode((string) $row['campus'], (string) $row['subject_code'], $seq);
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            break;
        }
        $seq++;
    }

    $upd = $pdo->prepare("UPDATE subjects SET next_seq = ? WHERE subject_id = ?");
    $upd->execute([$seq + 1, $subjectId]);

    return $candidate;
}

/**
 * Rename an existing physical NAS e-book file (`NAS_STORAGE_PATH`) to `<newBookCode>.<ext>`.
 * Returns the updated normalized file path (or the current path if the file could not be renamed).
 */
function renameNasEbookFileToCode(string $currentAbsPath, string $newBookCode): string {
    $cleanCur = str_replace('\\', '/', trim($currentAbsPath));
    $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', strtoupper(trim($newBookCode)));
    if ($cleanCur === '' || $safeCode === '' || !is_file($cleanCur)) {
        return $cleanCur;
    }

    $ext = strtolower((string) pathinfo($cleanCur, PATHINFO_EXTENSION));
    if ($ext === '') {
        return $cleanCur;
    }

    $dir = rtrim((string) pathinfo($cleanCur, PATHINFO_DIRNAME), '/\\');
    if ($dir === '' || $dir === '.') {
        $dir = rtrim(str_replace('\\', '/', NAS_STORAGE_PATH), '/');
    }

    $target = $dir . '/' . $safeCode . '.' . $ext;
    if (strcasecmp($cleanCur, $target) === 0) {
        return $cleanCur;
    }
    if (file_exists($target)) {
        $target = $dir . '/' . $safeCode . '_' . time() . '.' . $ext;
    }

    return @rename($cleanCur, $target) ? $target : $cleanCur;
}

/**
 * Scan `NAS_STORAGE_PATH` (flat root and any placed files) for unregistered `.pdf` and `.epub` files
 * and register them into `ebooks`, skipping password-protected/encrypted files cleanly.
 */
function autoDiscoverNasBooks(PDO $pdo, int $librarianId = 1): void {
    if (!defined('NAS_STORAGE_PATH')) {
        return;
    }
    $base = rtrim(str_replace('\\', '/', NAS_STORAGE_PATH), '/');
    if (!is_dir($base)) {
        return;
    }

    $libCheck = $pdo->prepare("SELECT librarian_id FROM librarians WHERE librarian_id = ? LIMIT 1");
    $libCheck->execute([$librarianId]);
    if (!$libCheck->fetchColumn()) {
        $librarianId = (int) ($pdo->query("SELECT librarian_id FROM librarians ORDER BY librarian_id ASC LIMIT 1")->fetchColumn() ?: 1);
    }

    $existingByPath     = [];
    $existingByFilename = [];
    foreach ($pdo->query("SELECT ebook_id, file_path FROM ebooks")->fetchAll() as $b) {
        $cleanP = str_replace('\\', '/', trim((string) $b['file_path']));
        $lowP   = strtolower($cleanP);
        $lowFn  = strtolower(basename($cleanP));
        $existingByPath[$lowP] = (int) $b['ebook_id'];
        $existingByFilename[$lowFn] = [
            'ebook_id'  => (int) $b['ebook_id'],
            'file_path' => $cleanP,
        ];
    }

    $diskFiles = [];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }
            $ext = strtolower($fileInfo->getExtension());
            if ($ext !== 'pdf' && $ext !== 'epub') {
                continue;
            }
            $diskFiles[] = str_replace('\\', '/', $fileInfo->getPathname());
        }
    } catch (Throwable $e) {
        return;
    }

    if (empty($diskFiles)) {
        return;
    }

    $insBook = $pdo->prepare("
        INSERT INTO ebooks (
            subject_id, book_code, librarian_id, title, author, publisher,
            year_published_edition, language, isbn, tags, description,
            file_path, cover_image, status
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
    ");
    $updBookPath      = $pdo->prepare("UPDATE ebooks SET file_path = ? WHERE ebook_id = ?");
    $quarantinedFiles = [];

    foreach ($diskFiles as $fullPath) {
        $lookup = strtolower($fullPath);
        $fnKey  = strtolower(basename($fullPath));

        if (isset($existingByPath[$lookup])) {
            continue;
        }
        if (isset($existingByFilename[$fnKey])) {
            $existingItem = $existingByFilename[$fnKey];
            if ($existingItem['file_path'] !== $fullPath) {
                $updBookPath->execute([$fullPath, $existingItem['ebook_id']]);
                $existingByFilename[$fnKey]['file_path'] = $fullPath;
                $existingByPath[$lookup] = $existingItem['ebook_id'];
            }
            continue;
        }

        if (isEbookFileLocked($fullPath)) {
            $quarantinedFiles[] = basename($fullPath);
            continue;
        }

        $meta    = readEbookMetadata($fullPath, true, md5($fnKey));
        $title   = !empty($meta['title']) ? $meta['title'] : cleanBookTitleFromFilename(basename($fullPath));
        $subject = trim((string) ($meta['subject'] ?? ''));
        if ($subject === '') {
            $subject = 'General';
        }
        $campus = normalizeJhcscBookCampus((string) ($meta['campus'] ?? ''));
        if ($campus === '') {
            $rawCampus = trim((string) ($meta['campus'] ?? ''));
            $campus = $rawCampus !== '' ? mb_substr($rawCampus, 0, 100) : 'Main Campus';
        }
        $subjectId = findOrCreateSubjectRecord($pdo, $subject, $campus);
        $bookCode  = allocateNextSubjectBookCode($pdo, $subjectId);

        $cleanTags = normalizeBookTagsString((string) ($meta['tags'] ?? ''));

        $insBook->execute([
            $subjectId,
            $bookCode,
            $librarianId,
            mb_substr($title, 0, 255),
            $meta['author'],
            $meta['publisher'],
            $meta['year_published_edition'],
            $meta['language'],
            $meta['isbn'],
            $cleanTags !== '' ? $cleanTags : null,
            $meta['description'],
            $fullPath,
            $meta['cover_image'],
        ]);

        $newBookId = (int) $pdo->lastInsertId();
        $existingByPath[$lookup] = $newBookId;
        $existingByFilename[$fnKey] = [
            'ebook_id'  => $newBookId,
            'file_path' => $fullPath,
        ];
    }

    if (
        !empty($quarantinedFiles) &&
        ($_SESSION['role'] ?? '') === 'librarian' &&
        function_exists('setFlashToast') &&
        empty($_SESSION['flash_toasts'])
    ) {
        $preview = implode(', ', array_slice($quarantinedFiles, 0, 3));
        if (count($quarantinedFiles) > 3) {
            $preview .= ' (+' . (count($quarantinedFiles) - 3) . ' more)';
        }
        setFlashToast(
            'warning',
            'Skipped (' . $preview . '): password-protected e-books are not accepted right now.'
        );
    }
}

/**
 * Build standardized metadata preview payload for an uploaded or on-disk .pdf/.epub file.
 */
function buildEbookMetadataPreviewPayload(string $filePath, string $origFilename = '', bool $includeCoverPreview = false): array {
    $nameForMeta   = $origFilename !== '' ? $origFilename : basename($filePath);
    $extOverride   = strtolower(pathinfo($nameForMeta, PATHINFO_EXTENSION));
    $fallbackTitle = cleanBookTitleFromFilename($nameForMeta);
    $locked        = isEbookFileLocked($filePath, $extOverride);
    if ($locked) {
        return [
            'ok'             => true,
            'locked'         => true,
            'fallback_title' => $fallbackTitle,
            'fields_found'   => 0,
            'metadata'       => [],
            'cover_preview'  => null,
            'message'        => 'This e-book requires a password and is not accepted right now.',
        ];
    }

    $meta   = readEbookMetadata($filePath, false, '', $extOverride, $includeCoverPreview);
    $normCampus = normalizeJhcscBookCampus((string) ($meta['campus'] ?? ''));
    $fields = [
        'title'                  => (string) ($meta['title'] ?? ''),
        'subject'                => (string) ($meta['subject'] ?? ''),
        'campus'                 => $normCampus !== '' ? $normCampus : trim((string) ($meta['campus'] ?? '')),
        'author'                 => (string) ($meta['author'] ?? ''),
        'publisher'              => (string) ($meta['publisher'] ?? ''),
        'year_published_edition' => (string) ($meta['year_published_edition'] ?? ''),
        'language'               => (string) ($meta['language'] ?? ''),
        'isbn'                   => (string) ($meta['isbn'] ?? ''),
        'tags'                   => normalizeBookTagsString((string) ($meta['tags'] ?? '')),
        'description'            => (string) ($meta['description'] ?? ''),
    ];
    $fieldsFound = count(array_filter($fields, static function ($v) {
        return $v !== '';
    }));

    return [
        'ok'             => true,
        'locked'         => false,
        'fallback_title' => $fallbackTitle,
        'fields_found'   => $fieldsFound,
        'metadata'       => $fields,
        'cover_preview'  => $meta['cover_preview'] ?? null,
        'message'        => $fieldsFound > 0
            ? ("Automatically read {$fieldsFound} metadata field(s) from the file.")
            : 'No embedded metadata tags found in this file; Title pre-filled from filename.',
    ];
}

/**
 * Re-scan existing NAS files to extract missing/updated PDF & EPUB metadata and covers into `ebooks`.
 */
function syncMetadataFromNasFiles(PDO $pdo, int $librarianId = 1, bool $overwriteExisting = false): array {
    autoDiscoverNasBooks($pdo, $librarianId);

    $books = $pdo->query("
        SELECT e.*,
               s.subject_name AS subject,
               s.campus
        FROM ebooks e
        INNER JOIN subjects s ON s.subject_id = e.subject_id
    ")->fetchAll();
    $stats = [
        'scanned'           => 0,
        'updated'           => 0,
        'covers_extracted'  => 0,
        'quarantined'       => 0,
        'quarantined_files' => [],
    ];

    $updStmt = $pdo->prepare("
        UPDATE ebooks
        SET subject_id = ?, title = ?, author = ?, publisher = ?, year_published_edition = ?,
            language = ?, isbn = ?, tags = ?, description = ?, cover_image = ?
        WHERE ebook_id = ?
    ");

    foreach ($books as $row) {
        $physPath = resolveEbookPhysicalPath((string) $row['file_path']);
        if (!is_file($physPath)) {
            continue;
        }
        $stats['scanned']++;
        $ebookId = (int) $row['ebook_id'];

        if (isEbookFileLocked($physPath)) {
            $stats['quarantined']++;
            $stats['quarantined_files'][] = basename($physPath);
            continue;
        }

        $needCover = empty($row['cover_image']) || !is_file(__DIR__ . '/../' . $row['cover_image']);
        $coverKey  = md5(strtolower(basename($physPath)));
        $meta      = readEbookMetadata($physPath, $needCover, $coverKey);

        $curTitle = (string) ($row['title'] ?? '');
        $fnTitle  = cleanBookTitleFromFilename(basename($physPath));
        $newTitle = $curTitle;
        if (!empty($meta['title']) && ($overwriteExisting || trim($curTitle) === '' || strcasecmp(trim($curTitle), $fnTitle) === 0)) {
            $newTitle = mb_substr($meta['title'], 0, 255);
        }

        $curSubject = trim((string) ($row['subject'] ?? ''));
        $newSubject = $curSubject !== '' ? $curSubject : 'General';
        if (!empty($meta['subject']) && ($overwriteExisting || $curSubject === '' || strcasecmp($curSubject, 'General') === 0)) {
            $newSubject = mb_substr(trim((string) $meta['subject']), 0, 255);
        }

        $curCampus = trim((string) ($row['campus'] ?? ''));
        $newCampus = $curCampus !== '' ? $curCampus : 'Main Campus';
        $metaCampus = normalizeJhcscBookCampus((string) ($meta['campus'] ?? ''));
        if ($metaCampus !== '' && ($overwriteExisting || $curCampus === '')) {
            $newCampus = $metaCampus;
        } elseif (!empty($meta['campus']) && ($overwriteExisting || $curCampus === '')) {
            $newCampus = mb_substr(trim((string) $meta['campus']), 0, 100);
        }

        $curAuthor = trim((string) ($row['author'] ?? ''));
        $dedupCur  = dedupeRepeatedBookString($curAuthor);
        $newAuthor = $dedupCur !== '' ? $dedupCur : null;
        if (!empty($meta['author'])) {
            $isExpandedCoAuthor = (
                $curAuthor !== '' &&
                strlen($meta['author']) > strlen($curAuthor) &&
                stripos($meta['author'], $curAuthor) !== false &&
                (strpos($meta['author'], ',') !== false || strpos($meta['author'], ';') !== false)
            );
            if ($overwriteExisting || $curAuthor === '' || $isExpandedCoAuthor) {
                $newAuthor = $meta['author'];
            }
        }

        $mergeField = static function (string $key) use ($row, $meta, $overwriteExisting): ?string {
            $cur = trim((string) ($row[$key] ?? ''));
            if (!empty($meta[$key]) && ($overwriteExisting || $cur === '')) {
                return $meta[$key];
            }
            return $cur !== '' ? $cur : null;
        };

        $newPub   = $mergeField('publisher');
        $newYr    = $mergeField('year_published_edition');
        $newLang  = $mergeField('language');
        $newIsbn  = $mergeField('isbn');
        $rawTags  = $mergeField('tags');
        $newTags  = ($rawTags !== null && $rawTags !== '') ? (normalizeBookTagsString($rawTags) ?: null) : null;
        $newDesc  = $mergeField('description');
        $newCover = $row['cover_image'] ?: null;

        if ($needCover && !empty($meta['cover_image'])) {
            $newCover = $meta['cover_image'];
            $stats['covers_extracted']++;
        }

        $changed = (
            $newTitle !== $curTitle ||
            $newSubject !== ($row['subject'] ?? '') ||
            $newCampus !== ($row['campus'] ?? '') ||
            $newAuthor !== ($row['author'] ?? null) ||
            $newPub !== ($row['publisher'] ?? null) ||
            $newYr !== ($row['year_published_edition'] ?? null) ||
            $newLang !== ($row['language'] ?? null) ||
            $newIsbn !== ($row['isbn'] ?? null) ||
            $newTags !== ($row['tags'] ?? null) ||
            $newDesc !== ($row['description'] ?? null) ||
            $newCover !== ($row['cover_image'] ?: null)
        );

        if ($changed) {
            $newSubjectId = ($newSubject !== ($row['subject'] ?? '') || $newCampus !== ($row['campus'] ?? ''))
                ? findOrCreateSubjectRecord($pdo, $newSubject, $newCampus)
                : (int) $row['subject_id'];
            $updStmt->execute([
                $newSubjectId,
                $newTitle,
                $newAuthor,
                $newPub,
                $newYr,
                $newLang,
                $newIsbn,
                $newTags,
                $newDesc,
                $newCover,
                $ebookId,
            ]);
            $stats['updated']++;
        }
    }

    return $stats;
}

/**
 * Return sorted list of distinct Subject names from the `subjects` registry
 * (optionally restricted to subjects with active cataloged e-books).
 */
function getDistinctBookSubjects(PDO $pdo, bool $activeBooksOnly = false): array {
    if ($activeBooksOnly) {
        return $pdo->query("
            SELECT DISTINCT MIN(TRIM(s.subject_name)) AS subject_name
            FROM ebooks e
            INNER JOIN subjects s ON s.subject_id = e.subject_id
            WHERE e.status = 'active' AND TRIM(s.subject_name) != ''
            GROUP BY LOWER(TRIM(s.subject_name))
            ORDER BY subject_name ASC
        ")->fetchAll(PDO::FETCH_COLUMN);
    }

    return $pdo->query("
        SELECT DISTINCT MIN(TRIM(subject_name)) AS subject_name
        FROM subjects
        WHERE TRIM(subject_name) != ''
        GROUP BY LOWER(TRIM(subject_name))
        ORDER BY subject_name ASC
    ")->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Find potential duplicate books already cataloged in `ebooks` by normalized ISBN, Title/Author, or filename.
 */
function findPotentialDuplicateEbooks(PDO $pdo, string $title, string $author = '', string $isbn = '', string $filename = '', int $excludeEbookId = 0): array {
    $normText = static function (string $val): string {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $val)), 'UTF-8');
    };
    $normIsbn = static function (string $val): string {
        $cleaned = normalizeIsbnString($val);
        $raw = $cleaned !== '' ? $cleaned : trim($val);
        return strtoupper(preg_replace('/[^0-9Xx]/', '', $raw));
    };

    $targetTitle  = $normText($title);
    $targetAuthor = $normText($author);
    $targetIsbn   = $normIsbn($isbn);
    $targetFile   = mb_strtolower(trim(basename(str_replace('\\', '/', $filename))), 'UTF-8');

    if ($targetTitle === '' && $targetIsbn === '' && $targetFile === '') {
        return [];
    }

    $rows = $pdo->query("
        SELECT e.ebook_id, e.title, s.subject_name AS subject, s.campus, e.author, e.isbn, e.file_path, e.status
        FROM ebooks e
        INNER JOIN subjects s ON s.subject_id = e.subject_id
        ORDER BY e.ebook_id DESC
    ")->fetchAll();
    $matches = [];

    foreach ($rows as $row) {
        if ($excludeEbookId > 0 && (int) $row['ebook_id'] === $excludeEbookId) {
            continue;
        }
        $rowTitle  = $normText((string) ($row['title'] ?? ''));
        $rowAuthor = $normText((string) ($row['author'] ?? ''));
        $rowIsbn   = $normIsbn((string) ($row['isbn'] ?? ''));
        $rowFile   = mb_strtolower(trim(basename(str_replace('\\', '/', (string) ($row['file_path'] ?? '')))), 'UTF-8');

        $reasons = [];
        if ($targetIsbn !== '' && $rowIsbn !== '' && $targetIsbn === $rowIsbn) {
            $reasons[] = 'Same ISBN';
        }
        if ($targetTitle !== '' && $rowTitle !== '' && $targetTitle === $rowTitle) {
            if ($targetAuthor !== '' && $rowAuthor !== '' && $targetAuthor === $rowAuthor) {
                $reasons[] = 'Same Title & Author';
            } else {
                $reasons[] = 'Same Title';
            }
        }
        if ($targetFile !== '' && $rowFile !== '' && $targetFile === $rowFile) {
            $reasons[] = 'Same Filename';
        }

        if (!empty($reasons)) {
            $matches[] = [
                'ebook_id' => (int) $row['ebook_id'],
                'title'    => (string) $row['title'],
                'subject'  => (string) $row['subject'],
                'author'   => (string) ($row['author'] ?? ''),
                'isbn'     => (string) ($row['isbn'] ?? ''),
                'status'   => (string) $row['status'],
                'reasons'  => implode(', ', $reasons),
            ];
            if (count($matches) >= 5) {
                break;
            }
        }
    }

    return $matches;
}
