<?php
/**
 * includes/nas_helper.php — Pure NAS Book Code + Option 1 Lean Metadata Search Cache Helper
 *
 * Architecture:
 * - Physical e-books on `NAS_STORAGE_PATH` remain the 100% Single Source of Truth (`5` MySQL tables only).
 * - `cache/metadata_index.json` is a disposable, self-healing Read-Through / Write-Through local search index
 *   storing ONLY `subjects` (`code_prefix => name`) and lean 9-field `entries[book_code]`
 *   (`filename`, `status`, `mtime`, `filesize`, `title`, `author`, `year_published_edition`, `isbn`, `tags`).
 * - Book Codes (`[CAMPUS]-[SUBJECT_CODE]-[SEQ]`) handle Campus & Subject identification/filtering.
 * - Non-cached detail fields (`description`, `publisher`, `language`) are read live on demand from the
 *   single clicked NAS file (`getNasBookByCode()`).
 */
require_once __DIR__ . '/metadata_helper.php';
require_once __DIR__ . '/campus_courses.php';

/**
 * Convert a raw filename into a clean fallback book title.
 */
function cleanBookTitleFromFilename(string $filename): string {
    $name = pathinfo($filename, PATHINFO_FILENAME);
    $name = str_replace(['_', '--'], ' ', $name);
    $name = preg_replace('/\s+/', ' ', trim($name));
    return $name !== '' ? mb_substr($name, 0, 250) : 'Untitled E-Book';
}

/**
 * Normalized base path to `NAS_STORAGE_PATH` without trailing slash.
 */
function getNasBasePath(): string {
    if (!defined('NAS_STORAGE_PATH')) {
        return '';
    }
    return rtrim(str_replace('\\', '/', trim((string) NAS_STORAGE_PATH)), '/');
}

/**
 * Absolute path to the disposable Layer-1 local metadata search cache file.
 */
function getNasMetadataCacheFilePath(): string {
    $baseDir = str_replace('\\', '/', dirname(__DIR__)) . '/cache';
    $tmFile  = $baseDir . '/.test_mode.json';
    if (is_file($tmFile)) {
        $tm = json_decode((string) @file_get_contents($tmFile), true);
        if (is_array($tm) && !empty($tm['enabled'])) {
            return $baseDir . '/metadata_index_test.json';
        }
    }
    return $baseDir . '/metadata_index.json';
}

/**
 * Internal request-scoped cache holder so multiple calls in one request validate NAS timestamps once.
 */
function &nasMetadataRequestCacheRef(): ?array {
    static $reqCache = null;
    return $reqCache;
}

/**
 * Clear in-request memoized cache state after a NAS write/rename/status change.
 */
function invalidateNasMetadataCacheMemory(): void {
    $ref = &nasMetadataRequestCacheRef();
    $ref = null;
}

/**
 * Count active .pdf and .epub files inside an absolute directory path.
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
        if ($item === '.' || $item === '..' || $item[0] === '.' || $item === '_archived') {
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
 * Resolve the physical path to an e-book file on disk or network NAS (active root or `_archived`).
 */
function resolveEbookPhysicalPath(string $filePath): string {
    $filePath = str_replace('\\', '/', trim($filePath));
    $base     = getNasBasePath();

    if ($base !== '') {
        $filename = basename($filePath);
        if ($filename !== '' && $filename !== '.' && $filename !== '..') {
            $candidateFlat = $base . '/' . $filename;
            if (is_file($candidateFlat)) {
                return $candidateFlat;
            }
            $candidateArch = $base . '/_archived/' . $filename;
            if (is_file($candidateArch)) {
                return $candidateArch;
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
 * Generate a clean default Subject Code Prefix suggestion from a Subject Name.
 * Recognizes course codes first (e.g. "IT 105 - Database Management" -> "IT105",
 * "EDUC 101 - The Teaching Profession" -> "EDUC101"), falling back to initials.
 */
function suggestSubjectCodeFromName(string $subjectName): string {
    $trimmed = trim(preg_replace('/\s+/', ' ', $subjectName));
    if ($trimmed === '') {
        return 'GEN';
    }
    if (preg_match('/^([A-Za-z]{2,8})\s*[-–]?\s*(\d{2,4}[A-Za-z]?)\b/u', $trimmed, $m)) {
        return sanitizeSubjectCode(strtoupper($m[1] . $m[2]));
    }

    $stopWords = ['of', 'and', 'the', 'in', 'for', 'to', 'on', 'with', 'a', 'an'];
    $words = preg_split('/[^A-Za-z0-9]+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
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
 * Map a Book Code campus prefix (MAIN, PAG, DUM, CMSEC) back to its official JHCSC Campus name.
 */
function campusNameFromShortCode(string $shortCode): string {
    switch (strtoupper(trim($shortCode))) {
        case 'MAIN':
            return 'Main Campus';
        case 'PAG':
            return 'Pagadian Campus';
        case 'DUM':
            return 'Dumingag Campus';
        case 'CMSEC':
        case 'CMSE':
            return 'Canuto MS Enerio Campus';
        default:
            return 'Main Campus';
    }
}

/**
 * Format a standardized JHCSC e-book code: `[SUBJECT_CODE]-[SEQ]` (e.g. `IT100-0001`).
 */
function formatEbookCode(string $subjectCode, int $seq): string {
    $cleanSubj = sanitizeSubjectCode($subjectCode);
    if ($cleanSubj === '') {
        $cleanSubj = 'SUBJ';
    }
    $seqNum = max(1, $seq);
    return $cleanSubj . '-' . str_pad((string) $seqNum, 4, '0', STR_PAD_LEFT);
}

/**
 * Extract the numeric trailing sequence from an existing e-book code (e.g. `IT100-0004` -> `4`).
 */
function parseEbookCodeSequence(string $bookCode): int {
    if (preg_match('/-(\d+)$/', trim($bookCode), $m)) {
        return max(1, (int) $m[1]);
    }
    return 0;
}

/**
 * Parse `[SUBJECT_CODE]-[SEQ]` (and legacy `[CAMPUS]-[SUBJECT_CODE]-[SEQ]`) directly from a book code
 * or filename with zero disk I/O.
 */
function parseBookCodeParts(string $codeOrFilename): array {
    $stem = trim(pathinfo(basename(str_replace('\\', '/', $codeOrFilename)), PATHINFO_FILENAME));

    // Legacy campus-prefixed code (backward compatibility for pre-existing files like DUM-IT100-0001)
    if (preg_match('/^(MAIN|PAG|DUM|CMSEC?)-([A-Za-z0-9_-]+)-(\d+)$/i', $stem, $m)) {
        $campShort = strtoupper($m[1]) === 'CMSE' ? 'CMSEC' : strtoupper($m[1]);
        $subjCode  = strtoupper($m[2]);
        $seqNum    = max(1, (int) $m[3]);
        $seqPad    = strlen($m[3]) >= 4 ? $m[3] : str_pad((string) $seqNum, 4, '0', STR_PAD_LEFT);
        $normCode  = $campShort . '-' . $subjCode . '-' . $seqPad;

        return [
            'valid'        => true,
            'book_code'    => $normCode,
            'subject_code' => $subjCode,
            'subject_key'  => $subjCode,
            'seq'          => $seqNum,
        ];
    }

    // Standard subject-only code (e.g. IT100-0001, EDUC101-0003)
    if (preg_match('/^([A-Za-z0-9_]+)-(\d+)$/i', $stem, $m)) {
        $subjCode = strtoupper($m[1]);
        $seqNum   = max(1, (int) $m[2]);
        $seqPad   = strlen($m[2]) >= 4 ? $m[2] : str_pad((string) $seqNum, 4, '0', STR_PAD_LEFT);
        $normCode = $subjCode . '-' . $seqPad;

        return [
            'valid'        => true,
            'book_code'    => $normCode,
            'subject_code' => $subjCode,
            'subject_key'  => $subjCode,
            'seq'          => $seqNum,
        ];
    }

    $safeStem = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $stem));
    if ($safeStem === '') {
        $safeStem = 'UNCODED';
    }
    return [
        'valid'        => false,
        'book_code'    => substr($safeStem, 0, 50),
        'subject_code' => 'GEN',
        'subject_key'  => 'GEN',
        'seq'          => 0,
    ];
}

/**
 * List NAS e-book files using ONLY directory filenames & stat attributes (`mtime` + `filesize`),
 * without opening any PDF/EPUB contents.
 */
function listNasEbookEntries(string $statusFilter = 'all'): array {
    $base = getNasBasePath();
    if ($base === '' || !is_dir($base)) {
        return [];
    }

    $normFilter = strtolower(trim($statusFilter));
    $dirsToScan = [];
    if ($normFilter === 'all' || $normFilter === 'active' || $normFilter === '') {
        $dirsToScan[] = ['dir' => $base, 'status' => 'active'];
    }
    if ($normFilter === 'all' || $normFilter === 'archived') {
        $archDir = $base . '/_archived';
        if (is_dir($archDir)) {
            $dirsToScan[] = ['dir' => $archDir, 'status' => 'archived'];
        }
    }

    $entries = [];
    foreach ($dirsToScan as $scanTarget) {
        $items = @scandir($scanTarget['dir']);
        if ($items === false) {
            continue;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item[0] === '.' || $item === '_archived') {
                continue;
            }
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if ($ext !== 'pdf' && $ext !== 'epub') {
                continue;
            }
            $fullPath = $scanTarget['dir'] . '/' . $item;
            if (!is_file($fullPath)) {
                continue;
            }
            $parsed = parseBookCodeParts($item);
            $entries[$parsed['book_code']] = [
                'book_code'    => $parsed['book_code'],
                'valid_code'   => $parsed['valid'],
                'filename'     => $item,
                'file_path'    => $fullPath,
                'ext'          => $ext,
                'status'       => $scanTarget['status'],
                'subject_code' => $parsed['subject_code'],
                'subject_key'  => $parsed['subject_key'],
                'seq'          => $parsed['seq'],
                'mtime'        => (int) (@filemtime($fullPath) ?: 0),
                'filesize'     => (int) (@filesize($fullPath) ?: 0),
            ];
        }
    }

    ksort($entries, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values($entries);
}

/**
 * Locate a single NAS book entry by `book_code` in < 1 ms via direct filename checks.
 */
function findNasBookEntryByCode(string $bookCode): ?array {
    $base = getNasBasePath();
    $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($bookCode)));
    if ($base === '' || $code === '') {
        return null;
    }

    $candidates = [
        ['path' => $base . '/' . $code . '.pdf',            'ext' => 'pdf',  'status' => 'active'],
        ['path' => $base . '/' . $code . '.epub',           'ext' => 'epub', 'status' => 'active'],
        ['path' => $base . '/_archived/' . $code . '.pdf',  'ext' => 'pdf',  'status' => 'archived'],
        ['path' => $base . '/_archived/' . $code . '.epub', 'ext' => 'epub', 'status' => 'archived'],
    ];

    foreach ($candidates as $cand) {
        if (is_file($cand['path'])) {
            $parsed = parseBookCodeParts(basename($cand['path']));
            return [
                'book_code'    => $parsed['book_code'],
                'valid_code'   => $parsed['valid'],
                'filename'     => basename($cand['path']),
                'file_path'    => $cand['path'],
                'ext'          => $cand['ext'],
                'status'       => $cand['status'],
                'subject_code' => $parsed['subject_code'],
                'subject_key'  => $parsed['subject_key'],
                'seq'          => $parsed['seq'],
                'mtime'        => (int) (@filemtime($cand['path']) ?: 0),
                'filesize'     => (int) (@filesize($cand['path']) ?: 0),
            ];
        }
    }

    foreach (listNasEbookEntries('all') as $entry) {
        if (strcasecmp($entry['book_code'], $code) === 0) {
            return $entry;
        }
    }

    return null;
}

/**
 * Derive all established subjects strictly from the synchronized metadata cache (`cache/metadata_index.json`).
 * Pure-Books-Only NAS: zero `.subjects/` folder, zero book-level Campus splitting.
 * Each Subject appears once college-wide with its code prefix and live active/total counts.
 */
function getAllEstablishedSubjects(?PDO $pdo = null, ?array $preloadedEntries = null): array {
    $base = getNasBasePath();
    if ($base === '' || !is_dir($base)) {
        return [];
    }

    $sync = getSynchronizedNasMetadataCache();
    $groups = [];

    foreach ($sync['entries'] as $bookCode => $cEntry) {
        $parsed   = parseBookCodeParts($bookCode);
        $subjName = trim(preg_replace('/\s+/', ' ', (string) ($cEntry['subject'] ?? '')));
        if ($subjName === '') {
            $subjName = $parsed['valid'] ? $parsed['subject_code'] : 'General';
        }

        $groupId = mb_strtolower($subjName, 'UTF-8');
        if (!isset($groups[$groupId])) {
            $subjCode = $parsed['valid'] ? $parsed['subject_code'] : suggestSubjectCodeFromName($subjName);
            $groups[$groupId] = [
                'subject_id'   => $subjCode,
                'subject_key'  => $subjCode,
                'subject_name' => $subjName,
                'subject_code' => $subjCode,
                'ebook_count'  => 0,
                'active_count' => 0,
            ];
        }

        $groups[$groupId]['ebook_count']++;
        if (($cEntry['status'] ?? 'active') === 'active') {
            $groups[$groupId]['active_count']++;
        }
    }

    $list = array_values($groups);
    usort($list, static function (array $a, array $b): int {
        return strnatcasecmp($a['subject_name'], $b['subject_name']);
    });

    return $list;
}

/**
 * Build a fast map `subject_code => subjectRow` from `getAllEstablishedSubjects()`.
 */
function getEstablishedSubjectsMap(): array {
    $map = [];
    foreach (getAllEstablishedSubjects() as $s) {
        $map[$s['subject_key']] = $s;
    }
    return $map;
}

/**
 * Find a single established subject row by `subject_key` / `subject_code` (e.g. `"IT100"` or legacy `"DUM-IT100"`).
 */
function findEstablishedSubjectByKey(string $subjectKey): ?array {
    $cleanKey = strtoupper(trim($subjectKey));
    if (preg_match('/^(?:MAIN|PAG|DUM|CMSEC?)-([A-Za-z0-9_-]+)$/i', $cleanKey, $m)) {
        $cleanKey = strtoupper($m[1]);
    }
    $map = getEstablishedSubjectsMap();
    return $map[$cleanKey] ?? null;
}

/**
 * Resolve an existing Subject's code prefix from cached books, OR auto-generate
 * a clean collision-free code prefix on the spot (e.g. "IT 105 - Database Management" -> "IT105").
 */
function resolveSubjectCodeForBook(string $subjectName): array {
    $cleanSubj = mb_substr(trim(preg_replace('/\s+/', ' ', $subjectName)), 0, 100);
    if ($cleanSubj === '') {
        $cleanSubj = 'General';
    }

    $existing  = getAllEstablishedSubjects();
    $usedCodes = [];
    foreach ($existing as $s) {
        $usedCodes[strtoupper($s['subject_code'])] = true;
        if (strcasecmp($s['subject_name'], $cleanSubj) === 0) {
            return [
                'subject_key'  => $s['subject_code'],
                'subject_code' => $s['subject_code'],
                'subject_name' => $s['subject_name'],
                'is_new'       => false,
            ];
        }
    }

    $baseCode = suggestSubjectCodeFromName($cleanSubj);
    if ($baseCode === '') {
        $baseCode = 'SUBJ';
    }
    $candCode = $baseCode;
    $suffix   = 2;
    while (isset($usedCodes[strtoupper($candCode)])) {
        $candCode = substr($baseCode, 0, 16) . $suffix;
        $suffix++;
    }

    return [
        'subject_key'  => $candCode,
        'subject_code' => $candCode,
        'subject_name' => $cleanSubj,
        'is_new'       => true,
    ];
}

/**
 * Allocate the next collision-free `[SUBJECT_CODE]-[SEQ]` code directly from NAS filenames.
 */
function allocateNextSubjectBookCode(string $subjectCode): string {
    $cleanCode = strtoupper(trim($subjectCode));
    if (preg_match('/^(?:MAIN|PAG|DUM|CMSEC?)-([A-Za-z0-9_-]+)$/i', $cleanCode, $m)) {
        $cleanCode = strtoupper($m[1]);
    }
    $cleanCode = sanitizeSubjectCode($cleanCode) ?: 'SUBJ';

    $maxSeq = 0;
    $existingCodes = [];
    foreach (listNasEbookEntries('all') as $entry) {
        $existingCodes[strtoupper($entry['book_code'])] = true;
        if (strcasecmp($entry['subject_code'], $cleanCode) === 0 && $entry['seq'] > $maxSeq) {
            $maxSeq = $entry['seq'];
        }
    }

    $seq = $maxSeq + 1;
    while (true) {
        $candidate = formatEbookCode($cleanCode, $seq);
        if (!isset($existingCodes[strtoupper($candidate)])) {
            return $candidate;
        }
        $seq++;
    }
}

/**
 * Rename an existing physical NAS e-book file (`NAS_STORAGE_PATH` or `_archived`) to `<newBookCode>.<ext>`.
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
        $dir = getNasBasePath();
    }

    $target = $dir . '/' . $safeCode . '.' . $ext;
    if (strcasecmp($cleanCur, $target) === 0) {
        return $cleanCur;
    }
    if (file_exists($target)) {
        $target = $dir . '/' . $safeCode . '_' . time() . '.' . $ext;
    }

    $ok = @rename($cleanCur, $target);
    if ($ok) {
        invalidateNasMetadataCacheMemory();
    }
    return $ok ? $target : $cleanCur;
}

/**
 * Keep `ebook_loans.book_code` and `student_favorites.book_code` synchronized if a book's code changes.
 */
function syncBookCodeRenameInDb(PDO $pdo, string $oldBookCode, string $newBookCode): void {
    $oldC = strtoupper(trim($oldBookCode));
    $newC = strtoupper(trim($newBookCode));
    if ($oldC === '' || $newC === '' || $oldC === $newC) {
        return;
    }

    $updLoans = $pdo->prepare("UPDATE ebook_loans SET book_code = ? WHERE book_code = ?");
    $updLoans->execute([$newC, $oldC]);

    $updFavs = $pdo->prepare("UPDATE IGNORE student_favorites SET book_code = ? WHERE book_code = ?");
    $updFavs->execute([$newC, $oldC]);

    $delDupFavs = $pdo->prepare("DELETE FROM student_favorites WHERE book_code = ?");
    $delDupFavs->execute([$oldC]);
}

// ═══════════════════════════════════════════════════════════════════════════
// OPTION 1: LEAN LOCAL METADATA SEARCH CACHE (`cache/metadata_index.json`)
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Load raw JSON structure from `cache/metadata_index.json`.
 */
function loadRawNasMetadataCache(): array {
    $path = getNasMetadataCacheFilePath();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || (int) ($decoded['schema_version'] ?? 0) !== 3) {
        return [];
    }
    return $decoded;
}

/**
 * Atomically persist the lean `cache/metadata_index.json` search index (`tmp` write + `rename`).
 */
function saveRawNasMetadataCache(array $entries): bool {
    $path     = getNasMetadataCacheFilePath();
    $cacheDir = dirname($path);
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0777, true);
    }

    ksort($entries, SORT_NATURAL | SORT_FLAG_CASE);

    $payload = [
        'schema_version' => 3,
        'updated_at'     => date('c'),
        'entries'        => $entries,
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }

    $tmpFile = $path . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
    if (@file_put_contents($tmpFile, $json, LOCK_EX) === false) {
        return false;
    }

    if (!@rename($tmpFile, $path)) {
        $copied = @copy($tmpFile, $path);
        @unlink($tmpFile);
        return $copied;
    }

    return true;
}

/**
 * Format a single self-contained 10-field cache record for `entries[book_code]` (schema_version 3).
 * Stores `subject` for single-source search/filtering (no book-level `campus`) and excludes bulky
 * detail fields (`description`, `publisher`, `language`), which are read live on demand on click.
 */
function formatLeanNasCacheRecord(
    string $filename,
    string $status,
    int $mtime,
    int $filesize,
    array $meta
): array {
    $title = trim((string) ($meta['title'] ?? ''));
    if ($title === '') {
        $title = cleanBookTitleFromFilename($filename);
    }

    $parsed  = parseBookCodeParts($filename);
    $subject = trim(preg_replace('/\s+/', ' ', (string) ($meta['subject'] ?? '')));
    if ($subject === '') {
        $subject = $parsed['valid'] ? $parsed['subject_code'] : 'General';
    }

    $author = trim((string) ($meta['author'] ?? ''));
    $yearEd = trim((string) ($meta['year_published_edition'] ?? ''));
    $isbn   = trim((string) ($meta['isbn'] ?? ''));
    $tags   = normalizeBookTagsString((string) ($meta['tags'] ?? ''));

    return [
        'filename'               => $filename,
        'status'                 => $status,
        'mtime'                  => $mtime,
        'filesize'               => $filesize,
        'title'                  => $title,
        'subject'                => $subject,
        'author'                 => $author !== '' ? $author : null,
        'year_published_edition' => $yearEd !== '' ? $yearEd : null,
        'isbn'                   => $isbn !== '' ? $isbn : null,
        'tags'                   => $tags !== '' ? $tags : null,
    ];
}

/**
 * Read-Through Cache Synchronizer:
 * 1. Scans NAS filenames + `(mtime, filesize)` (`0` PDF/EPUB files opened!).
 * 2. Reuses cached entries on a fingerprint HIT (`filename`, `mtime`, `filesize`).
 * 3. Reads `readEbookMetadata()` ONLY on delta files that are new or modified (Read-Through MISS).
 * 4. Automatically evicts deleted/renamed files and persists `cache/metadata_index.json` if changed.
 */
function getSynchronizedNasMetadataCache(bool $forceReload = false): array {
    $memo = &nasMetadataRequestCacheRef();
    if (!$forceReload && $memo !== null) {
        return $memo;
    }

    $diskList      = listNasEbookEntries('all');
    $rawCache      = loadRawNasMetadataCache();
    $cachedEntries = is_array($rawCache['entries'] ?? null) ? $rawCache['entries'] : [];

    $nextEntries = [];
    $cacheHits   = 0;
    $cacheMisses = 0;
    $dirty       = empty($rawCache) || !is_file(getNasMetadataCacheFilePath());

    foreach ($diskList as $dEntry) {
        $code = $dEntry['book_code'];
        $prev = $cachedEntries[$code] ?? null;

        if (
            is_array($prev) &&
            ($prev['filename'] ?? '') === $dEntry['filename'] &&
            (int) ($prev['mtime'] ?? -1) === $dEntry['mtime'] &&
            (int) ($prev['filesize'] ?? -1) === $dEntry['filesize'] &&
            array_key_exists('title', $prev) &&
            array_key_exists('subject', $prev)
        ) {
            // Fingerprint HIT! Update status in-place if archived/restored without opening PDF
            if (($prev['status'] ?? '') !== $dEntry['status']) {
                $prev['status'] = $dEntry['status'];
                $dirty = true;
            }
            $nextEntries[$code] = [
                'filename'               => (string) $prev['filename'],
                'status'                 => (string) $prev['status'],
                'mtime'                  => (int) $prev['mtime'],
                'filesize'               => (int) $prev['filesize'],
                'title'                  => (string) $prev['title'],
                'subject'                => (string) $prev['subject'],
                'author'                 => $prev['author'] ?? null,
                'year_published_edition' => $prev['year_published_edition'] ?? null,
                'isbn'                   => $prev['isbn'] ?? null,
                'tags'                   => $prev['tags'] ?? null,
            ];
            $cacheHits++;
            continue;
        }

        // Read-Through MISS: read embedded XMP/OPF metadata ONLY for this 1 new/changed NAS file
        $meta = readEbookMetadata($dEntry['file_path'], false);
        $nextEntries[$code] = formatLeanNasCacheRecord(
            $dEntry['filename'],
            $dEntry['status'],
            $dEntry['mtime'],
            $dEntry['filesize'],
            $meta
        );
        $cacheMisses++;
        $dirty = true;
    }

    // Check if any stale entries were evicted (deleted/renamed on NAS)
    if (!$dirty && count($nextEntries) !== count($cachedEntries)) {
        $dirty = true;
    }

    if ($dirty) {
        saveRawNasMetadataCache($nextEntries);
    }

    $memo = [
        'entries'      => $nextEntries,
        'cache_hits'   => $cacheHits,
        'cache_misses' => $cacheMisses,
    ];
    return $memo;
}

/**
 * Write-Through Cache Updater: immediately write/update a single `book_code` in `cache/metadata_index.json`
 * right after Librarian Upload or Edit modifies the physical NAS file.
 */
function upsertNasMetadataCacheEntry(
    string $bookCode,
    string $physPath,
    string $status,
    array $metaFields,
    ?string $evictOldBookCode = null
): void {
    clearstatcache(true, $physPath);
    if (!is_file($physPath)) {
        invalidateNasMetadataCacheMemory();
        return;
    }

    $rawCache = loadRawNasMetadataCache();
    $entries  = is_array($rawCache['entries'] ?? null) ? $rawCache['entries'] : [];

    $normNew = strtoupper(trim($bookCode));
    if ($evictOldBookCode !== null) {
        $normOld = strtoupper(trim($evictOldBookCode));
        if ($normOld !== '' && $normOld !== $normNew) {
            unset($entries[$normOld]);
        }
    }

    $entries[$normNew] = formatLeanNasCacheRecord(
        basename($physPath),
        $status,
        (int) (@filemtime($physPath) ?: 0),
        (int) (@filesize($physPath) ?: 0),
        $metaFields
    );

    saveRawNasMetadataCache($entries);
    invalidateNasMetadataCacheMemory();
}

/**
 * Toggle a NAS book between `active` (`NAS_STORAGE_PATH/`) and `archived` (`NAS_STORAGE_PATH/_archived/`),
 * updating `cache/metadata_index.json` via Write-Through.
 */
function toggleNasEbookStatus(string $bookCode, string $newStatus): bool {
    $entry = findNasBookEntryByCode($bookCode);
    $base  = getNasBasePath();
    if (!$entry || $base === '') {
        return false;
    }

    $targetStatus = strtolower(trim($newStatus)) === 'archived' ? 'archived' : 'active';
    if ($entry['status'] === $targetStatus) {
        return true;
    }

    if ($targetStatus === 'archived') {
        $archDir = $base . '/_archived';
        if (!is_dir($archDir)) {
            @mkdir($archDir, 0777, true);
        }
        $dest = $archDir . '/' . $entry['filename'];
    } else {
        $dest = $base . '/' . $entry['filename'];
    }

    if (!@rename($entry['file_path'], $dest)) {
        return false;
    }

    // Write-through status update in cache without re-opening the PDF
    $rawCache = loadRawNasMetadataCache();
    if (!empty($rawCache['entries'][$entry['book_code']])) {
        clearstatcache(true, $dest);
        $rawCache['entries'][$entry['book_code']]['status']   = $targetStatus;
        $rawCache['entries'][$entry['book_code']]['mtime']    = (int) (@filemtime($dest) ?: $entry['mtime']);
        $rawCache['entries'][$entry['book_code']]['filesize'] = (int) (@filesize($dest) ?: $entry['filesize']);
        saveRawNasMetadataCache($rawCache['entries']);
    }
    invalidateNasMetadataCacheMemory();

    return true;
}

/**
 * Reconstruct a catalog/card book array from a lean cache record + Book Code segments (0 file I/O).
 * Non-cached detail fields (`publisher`, `language`, `description`) are null until fetched live on click.
 */
function buildBookFromLeanCacheRecord(string $bookCode, array $cEntry, string $nasBase): array {
    $parsed      = parseBookCodeParts($bookCode);
    $filename    = (string) ($cEntry['filename'] ?? ($bookCode . '.pdf'));
    $ext         = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $status      = (string) ($cEntry['status'] ?? 'active');
    $mtime       = (int) ($cEntry['mtime'] ?? 0);
    $subjectName = trim((string) ($cEntry['subject'] ?? '')) ?: ($parsed['subject_code'] ?: 'General');
    $filePath    = $nasBase !== ''
        ? ($nasBase . ($status === 'archived' ? '/_archived/' : '/') . $filename)
        : $filename;

    return [
        'ebook_id'               => $parsed['book_code'],
        'book_code'              => $parsed['book_code'],
        'subject_id'             => $parsed['subject_code'],
        'subject_key'            => $parsed['subject_code'],
        'subject_code'           => $parsed['subject_code'],
        'subject'                => $subjectName,
        'title'                  => (string) ($cEntry['title'] ?? cleanBookTitleFromFilename($filename)),
        'author'                 => $cEntry['author'] ?? null,
        'publisher'              => null,
        'year_published_edition' => $cEntry['year_published_edition'] ?? null,
        'language'               => null,
        'isbn'                   => $cEntry['isbn'] ?? null,
        'tags'                   => $cEntry['tags'] ?? null,
        'description'            => null,
        'file_path'              => $filePath,
        'filename'               => $filename,
        'ext'                    => $ext !== '' ? $ext : 'pdf',
        'cover_image'            => null,
        'status'                 => $status,
        'mtime'                  => $mtime,
        'filesize'               => (int) ($cEntry['filesize'] ?? 0),
        'created_at'             => $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : '',
    ];
}

/**
 * Fast `O(1)` lookup of a book's cached summary record by `book_code` (0 PDFs opened on Cache Hit).
 */
function getCachedNasBookByCode(string $bookCode): ?array {
    $norm = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($bookCode)));
    if ($norm === '') {
        return null;
    }
    $sync = getSynchronizedNasMetadataCache();
    if (!isset($sync['entries'][$norm])) {
        return null;
    }
    return buildBookFromLeanCacheRecord($norm, $sync['entries'][$norm], getNasBasePath());
}

/**
 * Read ALL embedded PDF/EPUB Document Properties LIVE from a single NAS file (`description`, `publisher`, `language`, etc.).
 * Used on-demand when opening View Details, Edit Metadata, or the E-Book Reader (`1` file only, ~25 ms).
 */
function hydrateNasBookEntry(array $entry, ?array $subjectsMap = null): array {
    $meta = readEbookMetadata($entry['file_path'], false);

    $title = trim((string) ($meta['title'] ?? ''));
    if ($title === '') {
        $title = cleanBookTitleFromFilename($entry['filename']);
    }

    // Single-source priority: embedded file metadata FIRST, falling back to book_code only if empty
    $subjectName = trim(preg_replace('/\s+/', ' ', (string) ($meta['subject'] ?? '')));
    if ($subjectName === '') {
        $subjectName = $entry['subject_code'] ?: 'General';
    }

    $cleanTags = normalizeBookTagsString((string) ($meta['tags'] ?? ''));

    return [
        'ebook_id'               => $entry['book_code'],
        'book_code'              => $entry['book_code'],
        'subject_id'             => $entry['subject_code'],
        'subject_key'            => $entry['subject_code'],
        'subject_code'           => $entry['subject_code'],
        'subject'                => $subjectName,
        'title'                  => $title,
        'author'                 => $meta['author'] ?? null,
        'publisher'              => $meta['publisher'] ?? null,
        'year_published_edition' => $meta['year_published_edition'] ?? null,
        'language'               => $meta['language'] ?? null,
        'isbn'                   => $meta['isbn'] ?? null,
        'tags'                   => $cleanTags !== '' ? $cleanTags : null,
        'description'            => $meta['description'] ?? null,
        'file_path'              => $entry['file_path'],
        'filename'               => $entry['filename'],
        'ext'                    => $entry['ext'],
        'cover_image'            => null,
        'status'                 => $entry['status'],
        'mtime'                  => $entry['mtime'],
        'created_at'             => $entry['mtime'] > 0 ? date('Y-m-d H:i:s', $entry['mtime']) : '',
    ];
}

/**
 * Fetch a single FULL NAS e-book record LIVE from its physical file (`description`, `publisher`, `language` included).
 */
function getNasBookByCode(string $bookCode, ?array $subjectsMap = null): ?array {
    $entry = findNasBookEntryByCode($bookCode);
    if (!$entry) {
        return null;
    }
    return hydrateNasBookEntry($entry, $subjectsMap);
}

/**
 * Single-Source Cached Catalog Query Engine (schema_version 3):
 * 1. Validates NAS timestamps against `cache/metadata_index.json` (0 PDF opens on Cache Hit).
 * 2. Filters Status, Format, Subject AND matches the search query `q` (Title, Subject, Author,
 *    Year/Edition, ISBN, Tags) exclusively from `entries` in `metadata_index.json`.
 * `book_code` serves only as the unique identifier / filename key.
 */
function queryNasCatalog(array $params = []): array {
    $t0 = microtime(true);

    $statusFilter = strtolower(trim((string) ($params['status'] ?? 'active')));
    $subjFilter   = trim((string) ($params['subject'] ?? ''));
    $subjKeyParam = strtoupper(trim((string) ($params['subject_key'] ?? '')));
    $formatFilter = strtolower(trim((string) ($params['format'] ?? '')));
    $rawQuery     = trim((string) ($params['q'] ?? ''));
    $page         = max(1, (int) ($params['page'] ?? 1));
    $pageSize     = isset($params['page_size']) ? max(0, (int) $params['page_size']) : 12;

    $sync      = getSynchronizedNasMetadataCache();
    $allCached = $sync['entries'];
    $nasBase   = getNasBasePath();

    // Count total catalog items in requested status scope
    $totalCatalog = 0;
    foreach ($allCached as $ce) {
        if ($statusFilter === '' || $statusFilter === 'all' || ($ce['status'] ?? '') === $statusFilter) {
            $totalCatalog++;
        }
    }

    // Librarian subject view (`subjects.php?view=IT100`): resolve to its subject name
    $viewSubj = $subjKeyParam !== '' ? findEstablishedSubjectByKey($subjKeyParam) : null;
    $normSubjKey = $subjKeyParam;
    if (preg_match('/^(?:MAIN|PAG|DUM|CMSEC?)-([A-Za-z0-9_-]+)$/i', $normSubjKey, $km)) {
        $normSubjKey = strtoupper($km[1]);
    }

    $tokens = $rawQuery !== ''
        ? (preg_split('/\s+/', mb_strtolower($rawQuery, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [])
        : [];

    // Single pass over the cache: Status, Format, Subject, and Query search
    $matchedBooks = [];
    foreach ($allCached as $bookCode => $cEntry) {
        $st = (string) ($cEntry['status'] ?? 'active');
        if ($statusFilter !== '' && $statusFilter !== 'all' && $st !== $statusFilter) {
            continue;
        }
        if ($formatFilter !== '') {
            $ext = strtolower(pathinfo((string) ($cEntry['filename'] ?? ''), PATHINFO_EXTENSION));
            if ($ext !== $formatFilter) {
                continue;
            }
        }
        $entSubject = (string) ($cEntry['subject'] ?? '');
        if ($subjFilter !== '' && strcasecmp($entSubject, $subjFilter) !== 0) {
            continue;
        }
        if ($normSubjKey !== '') {
            $viewMatch = $viewSubj !== null
                && strcasecmp($entSubject, (string) ($viewSubj['subject_name'] ?? '')) === 0;
            if (!$viewMatch && strcasecmp(parseBookCodeParts($bookCode)['subject_code'], $normSubjKey) !== 0) {
                continue;
            }
        }

        if (!empty($tokens)) {
            $hay = mb_strtolower(implode(' ', [
                $bookCode,
                $cEntry['title'] ?? '',
                $entSubject,
                $cEntry['author'] ?? '',
                $cEntry['year_published_edition'] ?? '',
                $cEntry['isbn'] ?? '',
                $cEntry['tags'] ?? '',
                $cEntry['filename'] ?? '',
            ]), 'UTF-8');

            $allMatch = true;
            foreach ($tokens as $tok) {
                if (mb_strpos($hay, $tok, 0, 'UTF-8') === false) {
                    $allMatch = false;
                    break;
                }
            }
            if (!$allMatch) {
                continue;
            }
        }

        $matchedBooks[] = buildBookFromLeanCacheRecord($bookCode, $cEntry, $nasBase);
    }

    $searchMode = 'metadata_cache';
    if (!empty($tokens)) {
        usort($matchedBooks, static function (array $a, array $b): int {
            return strnatcasecmp($a['title'], $b['title']);
        });
    }

    $totalMatched = count($matchedBooks);
    $totalPages   = $pageSize > 0 ? max(1, (int) ceil($totalMatched / $pageSize)) : 1;
    $clampedPage  = max(1, min($page, $totalPages));
    $pageBooks    = $pageSize > 0
        ? array_slice($matchedBooks, ($clampedPage - 1) * $pageSize, $pageSize)
        : $matchedBooks;

    $elapsedMs = round((microtime(true) - $t0) * 1000, 1);

    return [
        'books'         => $pageBooks,
        'total_matched' => $totalMatched,
        'total_catalog' => $totalCatalog,
        'page'          => $clampedPage,
        'page_size'     => $pageSize,
        'total_pages'   => $totalPages,
        'search_mode'   => $searchMode,
        'files_scanned' => (int) $sync['cache_misses'],
        'cache_hits'    => (int) $sync['cache_hits'],
        'elapsed_ms'    => $elapsedMs,
    ];
}

/**
 * Automatically assign a standardized `[CAMPUS]-[SUBJECT_CODE]-[SEQ]` filename to any raw/uncoded
 * `.pdf` or `.epub` dropped directly into `NAS_STORAGE_PATH`.
 */
function autoDiscoverNasBooks(?PDO $pdo = null, int $librarianId = 1): void {
    $base = getNasBasePath();
    if ($base === '' || !is_dir($base)) {
        return;
    }

    $entries = listNasEbookEntries('active');

    $quarantinedFiles = [];
    foreach ($entries as $entry) {
        if (!empty($entry['valid_code'])) {
            continue;
        }
        $fullPath = $entry['file_path'];
        if (isEbookFileLocked($fullPath)) {
            $quarantinedFiles[] = $entry['filename'];
            continue;
        }

        $meta    = readEbookMetadata($fullPath, false);
        $subject = trim((string) ($meta['subject'] ?? ''));
        if ($subject === '') {
            $subject = 'General';
        }

        $resolved = resolveSubjectCodeForBook($subject);
        $newCode  = allocateNextSubjectBookCode($resolved['subject_code']);
        renameNasEbookFileToCode($fullPath, $newCode);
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

    $meta       = readEbookMetadata($filePath, false, '', $extOverride, $includeCoverPreview);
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
 * Return sorted list of distinct Subject names from established NAS subjects.
 */
function getDistinctBookSubjects(?PDO $pdo = null, bool $activeBooksOnly = false): array {
    $seen = [];
    if ($activeBooksOnly) {
        // Single-source: derive active subjects straight from the metadata cache entries
        foreach (getSynchronizedNasMetadataCache()['entries'] as $cEntry) {
            if (($cEntry['status'] ?? '') !== 'active') {
                continue;
            }
            $name = trim((string) ($cEntry['subject'] ?? ''));
            if ($name === '') {
                continue;
            }
            $low = mb_strtolower($name, 'UTF-8');
            if (!isset($seen[$low])) {
                $seen[$low] = $name;
            }
        }
        $list = array_values($seen);
        natcasesort($list);
        return array_values($list);
    }
    foreach (getAllEstablishedSubjects() as $s) {
        $name = trim((string) ($s['subject_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $low = mb_strtolower($name, 'UTF-8');
        if (!isset($seen[$low])) {
            $seen[$low] = $name;
        }
    }
    $list = array_values($seen);
    natcasesort($list);
    return array_values($list);
}

/**
 * Return distinct active Subjects + active e-book counts for the Student catalog filter picker.
 */
function getStudentCatalogSubjectsWithCounts(): array {
    $grouped = [];
    // Single-source: count active books per subject straight from the metadata cache entries
    foreach (getSynchronizedNasMetadataCache()['entries'] as $cEntry) {
        if (($cEntry['status'] ?? '') !== 'active') {
            continue;
        }
        $name = trim((string) ($cEntry['subject'] ?? ''));
        if ($name === '') {
            continue;
        }
        $low = mb_strtolower($name, 'UTF-8');
        if (!isset($grouped[$low])) {
            $grouped[$low] = [
                'subject_name' => $name,
                'book_count'   => 0,
            ];
        }
        $grouped[$low]['book_count']++;
    }

    $list = array_values($grouped);
    usort($list, static function (array $a, array $b): int {
        return strnatcasecmp($a['subject_name'], $b['subject_name']);
    });
    return $list;
}

/**
 * Find potential duplicate books using the synchronized `metadata_index.json` cache (< 2 ms, 0 PDF opens!).
 */
function findPotentialDuplicateEbooks(
    string $title,
    string $author = '',
    string $isbn = '',
    string $filename = '',
    string $excludeBookCode = ''
): array {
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
    $excludeNorm  = strtoupper(trim($excludeBookCode));

    if ($targetTitle === '' && $targetIsbn === '' && $targetFile === '') {
        return [];
    }

    $sync    = getSynchronizedNasMetadataCache();
    $matches = [];

    foreach ($sync['entries'] as $bookCode => $cEntry) {
        if ($excludeNorm !== '' && strcasecmp($bookCode, $excludeNorm) === 0) {
            continue;
        }
        $rowTitle  = $normText((string) ($cEntry['title'] ?? ''));
        $rowAuthor = $normText((string) ($cEntry['author'] ?? ''));
        $rowIsbn   = $normIsbn((string) ($cEntry['isbn'] ?? ''));
        $rowFile   = mb_strtolower((string) ($cEntry['filename'] ?? ''), 'UTF-8');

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
                'book_code' => $bookCode,
                'title'     => (string) ($cEntry['title'] ?? $bookCode),
                'subject'   => (string) ($cEntry['subject'] ?? parseBookCodeParts($bookCode)['subject_code']),
                'author'    => (string) ($cEntry['author'] ?? ''),
                'isbn'      => (string) ($cEntry['isbn'] ?? ''),
                'status'    => (string) ($cEntry['status'] ?? 'active'),
                'reasons'   => implode(', ', $reasons),
            ];
            if (count($matches) >= 5) {
                break;
            }
        }
    }

    return $matches;
}
