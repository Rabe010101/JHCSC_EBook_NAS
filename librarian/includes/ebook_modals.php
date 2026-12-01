<?php
/**
 * librarian/includes/ebook_modals.php — Shared Metadata Helpers & Upload/Edit Modals
 * Used by `librarian/ebooks.php` for cataloging, inspection, and metadata editing.
 */

/**
 * Parse PHP shorthand size string (e.g. "40M", "10G", "1024K") to bytes.
 */
function parsePhpIniSizeBytes(string $val): int {
    $val = trim($val);
    if ($val === '' || $val === '0' || $val === '-1') {
        return 0;
    }
    $last = strtolower(substr($val, -1));
    $num  = (int) $val;
    if ($last === 'g') {
        return $num * 1024 * 1024 * 1024;
    }
    if ($last === 'm') {
        return $num * 1024 * 1024;
    }
    if ($last === 'k') {
        return $num * 1024;
    }
    return max(0, $num);
}

/**
 * Format byte count into a human-friendly size label (KB, MB, or GB).
 */
function formatEbookSizeLabel(int $bytes): string {
    if ($bytes >= 1024 * 1024 * 1024) {
        $gb = $bytes / (1024 * 1024 * 1024);
        return (abs($gb - round($gb)) < 0.05 ? (string) round($gb) : number_format($gb, 1)) . ' GB';
    }
    if ($bytes >= 1024 * 1024) {
        $mb = $bytes / (1024 * 1024);
        return (abs($mb - round($mb)) < 0.05 ? (string) round($mb) : number_format($mb, 1)) . ' MB';
    }
    return max(1, (int) round($bytes / 1024)) . ' KB';
}

/**
 * Resolve effective server upload ceiling and safe pre-scan preview threshold from live PHP config.
 */
function getEbookUploadLimitInfo(): array {
    $uploadBytes = parsePhpIniSizeBytes((string) ini_get('upload_max_filesize'));
    $postBytes   = parsePhpIniSizeBytes((string) ini_get('post_max_size'));

    $limits = array_values(array_filter([$uploadBytes, $postBytes], static function (int $b): bool {
        return $b > 0;
    }));
    $maxBytes = !empty($limits) ? min($limits) : 0;

    $submitCapBytes = ($maxBytes > 0 && $maxBytes <= 256 * 1024 * 1024)
        ? max(0, $maxBytes - 2 * 1024 * 1024)
        : $maxBytes;

    return [
        'max_bytes'        => $submitCapBytes,
        'max_label'        => $maxBytes > 0 ? formatEbookSizeLabel($maxBytes) : 'Unlimited',
        'large_warn_bytes' => 40 * 1024 * 1024,
        'large_warn_label' => '40 MB',
        'cover_bytes'      => 512 * 1024 * 1024,
    ];
}

/**
 * Build HTML-escaped JSON payload shared by `openViewBookModal(...)` and `openEditBookModal(...)`.
 */
function buildEbookEditJsonPayload(array $book, ?bool $fileExists = null): string {
    $filePath = (string) ($book['file_path'] ?? '');
    if ($fileExists === null) {
        $resolved = function_exists('resolveEbookPhysicalPath') ? resolveEbookPhysicalPath($filePath) : '';
        $fileExists = ($resolved !== '' && is_file($resolved));
    }

    $coverRel = ltrim((string) ($book['cover_image'] ?? ''), '/');
    $coverUrl = ($coverRel !== '' && is_file(dirname(__DIR__, 2) . '/' . $coverRel))
        ? ('../' . $coverRel)
        : '';

    $ext = strtoupper(pathinfo($filePath, PATHINFO_EXTENSION));
    $addedBy = trim((string) ($book['lib_first'] ?? '') . ' ' . (string) ($book['lib_last'] ?? ''));
    $createdAt = !empty($book['created_at']) ? date('M j, Y', strtotime((string) $book['created_at'])) : '';

    $payload = [
        'ebook_id'               => (int) $book['ebook_id'],
        'subject_id'             => (int) ($book['subject_id'] ?? 0),
        'book_code'              => (string) ($book['book_code'] ?? ''),
        'title'                  => (string) $book['title'],
        'subject'                => (string) ($book['subject'] ?? ''),
        'subject_code'           => (string) ($book['subject_code'] ?? ''),
        'campus'                 => (string) ($book['campus'] ?? 'Main Campus'),
        'author'                 => (string) ($book['author'] ?? ''),
        'publisher'              => (string) ($book['publisher'] ?? ''),
        'year_published_edition' => (string) ($book['year_published_edition'] ?? ''),
        'language'               => (string) ($book['language'] ?? ''),
        'isbn'                   => (string) ($book['isbn'] ?? ''),
        'tags'                   => (string) ($book['tags'] ?? ''),
        'description'            => (string) ($book['description'] ?? ''),
        'status'                 => (string) $book['status'],
        'file_path'              => $filePath,
        'format'                 => $ext !== '' ? $ext : 'FILE',
        'cover_url'              => $coverUrl,
        'file_exists'            => (bool) $fileExists,
        'added_by'               => $addedBy,
        'created_at'             => $createdAt,
    ];

    $json = json_encode(
        $payload,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    return htmlspecialchars($json !== false ? $json : '{}', ENT_QUOTES, 'UTF-8');
}

/**
 * Render the shared View / Edit / Archive action buttons for an e-book table row.
 */
function renderLibrarianBookActionButtons(array $book, string $returnUrl, ?bool $fileExists = null): void {
    $payload = buildEbookEditJsonPayload($book, $fileExists);
    $isActive = ($book['status'] ?? 'active') === 'active';
    ?>
    <div class="catalog-action-group">
        <button
            type="button"
            class="btn btn-sm btn-secondary"
            title="View e-book details and metadata"
            onclick='openViewBookModal(<?= $payload ?>)'
        >
            View
        </button>

        <button
            type="button"
            class="btn btn-sm btn-secondary"
            title="Edit e-book metadata"
            onclick='openEditBookModal(<?= $payload ?>)'
        >
            Edit
        </button>

        <form method="POST" action="ebooks.php" style="display: inline;">
            <input type="hidden" name="action" value="toggle_status">
            <input type="hidden" name="ebook_id" value="<?= (int) $book['ebook_id'] ?>">
            <input type="hidden" name="new_status" value="<?= $isActive ? 'archived' : 'active' ?>">
            <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-danger-outline' : 'btn-green' ?>">
                <?= $isActive ? 'Archive' : 'Restore' ?>
            </button>
        </form>
    </div>
    <?php
}

/**
 * Build raw searchable metadata text string shared by initial PHP filtering and JS filtering.
 */
function buildLibrarianBookSearchRaw(array $book): string {
    $parts = [
        $book['book_code'] ?? '',
        $book['title'] ?? '',
        $book['subject'] ?? '',
        $book['subject_code'] ?? '',
        $book['campus'] ?? '',
        $book['author'] ?? '',
        $book['publisher'] ?? '',
        $book['year_published_edition'] ?? '',
        $book['language'] ?? '',
        $book['isbn'] ?? '',
        $book['tags'] ?? '',
        basename((string) ($book['file_path'] ?? '')),
    ];
    return trim(implode(' ', array_filter($parts, static function ($v) {
        return $v !== '';
    })));
}

/**
 * Build HTML-escaped searchable metadata text string for live filtering in librarian tables.
 */
function buildLibrarianBookSearchText(array $book): string {
    return htmlspecialchars(buildLibrarianBookSearchRaw($book), ENT_QUOTES, 'UTF-8');
}

/**
 * Pre-compute initial paginated row visibility & display count in PHP so the browser
 * never paints all rows and then snaps down to page 1 after JS loads.
 */
function prepareInitialBookTableState(
    array $books,
    string $statusTab,
    string $subjectFilter = '',
    string $format = '',
    string $searchQuery = '',
    int $page = 1,
    int $pageSize = 10,
    string $campusFilter = ''
): array {
    $normStatus  = strtolower(trim($statusTab));
    $normSubject = mb_strtolower(trim($subjectFilter), 'UTF-8');
    $normFormat  = strtolower(trim($format));
    $normCampus  = trim($campusFilter);
    $rawQ = trim($searchQuery);
    $tokens = $rawQ !== '' ? (preg_split('/\s+/', mb_strtolower($rawQ, 'UTF-8')) ?: []) : [];

    $matchedIds = [];
    foreach ($books as $book) {
        if ($normStatus !== '' && $normStatus !== 'all' && strtolower((string) ($book['status'] ?? '')) !== $normStatus) {
            continue;
        }
        if ($normSubject !== '' && mb_strtolower(trim((string) ($book['subject'] ?? '')), 'UTF-8') !== $normSubject) {
            continue;
        }
        if ($normCampus !== '' && strcasecmp(trim((string) ($book['campus'] ?? '')), $normCampus) !== 0) {
            continue;
        }
        if ($normFormat !== '') {
            $ext = strtolower((string) pathinfo((string) ($book['file_path'] ?? ''), PATHINFO_EXTENSION));
            if ($ext !== $normFormat) {
                continue;
            }
        }
        if (!empty($tokens)) {
            $hay = mb_strtolower(buildLibrarianBookSearchRaw($book), 'UTF-8');
            $allTokensMatch = true;
            foreach ($tokens as $tok) {
                if ($tok !== '' && strpos($hay, $tok) === false) {
                    $allTokensMatch = false;
                    break;
                }
            }
            if (!$allTokensMatch) {
                continue;
            }
        }
        $matchedIds[] = (int) $book['ebook_id'];
    }

    $totalMatched = count($matchedIds);
    $totalPages = $pageSize > 0 ? max(1, (int) ceil($totalMatched / $pageSize)) : 1;
    $clampedPage = max(1, min($page, $totalPages));

    if ($pageSize > 0) {
        $startIdx = ($clampedPage - 1) * $pageSize;
        $endIdx = min($startIdx + $pageSize, $totalMatched);
        $visibleIds = array_flip(array_slice($matchedIds, $startIdx, $pageSize));
        $countText = $totalMatched > $pageSize
            ? (($startIdx + 1) . '–' . $endIdx . ' of ' . $totalMatched)
            : (string) $totalMatched;
    } else {
        $visibleIds = array_flip($matchedIds);
        $countText = (string) $totalMatched;
    }

    $showEmpty = ($totalMatched === 0 && !empty($books));
    $hasFilter = ($rawQ !== '' || $normSubject !== '' || $normFormat !== '' || $normCampus !== '');
    if ($hasFilter) {
        $emptyMsg = 'No e-books match your search or filter.';
    } elseif ($normStatus === 'archived') {
        $emptyMsg = 'No archived e-books in this view.';
    } else {
        $emptyMsg = 'No active e-books in this view.';
    }

    return [
        'visible_ids'   => $visibleIds,
        'count_text'    => $countText,
        'total_matched' => $totalMatched,
        'show_empty'    => $showEmpty,
        'empty_message' => $emptyMsg,
    ];
}

/**
 * Format compact secondary metadata line under each book's Title of Book/Reference.
 */
function formatLibrarianBookMetaLine(array $book): string {
    $parts = [];
    $parts[] = !empty($book['author']) ? htmlspecialchars($book['author']) : 'Author not specified';
    if (!empty($book['publisher'])) {
        $parts[] = htmlspecialchars($book['publisher']);
    }
    if (!empty($book['year_published_edition'])) {
        $parts[] = htmlspecialchars($book['year_published_edition']);
    }
    if (!empty($book['language'])) {
        $parts[] = htmlspecialchars($book['language']);
    }
    if (!empty($book['isbn'])) {
        $parts[] = 'ISBN: ' . htmlspecialchars($book['isbn']);
    }
    return implode(' &bull; ', $parts);
}

/**
 * Render a standardized catalog table row shared across librarian e-book listings.
 */
function renderLibrarianBookTableRow(array $book, string $toggleReturnUrl, bool $isInitiallyVisible, bool $includeSubjectCol = true): void {
    $ext = strtoupper(pathinfo((string) ($book['file_path'] ?? ''), PATHINFO_EXTENSION));
    $resolvedFile = resolveEbookPhysicalPath((string) ($book['file_path'] ?? ''));
    $fileExists = is_file($resolvedFile);
    $metaLineHtml = formatLibrarianBookMetaLine($book);
    $metaLinePlain = trim(html_entity_decode(strip_tags($metaLineHtml), ENT_QUOTES, 'UTF-8'));
    $campusText = (string) ($book['campus'] ?? 'Main Campus');
    $subjectText = (string) ($book['subject'] ?? '');
    $coverRel = trim((string) ($book['cover_image'] ?? ''));
    $hasCover = $coverRel !== '' && is_file(__DIR__ . '/../../' . $coverRel);
    ?>
    <tr
        data-search-item
        data-ebook-id="<?= (int) $book['ebook_id'] ?>"
        <?php if ($includeSubjectCol): ?>
            data-subject="<?= htmlspecialchars($subjectText) ?>"
        <?php endif; ?>
        data-campus="<?= htmlspecialchars($campusText) ?>"
        data-format="<?= htmlspecialchars(strtolower($ext)) ?>"
        data-status="<?= htmlspecialchars((string) ($book['status'] ?? 'active')) ?>"
        data-search-text="<?= buildLibrarianBookSearchText($book) ?>"
        <?= $isInitiallyVisible ? '' : 'style="display: none;"' ?>
        title="Double-click to view and read contents"
    >
        <td>
            <div class="ebook-cell-flex">
                <a href="reader.php?ebook_id=<?= (int) $book['ebook_id'] ?>" style="display: block; flex-shrink: 0;" title="Click to read">
                    <?php if ($hasCover): ?>
                        <img
                            src="../<?= htmlspecialchars($coverRel) ?>"
                            alt="Cover"
                            width="40"
                            height="54"
                            loading="lazy"
                            decoding="async"
                            style="width: 40px; height: 54px; object-fit: cover; border-radius: 6px; border: 1px solid var(--border); display: block;"
                        >
                    <?php else: ?>
                        <div style="width: 40px; height: 54px; border-radius: 6px; background: var(--primary-light); color: var(--primary); display: flex; align-items: center; justify-content: center; font-size: 0.7rem; font-weight: 700;">
                            <?= htmlspecialchars($ext ?: 'BOOK') ?>
                        </div>
                    <?php endif; ?>
                </a>

                <div class="ebook-cell-body">
                    <div class="ebook-title-clamp">
                        <a href="reader.php?ebook_id=<?= (int) $book['ebook_id'] ?>" class="ebook-title-link" title="<?= htmlspecialchars((string) ($book['title'] ?? '')) ?>">
                            <?= htmlspecialchars((string) ($book['title'] ?? '')) ?>
                        </a>
                    </div>
                    <div class="ebook-meta-line" title="<?= htmlspecialchars($metaLinePlain) ?>">
                        <?= $metaLineHtml ?>
                    </div>
                </div>
            </div>
        </td>
        <td>
            <span class="code-pill" title="<?= htmlspecialchars((string) ($book['book_code'] ?? '')) ?>"><?= htmlspecialchars((string) ($book['book_code'] ?? '')) ?></span>
        </td>
        <?php if ($includeSubjectCol): ?>
            <td>
                <span class="badge badge-green catalog-subject-pill" title="<?= htmlspecialchars($subjectText) ?>">
                    <span class="catalog-subject-text"><?= htmlspecialchars($subjectText) ?></span>
                </span>
            </td>
        <?php endif; ?>
        <td>
            <span class="badge badge-blue catalog-campus-pill" title="<?= htmlspecialchars($campusText) ?>"><?= htmlspecialchars($campusText) ?></span>
        </td>
        <td>
            <div class="catalog-format-group">
                <span class="badge <?= $ext === 'EPUB' ? 'badge-amber' : 'badge-blue' ?>">
                    <?= htmlspecialchars($ext ?: 'FILE') ?>
                </span>
                <?php if ($fileExists): ?>
                    <span class="badge badge-gray" title="<?= htmlspecialchars((string) ($book['file_path'] ?? '')) ?>">On NAS</span>
                <?php else: ?>
                    <span class="badge badge-red" title="<?= htmlspecialchars((string) ($book['file_path'] ?? '')) ?>">Missing</span>
                <?php endif; ?>
            </div>
        </td>
        <td>
            <?php if (($book['status'] ?? 'active') === 'active'): ?>
                <span class="badge badge-green catalog-status-pill">Active</span>
            <?php else: ?>
                <span class="badge badge-gray catalog-status-pill">Archived</span>
            <?php endif; ?>
        </td>
        <td style="text-align: right;">
            <?php renderLibrarianBookActionButtons($book, $toggleReturnUrl, $fileExists); ?>
        </td>
    </tr>
    <?php
}

/**
 * Render a portrait-style Cover Image picker (plus optional Page-1 / EPUB auto-cover toggle).
 */
function renderCoverPortraitControl(string $prefix, bool $includeAutoCoverCheckbox = false, string $labelText = 'Cover Image'): void {
    ?>
    <div class="form-group">
        <label><?= htmlspecialchars($labelText) ?> <span class="opt">(Optional — JPG/PNG/WEBP)</span></label>
        <?php if ($includeAutoCoverCheckbox): ?>
            <input type="hidden" id="<?= $prefix ?>rendered_cover_data" name="rendered_cover_data" value="">
        <?php endif; ?>
        <div class="cover-picker-row">
            <button
                type="button"
                class="cover-portrait-box"
                id="<?= $prefix ?>cover_portrait"
                onclick="document.getElementById('<?= $prefix ?>cover').click()"
                title="Click to select a cover image"
                aria-label="Choose cover image"
            >
                <img id="<?= $prefix ?>cover_preview_img" src="" alt="Cover Preview" style="display: none;">
                <div class="cover-portrait-placeholder" id="<?= $prefix ?>cover_placeholder">
                    <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                        <circle cx="8.5" cy="8.5" r="1.5"></circle>
                        <polyline points="21 15 16 10 5 21"></polyline>
                    </svg>
                    <span>Upload Cover</span>
                </div>
            </button>

            <div class="cover-picker-meta">
                <div class="cover-picker-actions">
                    <button
                        type="button"
                        class="btn btn-sm btn-secondary"
                        onclick="document.getElementById('<?= $prefix ?>cover').click()"
                    >
                        Choose Image
                    </button>
                    <button
                        type="button"
                        class="btn btn-sm btn-danger-outline"
                        id="<?= $prefix ?>cover_clear_btn"
                        onclick="clearCoverSelection('<?= $prefix ?>')"
                        style="display: none;"
                    >
                        Clear
                    </button>
                </div>
                <div class="cover-picker-hint" id="<?= $prefix ?>cover_hint">
                    Select a custom JPG, PNG, or WEBP cover<?= $includeAutoCoverCheckbox ? ', or auto-render from the uploaded book.' : '.' ?>
                </div>
            </div>
        </div>

        <input
            type="file"
            id="<?= $prefix ?>cover"
            name="cover_image"
            accept=".jpg,.jpeg,.png,.webp"
            class="sr-only-file"
            onchange="handleCustomCoverSelect(this, '<?= $prefix ?>')"
        >

        <?php if ($includeAutoCoverCheckbox): ?>
            <label class="cover-checkbox-label" for="<?= $prefix ?>auto_cover">
                <input
                    type="checkbox"
                    id="<?= $prefix ?>auto_cover"
                    name="auto_cover"
                    value="1"
                    checked
                    onchange="handleAutoCoverToggle('<?= $prefix ?>')"
                >
                <span>Render page 1 as the cover thumbnail</span>
            </label>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * Render grouped Subject `<optgroup>/<option>` list (`Subject Name — Campus`) from `subjects`.
 */
function renderSubjectSelectOptions(array $establishedSubjects): void {
    $grouped = [];
    foreach ($establishedSubjects as $s) {
        $camp = trim((string) ($s['campus'] ?? 'Main Campus'));
        if ($camp === '') {
            $camp = 'Main Campus';
        }
        $grouped[$camp][] = $s;
    }

    foreach ($grouped as $campusLabel => $items): ?>
        <optgroup label="<?= htmlspecialchars($campusLabel) ?>">
            <?php foreach ($items as $s): ?>
                <option
                    value="<?= (int) $s['subject_id'] ?>"
                    data-subject-name="<?= htmlspecialchars((string) $s['subject_name']) ?>"
                    data-subject-code="<?= htmlspecialchars((string) ($s['subject_code'] ?? '')) ?>"
                    data-campus="<?= htmlspecialchars((string) $s['campus']) ?>"
                >
                    <?= htmlspecialchars((string) $s['subject_name'] . ' — ' . (string) $s['campus']) ?>
                </option>
            <?php endforeach; ?>
        </optgroup>
    <?php endforeach;
}

/**
 * Render the Upload New E-Book Modal for unified NAS storage (optionally fixed to an established Subject row).
 */
function renderUploadEbookModal(string $modalId = 'uploadModal', array $establishedSubjects = [], ?array $fixedSubject = null): void {
    static $uploadInspectJsEmitted = false;
    $prefix = $fixedSubject !== null ? 'subj_up_' : 'up_';
    $fixedLabel = $fixedSubject !== null
        ? ((string) ($fixedSubject['subject_name'] ?? '') . ' — ' . (string) ($fixedSubject['campus'] ?? 'Main Campus'))
        : '';
    ?>
    <div class="modal-backdrop" id="<?= htmlspecialchars($modalId) ?>">
        <div class="modal-card modal-ebook">
            <div class="modal-header">
                <h3 class="modal-title">
                    <?= $fixedSubject !== null
                        ? 'Add E-Book to ' . htmlspecialchars($fixedLabel)
                        : 'Upload New E-Book to NAS' ?>
                </h3>
                <button type="button" class="modal-close" onclick="closeUploadEbookModal('<?= htmlspecialchars($modalId) ?>', '<?= $prefix ?>')">&times;</button>
            </div>

            <form method="POST" action="ebooks.php" enctype="multipart/form-data" onsubmit="return handleUploadBookSubmit(event, this, '<?= $prefix ?>')">
                <input type="hidden" name="action" value="upload_ebook">
                <input type="hidden" id="<?= $prefix ?>meta_inspected" name="meta_inspected" value="0">
                <input type="hidden" id="<?= $prefix ?>confirm_duplicate" name="confirm_duplicate" value="0">

                <div class="modal-ebook-body">
                    <p style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 1rem; line-height: 1.45;">
                        Selecting an unlocked file auto-reads existing tags. Any metadata you enter below is saved to the catalog database and written directly into the uploaded <code>.pdf</code> or <code>.epub</code> file.
                    </p>

                    <div class="form-group">
                        <label for="<?= $prefix ?>ebook_file" style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
                            <span>E-Book File (<code>.pdf</code> or <code>.epub</code>)</span>
                            <span id="<?= $prefix ?>file_loading_pill" class="upload-loading-pill" style="display: none;">
                                <span class="upload-spinner"></span>
                                <span id="<?= $prefix ?>file_loading_pill_text">Loading file...</span>
                            </span>
                        </label>
                        <input
                            type="file"
                            id="<?= $prefix ?>ebook_file"
                            name="ebook_file"
                            accept=".pdf,.epub"
                            required
                            onchange="inspectUploadEbookFile(this, '<?= $prefix ?>')"
                        >
                        <div id="<?= $prefix ?>meta_status" style="display: none; margin-top: 0.45rem; font-size: 0.78rem; padding: 0.5rem 0.7rem; border-radius: 6px;"></div>
                    </div>

                    <div class="form-group">
                        <label for="<?= $prefix ?>title">Title of Book/Reference <span class="opt">(Auto-filled from file or filename)</span></label>
                        <input type="text" id="<?= $prefix ?>title" name="title" placeholder="e.g. Diversifying the Teaching Profession" oninput="this.dataset.autofilled='0'; scheduleDuplicateCheck('<?= $prefix ?>')">
                    </div>

                    <?php if ($fixedSubject !== null): ?>
                        <input type="hidden" name="subject_id" value="<?= (int) $fixedSubject['subject_id'] ?>">
                        <div class="form-group">
                            <label>Subject &amp; Campus</label>
                            <input
                                type="text"
                                value="<?= htmlspecialchars($fixedLabel) ?>"
                                disabled
                                style="background: #F8FAFC; color: var(--text-muted);"
                            >
                        </div>
                    <?php else: ?>
                        <div class="form-group">
                            <label for="<?= $prefix ?>subject_id">Subject <span class="opt">(Required — includes Campus)</span></label>
                            <select
                                id="<?= $prefix ?>subject_id"
                                name="subject_id"
                                required
                                onchange="this.dataset.autofilled='0'; const mh = document.getElementById('<?= $prefix ?>subject_match_hint'); if (mh && this.value) mh.style.display='none';"
                            >
                                <option value="">-- Select Subject --</option>
                                <?php renderSubjectSelectOptions($establishedSubjects); ?>
                            </select>
                            <?php if (empty($establishedSubjects)): ?>
                                <div style="font-size: 0.76rem; color: var(--danger); margin-top: 0.35rem;">
                                    No subjects added yet. Go to <a href="subjects.php" style="color: var(--primary); font-weight: 600;">Subjects</a> to add one before uploading books.
                                </div>
                            <?php endif; ?>
                            <div id="<?= $prefix ?>subject_match_hint" style="display: none; margin-top: 0.35rem; font-size: 0.76rem; color: #92400E; background: #FFFBEB; border: 1px solid #FDE68A; padding: 0.35rem 0.55rem; border-radius: 6px;"></div>
                        </div>
                    <?php endif; ?>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="<?= $prefix ?>author">Author <span class="opt">(Optional)</span></label>
                            <input type="text" id="<?= $prefix ?>author" name="author" placeholder="e.g. Keane, Elaine" oninput="this.dataset.autofilled='0'; scheduleDuplicateCheck('<?= $prefix ?>')">
                        </div>

                        <div class="form-group">
                            <label for="<?= $prefix ?>publisher">Place of Publication / Publisher <span class="opt">(Optional)</span></label>
                            <input type="text" id="<?= $prefix ?>publisher" name="publisher" placeholder="e.g. Routledge" oninput="this.dataset.autofilled='0'">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="<?= $prefix ?>year_ed">Year Published / Edition <span class="opt">(Optional)</span></label>
                            <input type="text" id="<?= $prefix ?>year_ed" name="year_published_edition" maxlength="100" placeholder="e.g. 2015 or 2015/3E" oninput="this.dataset.autofilled='0'">
                        </div>

                        <div class="form-group">
                            <label for="<?= $prefix ?>language">Language <span class="opt">(Optional)</span></label>
                            <input type="text" id="<?= $prefix ?>language" name="language" maxlength="50" placeholder="e.g. English" oninput="this.dataset.autofilled='0'">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="<?= $prefix ?>isbn">ISBN <span class="opt">(Optional)</span></label>
                            <input type="text" id="<?= $prefix ?>isbn" name="isbn" maxlength="50" placeholder="e.g. 9780446581523" oninput="this.dataset.autofilled='0'; scheduleDuplicateCheck('<?= $prefix ?>')">
                        </div>

                        <div class="form-group">
                            <label for="<?= $prefix ?>tags">Tags <span class="opt">(Optional — comma separated)</span></label>
                            <input type="text" id="<?= $prefix ?>tags" name="tags" maxlength="500" placeholder="e.g. sets, coding, logic" oninput="this.dataset.autofilled='0'">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="<?= $prefix ?>desc">Description <span class="opt">(Optional)</span></label>
                        <textarea id="<?= $prefix ?>desc" name="description" rows="3" placeholder="Brief summary or course reference..." oninput="this.dataset.autofilled='0'"></textarea>
                    </div>

                    <?php renderCoverPortraitControl($prefix, true, 'Cover Image'); ?>

                    <div id="<?= $prefix ?>dup_warning" class="dup-warning-box" style="display: none;"></div>

                    <div id="<?= $prefix ?>submit_status" class="upload-submit-status" style="display: none;"></div>
                </div>

                <div class="modal-ebook-footer">
                    <button type="button" id="<?= $prefix ?>cancel_btn" class="btn btn-secondary" onclick="closeUploadEbookModal('<?= htmlspecialchars($modalId) ?>', '<?= $prefix ?>')">Cancel</button>
                    <button type="submit" id="<?= $prefix ?>submit_btn" class="btn btn-green">Upload &amp; Save</button>
                </div>
            </form>
        </div>
    </div>
    <?php
    if (!$uploadInspectJsEmitted):
        $uploadInspectJsEmitted = true;
        $uploadLimitConfig = getEbookUploadLimitInfo();
        ?>
    <style>
        @keyframes ebookUploadSpin {
            to { transform: rotate(360deg); }
        }
        @keyframes ebookIndeterminateSlide {
            0%   { transform: translateX(-100%); }
            100% { transform: translateX(300%); }
        }
        .upload-spinner {
            display: inline-block;
            width: 0.9em;
            height: 0.9em;
            border: 2px solid currentColor;
            border-right-color: transparent;
            border-radius: 50%;
            animation: ebookUploadSpin 0.7s linear infinite;
            vertical-align: -0.14em;
            flex-shrink: 0;
        }
        .upload-loading-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.12rem 0.5rem;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 600;
            background: #FEF3C7;
            color: #92400E;
            border: 1px solid #FDE68A;
        }
        .upload-status-row {
            display: flex;
            align-items: flex-start;
            gap: 0.45rem;
        }
        .upload-progress-track {
            margin-top: 0.45rem;
            height: 6px;
            width: 100%;
            background: rgba(15, 23, 42, 0.1);
            border-radius: 999px;
            overflow: hidden;
        }
        .upload-progress-fill {
            height: 100%;
            width: 0%;
            background: currentColor;
            border-radius: 999px;
            transition: width 0.15s ease;
        }
        .upload-progress-fill.indeterminate {
            width: 35%;
            animation: ebookIndeterminateSlide 1.2s ease-in-out infinite;
        }
        .upload-submit-status {
            margin-top: 0.95rem;
            padding: 0.55rem 0.75rem;
            border-radius: 8px;
            font-size: 0.78rem;
            background: #EFF6FF;
            border: 1px solid #BFDBFE;
            color: #1E40AF;
        }
        .upload-submit-status.large-warn {
            background: #FFFBEB;
            border-color: #FDE68A;
            color: #92400E;
        }
        .modal-card .btn:disabled {
            opacity: 0.72;
            cursor: not-allowed;
        }
    </style>
    <script>
        const EBOOK_UPLOAD_LIMITS = <?= json_encode($uploadLimitConfig, JSON_UNESCAPED_SLASHES) ?>;

        function formatUploadByteSize(bytes) {
            if (!bytes || bytes <= 0) return '0 B';
            if (bytes >= 1024 * 1024 * 1024) return (bytes / (1024 * 1024 * 1024)).toFixed(2).replace(/\.00$/, '') + ' GB';
            if (bytes >= 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1).replace(/\.0$/, '') + ' MB';
            return Math.max(1, Math.round(bytes / 1024)) + ' KB';
        }

        function setMetaStatusBox(boxEl, kind, text, opts) {
            if (!boxEl) return;
            const styles = {
                info:          { bg: '#EFF6FF', border: '#BFDBFE', color: '#1E40AF' },
                loading:       { bg: '#EFF6FF', border: '#BFDBFE', color: '#1E40AF' },
                large_loading: { bg: '#FFFBEB', border: '#FDE68A', color: '#92400E' },
                success:       { bg: '#ECFDF5', border: '#A7F3D0', color: '#065F46' },
                warning:       { bg: '#FEF2F2', border: '#FECACA', color: '#991B1B' }
            };
            const st = styles[kind] || styles.info;
            const o = opts || {};
            boxEl.style.display = 'block';
            boxEl.style.background = st.bg;
            boxEl.style.border = '1px solid ' + st.border;
            boxEl.style.color = st.color;
            boxEl.innerHTML = '';

            const row = document.createElement('div');
            row.className = 'upload-status-row';
            if (o.spinner) {
                const sp = document.createElement('span');
                sp.className = 'upload-spinner';
                sp.style.marginTop = '0.12rem';
                row.appendChild(sp);
            }
            const msgEl = document.createElement('span');
            msgEl.textContent = text;
            row.appendChild(msgEl);
            boxEl.appendChild(row);

            if (o.progress !== undefined && o.progress !== null) {
                const track = document.createElement('div');
                track.className = 'upload-progress-track';
                const fill = document.createElement('div');
                fill.className = 'upload-progress-fill' + (o.indeterminate ? ' indeterminate' : '');
                if (!o.indeterminate) {
                    fill.style.width = Math.max(0, Math.min(100, Number(o.progress) || 0)) + '%';
                }
                track.appendChild(fill);
                boxEl.appendChild(track);
            }
        }

        function setSelectMatchedValue(selectEl, rawVal) {
            if (!selectEl) return false;
            const target = String(rawVal || '').trim().toLowerCase();
            if (target === '') {
                selectEl.value = '';
                return false;
            }
            const opts = Array.from(selectEl.options || []);
            const found = opts.find(function (o) {
                return o.value.trim().toLowerCase() === target;
            });
            if (found) {
                selectEl.value = found.value;
                return true;
            }
            return false;
        }

        function matchSubjectSelectByMeta(selectEl, subjVal, campusVal) {
            if (!selectEl) return false;
            const sTarget = String(subjVal || '').trim().toLowerCase();
            const cTarget = String(campusVal || '').trim().toLowerCase();
            if (sTarget === '') return false;
            const opts = Array.from(selectEl.options || []).filter(function (o) {
                return o.value !== '';
            });
            // 1. Exact Subject + Campus match
            if (cTarget !== '') {
                const exact = opts.find(function (o) {
                    return (o.getAttribute('data-subject-name') || '').trim().toLowerCase() === sTarget
                        && (o.getAttribute('data-campus') || '').trim().toLowerCase() === cTarget;
                });
                if (exact) {
                    selectEl.value = exact.value;
                    return true;
                }
            }
            // 2. Fallback to Subject match if uniquely determined (or matches Subject Name cleanly)
            const bySubject = opts.filter(function (o) {
                return (o.getAttribute('data-subject-name') || '').trim().toLowerCase() === sTarget;
            });
            if (bySubject.length === 1) {
                selectEl.value = bySubject[0].value;
                return true;
            }
            return false;
        }

        function applyMetadataToInputs(prefix, meta, fallbackTitle, respectManualEdits) {
            const matchHint = document.getElementById(prefix + 'subject_match_hint');
            if (matchHint) {
                matchHint.style.display = 'none';
                matchHint.textContent = '';
            }

            const subjSelect = document.getElementById(prefix + 'subject_id');
            let subjectFilled = false;
            if (subjSelect) {
                const rawSubj = (meta.subject || '').trim();
                const rawCamp = (meta.campus || '').trim();
                if (respectManualEdits) {
                    const isEmpty = subjSelect.value.trim() === '';
                    const wasAuto = subjSelect.dataset.autofilled === '1';
                    if (isEmpty || wasAuto) {
                        if (rawSubj !== '' && matchSubjectSelectByMeta(subjSelect, rawSubj, rawCamp)) {
                            subjSelect.dataset.autofilled = '1';
                            subjectFilled = true;
                        } else {
                            if (wasAuto) {
                                subjSelect.value = '';
                                subjSelect.dataset.autofilled = '1';
                            }
                            if (rawSubj !== '' && matchHint) {
                                matchHint.textContent = 'Embedded tag "' + rawSubj + (rawCamp ? (' — ' + rawCamp) : '') + '" is not in your established Subjects list yet. Pick a Subject above or add it on the Subjects page.';
                                matchHint.style.display = 'block';
                            }
                        }
                    }
                } else if (rawSubj !== '' && matchSubjectSelectByMeta(subjSelect, rawSubj, rawCamp)) {
                    subjectFilled = true;
                }
            }

            const map = [
                ['title',                  (meta.title && meta.title.trim()) ? meta.title : (fallbackTitle || '')],
                ['author',                 meta.author || ''],
                ['publisher',              meta.publisher || ''],
                ['year_ed',                meta.year_published_edition || ''],
                ['language',               meta.language || ''],
                ['isbn',                   meta.isbn || ''],
                ['tags',                   meta.tags || ''],
                ['desc',                   meta.description || '']
            ];
            let filled = subjectFilled ? 1 : 0;
            map.forEach(([suffix, val]) => {
                const el = document.getElementById(prefix + suffix);
                if (!el) return;
                const isSelect = el.tagName === 'SELECT';
                if (respectManualEdits) {
                    const isEmpty = el.value.trim() === '';
                    const wasAuto = el.dataset.autofilled === '1';
                    if (!isEmpty && !wasAuto) return;
                    if (val !== '') {
                        if (isSelect) {
                            if (setSelectMatchedValue(el, val)) {
                                el.dataset.autofilled = '1';
                                filled++;
                            } else if (wasAuto) {
                                el.value = '';
                                el.dataset.autofilled = '1';
                            }
                        } else {
                            el.value = val;
                            el.dataset.autofilled = '1';
                            filled++;
                        }
                    } else if (wasAuto) {
                        el.value = '';
                        el.dataset.autofilled = '1';
                    }
                } else if (val !== '') {
                    if (isSelect) {
                        if (setSelectMatchedValue(el, val)) {
                            filled++;
                        }
                    } else {
                        el.value = val;
                        filled++;
                    }
                }
            });
            return filled;
        }

        window.__coverPickerState = window.__coverPickerState || {};
        function getCoverState(prefix) {
            if (!window.__coverPickerState[prefix]) {
                window.__coverPickerState[prefix] = {
                    bookFile: null,
                    renderedDataUrl: '',
                    epubPreviewDataUrl: '',
                    customDataUrl: '',
                    renderToken: 0,
                    baseCoverUrl: ''
                };
            }
            return window.__coverPickerState[prefix];
        }

        function setCoverPortraitPreview(prefix, imgUrl, hintText, showClear) {
            const box         = document.getElementById(prefix + 'cover_portrait');
            const img         = document.getElementById(prefix + 'cover_preview_img');
            const placeholder = document.getElementById(prefix + 'cover_placeholder');
            const hint        = document.getElementById(prefix + 'cover_hint');
            const clearBtn    = document.getElementById(prefix + 'cover_clear_btn');

            if (box) box.classList.toggle('has-preview', !!imgUrl);
            if (img && placeholder) {
                if (imgUrl) {
                    img.src = imgUrl;
                    img.style.display = 'block';
                    placeholder.style.display = 'none';
                } else {
                    img.removeAttribute('src');
                    img.style.display = 'none';
                    placeholder.style.display = 'flex';
                }
            }
            if (hint && hintText !== undefined) hint.textContent = hintText;
            if (clearBtn) clearBtn.style.display = showClear ? 'inline-flex' : 'none';
        }

        function refreshAutoCoverDisplay(prefix) {
            const state      = getCoverState(prefix);
            const hiddenData = document.getElementById(prefix + 'rendered_cover_data');
            const autoCb     = document.getElementById(prefix + 'auto_cover');

            if (state.customDataUrl) {
                if (hiddenData) hiddenData.value = '';
                setCoverPortraitPreview(prefix, state.customDataUrl, 'Custom cover image selected.', true);
                return;
            }

            if (autoCb && !autoCb.checked) {
                if (hiddenData) hiddenData.value = '';
                setCoverPortraitPreview(prefix, '', 'Auto-cover disabled. Click portrait to upload an image or leave empty.', false);
                return;
            }

            if (state.renderedDataUrl) {
                if (hiddenData) hiddenData.value = state.renderedDataUrl;
                setCoverPortraitPreview(prefix, state.renderedDataUrl, 'Rendered Page 1 as cover thumbnail (optional).', true);
                return;
            }

            if (state.epubPreviewDataUrl) {
                if (hiddenData) hiddenData.value = '';
                setCoverPortraitPreview(prefix, state.epubPreviewDataUrl, 'Extracted cover from EPUB (optional).', true);
                return;
            }

            if (hiddenData) hiddenData.value = '';
            setCoverPortraitPreview(prefix, '', 'Select a custom JPG, PNG, or WEBP cover, or auto-render from the uploaded book.', false);
        }

        function handleCustomCoverSelect(inputEl, prefix) {
            const state = getCoverState(prefix);
            const file  = inputEl.files && inputEl.files[0];
            const matchHint = document.getElementById(prefix + 'subject_match_hint');
            if (matchHint) {
                matchHint.style.display = 'none';
                matchHint.textContent = '';
            }
            if (!file) {
                state.customDataUrl = '';
                if (prefix === 'ed_') {
                    setCoverPortraitPreview('ed_', state.baseCoverUrl || '', state.baseCoverUrl ? 'Current cover image — click portrait to replace.' : 'No cover image yet. Click portrait to upload one.', false);
                } else {
                    refreshAutoCoverDisplay(prefix);
                }
                return;
            }
            const reader = new FileReader();
            reader.onload = function (ev) {
                state.customDataUrl = String(ev.target && ev.target.result ? ev.target.result : '');
                if (prefix === 'ed_') {
                    setCoverPortraitPreview('ed_', state.customDataUrl, 'New cover selected: ' + file.name, true);
                } else {
                    refreshAutoCoverDisplay(prefix);
                }
            };
            reader.readAsDataURL(file);
        }

        function clearCoverSelection(prefix) {
            const state     = getCoverState(prefix);
            const fileInput = document.getElementById(prefix + 'cover');
            const autoCb    = document.getElementById(prefix + 'auto_cover');

            if (state.customDataUrl) {
                state.customDataUrl = '';
                if (fileInput) fileInput.value = '';
                if (prefix === 'ed_') {
                    setCoverPortraitPreview('ed_', state.baseCoverUrl || '', state.baseCoverUrl ? 'Current cover image — click portrait to replace.' : 'No cover image yet. Click portrait to upload one.', false);
                } else {
                    refreshAutoCoverDisplay(prefix);
                }
                return;
            }

            if (autoCb && autoCb.checked) {
                autoCb.checked = false;
                refreshAutoCoverDisplay(prefix);
            }
        }

        function handleAutoCoverToggle(prefix) {
            const state  = getCoverState(prefix);
            const autoCb = document.getElementById(prefix + 'auto_cover');
            if (!autoCb) return;

            if (autoCb.checked && !state.customDataUrl && state.bookFile && /\.pdf$/i.test(state.bookFile.name) && !state.renderedDataUrl) {
                renderPdfPage1Thumbnail(state.bookFile, prefix);
            } else {
                refreshAutoCoverDisplay(prefix);
            }
        }

        function ensurePdfJsLoaded() {
            if (window.pdfjsLib) {
                if (window.pdfjsLib.GlobalWorkerOptions && !window.pdfjsLib.GlobalWorkerOptions.workerSrc) {
                    window.pdfjsLib.GlobalWorkerOptions.workerSrc = '../assets/js/vendor/pdf.worker.min.js';
                }
                return Promise.resolve(window.pdfjsLib);
            }
            if (window.__pdfJsLoadPromise) return window.__pdfJsLoadPromise;
            window.__pdfJsLoadPromise = new Promise(function (resolve, reject) {
                const s = document.createElement('script');
                s.src = '../assets/js/vendor/pdf.min.js';
                s.onload = function () {
                    if (window.pdfjsLib && window.pdfjsLib.GlobalWorkerOptions) {
                        window.pdfjsLib.GlobalWorkerOptions.workerSrc = '../assets/js/vendor/pdf.worker.min.js';
                    }
                    resolve(window.pdfjsLib);
                };
                s.onerror = function () {
                    reject(new Error('Could not load PDF renderer library.'));
                };
                document.head.appendChild(s);
            });
            return window.__pdfJsLoadPromise;
        }

        async function renderPdfPage1Thumbnail(file, prefix) {
            const state  = getCoverState(prefix);
            const autoCb = document.getElementById(prefix + 'auto_cover');
            const myToken = ++state.renderToken;
            if (!file || !/\.pdf$/i.test(file.name) || (autoCb && !autoCb.checked)) {
                return;
            }

            const hint = document.getElementById(prefix + 'cover_hint');
            if (hint && !state.customDataUrl) {
                hint.textContent = 'Rendering Page 1 as cover thumbnail...';
            }

            let blobUrl = '';
            let loadingTask = null;
            try {
                const pdfLib = await ensurePdfJsLoaded();
                blobUrl = URL.createObjectURL(file);
                loadingTask = pdfLib.getDocument({ url: blobUrl });
                const pdf = await loadingTask.promise;
                const page = await pdf.getPage(1);

                const baseViewport = page.getViewport({ scale: 1 });
                const targetWidth = 420;
                const scale = Math.max(0.4, Math.min(2.0, targetWidth / Math.max(1, baseViewport.width)));
                const viewport = page.getViewport({ scale: scale });

                const canvas = document.createElement('canvas');
                canvas.width = Math.round(viewport.width);
                canvas.height = Math.round(viewport.height);
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#FFFFFF';
                ctx.fillRect(0, 0, canvas.width, canvas.height);

                await page.render({ canvasContext: ctx, viewport: viewport }).promise;
                const dataUrl = canvas.toDataURL('image/jpeg', 0.86);

                if (state.renderToken !== myToken || isLockedBook(prefix)) return;
                state.renderedDataUrl = dataUrl;
                refreshAutoCoverDisplay(prefix);
            } catch (err) {
                if (state.renderToken !== myToken) return;
                state.renderedDataUrl = '';
                const isPasswordErr = !!(err && (err.name === 'PasswordException' || /password/i.test(String(err.message || ''))));
                if (isPasswordErr) {
                    const pwdMsg = 'This e-book requires a password and is not accepted right now.';
                    markLockedBook(prefix, pwdMsg, true);
                    refreshAutoCoverDisplay(prefix);
                    if (hint && !state.customDataUrl) {
                        hint.textContent = 'Password-protected e-books are not accepted.';
                    }
                    return;
                }
                if (hint && !state.customDataUrl) {
                    hint.textContent = 'Could not render Page 1 thumbnail (file may be encrypted or non-standard). You can still upload a cover manually.';
                }
            } finally {
                if (loadingTask && typeof loadingTask.destroy === 'function') {
                    try { await loadingTask.destroy(); } catch (e) {}
                }
                if (blobUrl) URL.revokeObjectURL(blobUrl);
            }
        }

        window.__lockedBookState = window.__lockedBookState || {};
        function getLockedState(prefix) {
            if (!window.__lockedBookState[prefix]) {
                window.__lockedBookState[prefix] = { locked: false, message: '', inspectPromise: null, xhr: null, inspectToken: 0, submitting: false };
            }
            return window.__lockedBookState[prefix];
        }
        function isLockedBook(prefix) {
            return !!getLockedState(prefix).locked;
        }
        function markLockedBook(prefix, message, notifyToast) {
            const ls = getLockedState(prefix);
            const alreadyLocked = ls.locked;
            ls.locked = true;
            ls.message = message || 'This e-book requires a password and is not accepted right now.';
            const statusBox = document.getElementById(prefix + 'meta_status');
            if (statusBox) {
                setMetaStatusBox(statusBox, 'warning', ls.message);
            }
            if (notifyToast && !alreadyLocked && typeof Toast !== 'undefined' && typeof Toast.warning === 'function') {
                Toast.warning(ls.message, { title: 'Password Required' });
            }
        }
        function clearLockedBook(prefix) {
            const ls = getLockedState(prefix);
            ls.locked = false;
            ls.message = '';
        }

        function setUploadButtonContent(btnEl, loading, labelText) {
            if (!btnEl) return;
            btnEl.innerHTML = '';
            if (loading) {
                const sp = document.createElement('span');
                sp.className = 'upload-spinner';
                sp.style.marginRight = '0.4rem';
                btnEl.appendChild(sp);
            }
            btnEl.appendChild(document.createTextNode(labelText));
        }

        function setFileInspectLoading(prefix, isLoading, pillLabel) {
            const ls        = getLockedState(prefix);
            const pillEl    = document.getElementById(prefix + 'file_loading_pill');
            const pillTxtEl = document.getElementById(prefix + 'file_loading_pill_text');
            const submitBtn = document.getElementById(prefix + 'submit_btn');

            if (pillEl) {
                pillEl.style.display = isLoading ? 'inline-flex' : 'none';
            }
            if (pillTxtEl && pillLabel) {
                pillTxtEl.textContent = pillLabel;
            }
            if (submitBtn && !ls.submitting) {
                submitBtn.disabled = !!isLoading;
                setUploadButtonContent(submitBtn, !!isLoading, isLoading ? 'Reading File Tags...' : 'Upload & Save');
            }
        }

        function setSubmitLoadingState(prefix, isSubmitting, file) {
            const ls        = getLockedState(prefix);
            const submitBtn = document.getElementById(prefix + 'submit_btn');
            const cancelBtn = document.getElementById(prefix + 'cancel_btn');
            const boxEl     = document.getElementById(prefix + 'submit_status');

            ls.submitting = !!isSubmitting;
            if (submitBtn) {
                submitBtn.disabled = !!isSubmitting;
                setUploadButtonContent(submitBtn, !!isSubmitting, isSubmitting ? 'Uploading & Saving...' : 'Upload & Save');
            }
            if (cancelBtn) {
                cancelBtn.disabled = !!isSubmitting;
            }
            if (!boxEl) return;

            if (!isSubmitting) {
                boxEl.style.display = 'none';
                boxEl.innerHTML = '';
                boxEl.classList.remove('large-warn');
                return;
            }

            const isLarge = !!(file && file.size >= EBOOK_UPLOAD_LIMITS.large_warn_bytes);
            boxEl.classList.toggle('large-warn', isLarge);
            boxEl.style.display = 'block';
            boxEl.innerHTML = '';

            const row = document.createElement('div');
            row.className = 'upload-status-row';
            const sp = document.createElement('span');
            sp.className = 'upload-spinner';
            sp.style.marginTop = '0.12rem';
            row.appendChild(sp);

            const txt = document.createElement('span');
            txt.textContent = isLarge
                ? ('Uploading large book (' + formatUploadByteSize(file.size) + ') & saving to NAS... Large books usually take longer to upload. Please keep this page open.')
                : 'Uploading e-book and saving metadata to NAS... Please wait.';
            row.appendChild(txt);
            boxEl.appendChild(row);

            const track = document.createElement('div');
            track.className = 'upload-progress-track';
            const fill = document.createElement('div');
            fill.className = 'upload-progress-fill indeterminate';
            track.appendChild(fill);
            boxEl.appendChild(track);
        }

        function closeUploadEbookModal(modalId, prefix) {
            const ls = getLockedState(prefix);
            if (ls.submitting) {
                return;
            }
            if (ls.xhr) {
                try { ls.xhr.abort(); } catch (e) {}
                ls.xhr = null;
            }
            ls.inspectToken++;
            ls.inspectPromise = null;
            setFileInspectLoading(prefix, false, '');
            const modalEl = document.getElementById(modalId);
            if (modalEl) {
                modalEl.classList.remove('open');
            }
        }

        window.addEventListener('pageshow', function (ev) {
            if (ev && ev.persisted && window.__lockedBookState) {
                Object.keys(window.__lockedBookState).forEach(function (pfx) {
                    setSubmitLoadingState(pfx, false, null);
                    setFileInspectLoading(pfx, false, '');
                });
            }
        });

        window.__dupCheckState = window.__dupCheckState || {};
        function getDupState(prefix) {
            if (!window.__dupCheckState[prefix]) {
                window.__dupCheckState[prefix] = { timer: null, list: [] };
            }
            return window.__dupCheckState[prefix];
        }

        function formatDuplicateReasonLabel(reasonsStr) {
            const parts = String(reasonsStr || '')
                .split(',')
                .map(function (part) {
                    return part.trim().replace(/^Same\s+/i, '');
                })
                .filter(Boolean);
            return parts.length > 0 ? parts.join(', ') : 'Match';
        }

        function buildDuplicateWarningBoxElement(dups) {
            const panel = document.createElement('div');
            panel.className = 'dup-warning-box';

            const heading = document.createElement('strong');
            heading.className = 'dup-warning-heading';
            heading.textContent = dups.length > 1
                ? ('Duplicate found (' + dups.length + ' matches)')
                : 'Duplicate found';
            panel.appendChild(heading);

            const ul = document.createElement('ul');
            ul.className = 'dup-warning-list';
            dups.forEach(function (d) {
                const li = document.createElement('li');

                const label = document.createElement('span');
                label.className = 'dup-reason-label';
                label.textContent = formatDuplicateReasonLabel(d.reasons) + ':';
                li.appendChild(label);

                const titleEl = document.createElement('span');
                titleEl.className = 'dup-match-title';
                titleEl.textContent = d.title || 'Untitled';
                li.appendChild(titleEl);

                const metaText = [d.subject || '', d.status === 'archived' ? 'Archived' : 'Active']
                    .filter(Boolean)
                    .join(' • ');
                if (metaText) {
                    const meta = document.createElement('span');
                    meta.className = 'dup-match-meta';
                    meta.textContent = '(' + metaText + ')';
                    li.appendChild(meta);
                }
                ul.appendChild(li);
            });
            panel.appendChild(ul);
            return panel;
        }

        function renderDuplicateWarningBox(prefix, dups) {
            const box = document.getElementById(prefix + 'dup_warning');
            const st  = getDupState(prefix);
            st.list = Array.isArray(dups) ? dups : [];
            if (!box) return;

            box.innerHTML = '';
            if (st.list.length === 0) {
                box.style.display = 'none';
                box.className = 'dup-warning-box';
                return;
            }

            const built = buildDuplicateWarningBoxElement(st.list);
            while (built.firstChild) {
                box.appendChild(built.firstChild);
            }
            box.style.display = 'block';
        }

        async function checkUploadDuplicates(prefix) {
            const titleEl   = document.getElementById(prefix + 'title');
            const authorEl  = document.getElementById(prefix + 'author');
            const isbnEl    = document.getElementById(prefix + 'isbn');
            const fileEl    = document.getElementById(prefix + 'ebook_file');
            const ebookIdEl = document.getElementById(prefix + 'ebook_id');

            const title     = titleEl ? titleEl.value.trim() : '';
            const author    = authorEl ? authorEl.value.trim() : '';
            const isbn      = isbnEl ? isbnEl.value.trim() : '';
            const filename  = (fileEl && fileEl.files && fileEl.files[0]) ? fileEl.files[0].name : '';
            const excludeId = ebookIdEl ? ebookIdEl.value.trim() : '';

            if (!title && !isbn && !filename) {
                renderDuplicateWarningBox(prefix, []);
                return [];
            }

            try {
                const fd = new FormData();
                fd.append('action', 'check_duplicate_ebook');
                fd.append('title', title);
                fd.append('author', author);
                fd.append('isbn', isbn);
                fd.append('filename', filename);
                if (excludeId) {
                    fd.append('exclude_ebook_id', excludeId);
                }
                const res = await fetch('ebooks.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd
                });
                const data = await res.json();
                const list = (data && data.ok && Array.isArray(data.duplicates)) ? data.duplicates : [];
                renderDuplicateWarningBox(prefix, list);
                return list;
            } catch (err) {
                return getDupState(prefix).list || [];
            }
        }

        function scheduleDuplicateCheck(prefix) {
            const confirmEl = document.getElementById(prefix + 'confirm_duplicate');
            if (confirmEl) confirmEl.value = '0';
            const st = getDupState(prefix);
            if (st.timer) clearTimeout(st.timer);
            st.timer = setTimeout(function () {
                checkUploadDuplicates(prefix);
            }, 280);
        }

        async function confirmDuplicateAction(dups, confirmLabel) {
            if (typeof Toast !== 'undefined' && typeof Toast.confirm === 'function') {
                return Toast.confirm({
                    title: 'Possible Duplicate Book',
                    content: buildDuplicateWarningBoxElement(dups),
                    message: 'Proceed anyway?',
                    confirmText: confirmLabel || 'Save Anyway',
                    cancelText: 'Cancel',
                    danger: false,
                    wide: true
                });
            }
            const lines = dups.map(function (d) {
                return '- ' + formatDuplicateReasonLabel(d.reasons) + ': ' + (d.title || 'Untitled');
            });
            return window.confirm('Duplicate found\n' + lines.join('\n') + '\n\nProceed anyway?');
        }

        async function handleUploadBookSubmit(event, form, prefix) {
            const fileEl = document.getElementById(prefix + 'ebook_file');
            const selectedFile = (fileEl && fileEl.files && fileEl.files[0]) ? fileEl.files[0] : null;
            if (selectedFile && EBOOK_UPLOAD_LIMITS.max_bytes > 0 && selectedFile.size > EBOOK_UPLOAD_LIMITS.max_bytes) {
                event.preventDefault();
                const overMsg = 'File size (' + formatUploadByteSize(selectedFile.size) + ') exceeds the server HTTP upload limit (' + EBOOK_UPLOAD_LIMITS.max_label + '). Copy files this large directly into the NAS storage folder to auto-import.';
                if (typeof Toast !== 'undefined' && typeof Toast.error === 'function') {
                    Toast.error(overMsg, { title: 'File Too Large' });
                } else {
                    window.alert(overMsg);
                }
                return false;
            }

            const confirmEl = document.getElementById(prefix + 'confirm_duplicate');
            if (confirmEl && confirmEl.value === '1' && !isLockedBook(prefix)) {
                setSubmitLoadingState(prefix, true, selectedFile);
                return true;
            }

            event.preventDefault();

            const ls = getLockedState(prefix);
            if (ls.inspectPromise) {
                try { await ls.inspectPromise; } catch (e) {}
            }

            if (isLockedBook(prefix)) {
                const rejectMsg = ls.message || 'This e-book requires a password and is not accepted right now.';
                if (typeof Toast !== 'undefined' && typeof Toast.error === 'function') {
                    Toast.error(rejectMsg, { title: 'Upload Rejected' });
                } else {
                    window.alert(rejectMsg);
                }
                const statusBox = document.getElementById(prefix + 'meta_status');
                if (statusBox && typeof statusBox.scrollIntoView === 'function') {
                    statusBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                return false;
            }

            if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
                return false;
            }

            const submitBtn = document.getElementById(prefix + 'submit_btn');
            if (submitBtn) {
                submitBtn.disabled = true;
                setUploadButtonContent(submitBtn, true, 'Checking Catalog...');
            }

            const dups = await checkUploadDuplicates(prefix);
            if (!dups || dups.length === 0) {
                if (confirmEl) confirmEl.value = '1';
                setSubmitLoadingState(prefix, true, selectedFile);
                form.submit();
                return true;
            }

            if (submitBtn) {
                submitBtn.disabled = false;
                setUploadButtonContent(submitBtn, false, 'Upload & Save');
            }

            if (await confirmDuplicateAction(dups, 'Upload Anyway')) {
                if (confirmEl) confirmEl.value = '1';
                setSubmitLoadingState(prefix, true, selectedFile);
                form.submit();
            }
            return false;
        }

        function uploadInspectXhr(file, onProgress) {
            const fd = new FormData();
            fd.append('action', 'inspect_ebook_metadata');
            fd.append('ebook_file', file);

            const xhr = new XMLHttpRequest();
            const promise = new Promise(function (resolve, reject) {
                xhr.open('POST', 'ebooks.php', true);
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                xhr.upload.onprogress = function (ev) {
                    if (typeof onProgress === 'function' && ev.lengthComputable && ev.total > 0) {
                        onProgress(ev.loaded, ev.total);
                    }
                };
                xhr.onload = function () {
                    if (xhr.status >= 200 && xhr.status < 300) {
                        try {
                            resolve(JSON.parse(xhr.responseText));
                        } catch (e) {
                            reject(e);
                        }
                    } else {
                        reject(new Error('HTTP ' + xhr.status));
                    }
                };
                xhr.onerror = function () {
                    reject(new Error('Network error during metadata read'));
                };
                xhr.onabort = function () {
                    const abortErr = new Error('Inspection aborted');
                    abortErr.name = 'AbortError';
                    reject(abortErr);
                };
                xhr.send(fd);
            });

            return { xhr: xhr, promise: promise };
        }

        async function inspectUploadEbookFile(inputEl, prefix) {
            const file = inputEl.files && inputEl.files[0];
            const statusBox = document.getElementById(prefix + 'meta_status');
            const inspectedEl = document.getElementById(prefix + 'meta_inspected');
            const confirmEl = document.getElementById(prefix + 'confirm_duplicate');
            const hint = document.getElementById(prefix + 'cover_hint');
            const state = getCoverState(prefix);
            const ls = getLockedState(prefix);

            if (ls.xhr) {
                try { ls.xhr.abort(); } catch (e) {}
                ls.xhr = null;
            }
            const inspectToken = ++ls.inspectToken;

            state.bookFile = file || null;
            state.renderedDataUrl = '';
            state.epubPreviewDataUrl = '';
            state.renderToken++;
            clearLockedBook(prefix);
            ls.inspectPromise = null;
            setFileInspectLoading(prefix, false, '');

            if (confirmEl) confirmEl.value = '0';
            if (inspectedEl) inspectedEl.value = '0';
            const matchHint = document.getElementById(prefix + 'subject_match_hint');
            if (matchHint) {
                matchHint.style.display = 'none';
                matchHint.textContent = '';
            }
            if (!file) {
                if (statusBox) statusBox.style.display = 'none';
                renderDuplicateWarningBox(prefix, []);
                refreshAutoCoverDisplay(prefix);
                return;
            }

            const baseTitle = file.name.replace(/\.[^.]+$/, '').replace(/[_]+/g, ' ').replace(/\s+/g, ' ').trim();
            const isOverServerLimit = (EBOOK_UPLOAD_LIMITS.max_bytes > 0 && file.size > EBOOK_UPLOAD_LIMITS.max_bytes);
            if (isOverServerLimit) {
                applyMetadataToInputs(prefix, {}, baseTitle, true);
                refreshAutoCoverDisplay(prefix);
                setMetaStatusBox(
                    statusBox,
                    'warning',
                    'File size (' + formatUploadByteSize(file.size) + ') exceeds the server HTTP upload limit (' + EBOOK_UPLOAD_LIMITS.max_label + '). Copy files this large directly into the NAS storage folder to auto-import with metadata.'
                );
                return;
            }

            const isPdf = /\.pdf$/i.test(file.name);
            const autoCb = document.getElementById(prefix + 'auto_cover');
            if (isPdf && autoCb && autoCb.checked) {
                if (file.size <= EBOOK_UPLOAD_LIMITS.cover_bytes) {
                    renderPdfPage1Thumbnail(file, prefix);
                } else {
                    refreshAutoCoverDisplay(prefix);
                    if (hint && !state.customDataUrl) {
                        hint.textContent = 'Large PDF (> 512 MB): Browser Page 1 preview skipped; upload a cover manually if needed.';
                    }
                }
            } else {
                refreshAutoCoverDisplay(prefix);
            }

            const isLargeFile = (file.size >= EBOOK_UPLOAD_LIMITS.large_warn_bytes);
            const sizeText    = formatUploadByteSize(file.size);
            const boxKind     = isLargeFile ? 'large_loading' : 'loading';
            const initialMsg  = isLargeFile
                ? ('Large book (' + sizeText + ') — reading embedded metadata... Large books usually take longer to load.')
                : ('Reading PDF/EPUB metadata (' + sizeText + ')...');

            setFileInspectLoading(prefix, true, isLargeFile ? 'Loading large file...' : 'Reading tags...');
            setMetaStatusBox(statusBox, boxKind, initialMsg, {
                spinner: true,
                progress: 0,
                indeterminate: !isLargeFile
            });

            const req = uploadInspectXhr(file, function (loaded, total) {
                if (ls.inspectToken !== inspectToken) return;
                const pct = Math.round((loaded / total) * 100);
                setFileInspectLoading(
                    prefix,
                    true,
                    pct < 100 ? ('Reading file (' + pct + '%)...') : 'Extracting tags...'
                );
                if (pct < 100) {
                    const msg = isLargeFile
                        ? ('Large book (' + sizeText + ') — loading ' + pct + '% (' + formatUploadByteSize(loaded) + ' / ' + sizeText + ')... Large books usually take longer to load.')
                        : ('Reading PDF/EPUB metadata (' + pct + '%)...');
                    setMetaStatusBox(statusBox, boxKind, msg, {
                        spinner: true,
                        progress: pct,
                        indeterminate: false
                    });
                } else {
                    const msg = isLargeFile
                        ? ('Large book (' + sizeText + ') — extracting embedded tags on server... Large books usually take longer to load.')
                        : 'Extracting embedded tags on server...';
                    setMetaStatusBox(statusBox, boxKind, msg, {
                        spinner: true,
                        progress: 100,
                        indeterminate: true
                    });
                }
            });

            ls.xhr = req.xhr;
            const doInspect = (async function () {
                const data = await req.promise;
                if (ls.inspectToken !== inspectToken) return;
                if (!data.ok) {
                    setMetaStatusBox(statusBox, 'warning', data.message || 'Unable to read metadata from this file.');
                    return;
                }
                if (data.locked) {
                    state.renderToken++;
                    state.renderedDataUrl = '';
                    state.epubPreviewDataUrl = '';
                    markLockedBook(prefix, data.message, true);
                    renderDuplicateWarningBox(prefix, []);
                    refreshAutoCoverDisplay(prefix);
                    if (hint && !state.customDataUrl) {
                        hint.textContent = 'Password-protected e-books are not accepted.';
                    }
                    return;
                }
                applyMetadataToInputs(prefix, data.metadata || {}, data.fallback_title || baseTitle, true);
                renderDuplicateWarningBox(prefix, data.duplicates || []);
                if (data.cover_preview) {
                    state.epubPreviewDataUrl = data.cover_preview;
                }
                refreshAutoCoverDisplay(prefix);
                if (inspectedEl) inspectedEl.value = '1';
                setMetaStatusBox(statusBox, 'success', data.message);
            })();
            ls.inspectPromise = doInspect;
            try {
                await doInspect;
            } catch (err) {
                if (ls.inspectToken !== inspectToken || (err && err.name === 'AbortError')) {
                    return;
                }
                console.error(err);
                if (!isLockedBook(prefix)) {
                    applyMetadataToInputs(prefix, {}, baseTitle, true);
                    checkUploadDuplicates(prefix);
                    setMetaStatusBox(statusBox, 'info', 'Could not preview embedded tags; Title pre-filled from filename and server will extract metadata upon upload.');
                }
            } finally {
                if (ls.inspectToken === inspectToken) {
                    ls.xhr = null;
                    if (ls.inspectPromise === doInspect) {
                        ls.inspectPromise = null;
                    }
                    setFileInspectLoading(prefix, false, '');
                }
            }
        }
    </script>
        <?php
    endif;
}

/**
 * Render the shared Edit E-Book Metadata Modal and its JS opener.
 */
function renderEditEbookModal(array $establishedSubjects = []): void {
    ?>
    <div class="modal-backdrop" id="editBookModal">
        <div class="modal-card modal-ebook">
            <div class="modal-header">
                <h3 class="modal-title">Edit E-Book Metadata</h3>
                <button type="button" class="modal-close" onclick="document.getElementById('editBookModal').classList.remove('open')">&times;</button>
            </div>

            <form method="POST" action="ebooks.php" enctype="multipart/form-data" onsubmit="return handleEditBookSubmit(event, this)">
                <input type="hidden" name="action" value="edit_ebook">
                <input type="hidden" id="ed_ebook_id" name="ebook_id" value="">
                <input type="hidden" id="ed_confirm_duplicate" name="confirm_duplicate" value="0">

                <div class="modal-ebook-body">
                    <div class="form-group">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.35rem;">
                            <label style="margin: 0;">File Path (NAS)</label>
                            <button type="button" class="btn btn-sm btn-secondary" id="ed_read_meta_btn" onclick="readExistingBookFileMetadata()" style="padding: 0.22rem 0.65rem; font-size: 0.74rem;">
                                Auto-Read from File
                            </button>
                        </div>
                        <input type="text" id="ed_file_path" disabled style="background: #F8FAFC; color: var(--text-muted); font-size: 0.82rem;">
                        <div id="ed_meta_status" style="display: none; margin-top: 0.45rem; font-size: 0.78rem; padding: 0.45rem 0.65rem; border-radius: 6px;"></div>
                    </div>

                    <div class="form-group">
                        <label for="ed_title">Title of Book/Reference</label>
                        <input type="text" id="ed_title" name="title" required oninput="scheduleDuplicateCheck('ed_')">
                    </div>

                    <div class="form-group">
                        <label for="ed_subject_id">Subject <span class="opt">(Required — includes Campus)</span></label>
                        <select id="ed_subject_id" name="subject_id" required>
                            <option value="">-- Select Subject --</option>
                            <?php renderSubjectSelectOptions($establishedSubjects); ?>
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="ed_author">Author <span class="opt">(Optional)</span></label>
                            <input type="text" id="ed_author" name="author" oninput="scheduleDuplicateCheck('ed_')">
                        </div>

                        <div class="form-group">
                            <label for="ed_publisher">Place of Publication / Publisher <span class="opt">(Optional)</span></label>
                            <input type="text" id="ed_publisher" name="publisher">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="ed_year_ed">Year Published / Edition <span class="opt">(Optional)</span></label>
                            <input type="text" id="ed_year_ed" name="year_published_edition" maxlength="100" placeholder="e.g. 2015 or 2015/3E">
                        </div>

                        <div class="form-group">
                            <label for="ed_language">Language <span class="opt">(Optional)</span></label>
                            <input type="text" id="ed_language" name="language" maxlength="50" placeholder="e.g. English">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="ed_isbn">ISBN <span class="opt">(Optional)</span></label>
                            <input type="text" id="ed_isbn" name="isbn" maxlength="50" placeholder="e.g. 9780446581523" oninput="scheduleDuplicateCheck('ed_')">
                        </div>

                        <div class="form-group">
                            <label for="ed_tags">Tags <span class="opt">(Optional — comma separated)</span></label>
                            <input type="text" id="ed_tags" name="tags" maxlength="500" placeholder="e.g. sets, coding, logic">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="ed_desc">Description <span class="opt">(Optional)</span></label>
                        <textarea id="ed_desc" name="description" rows="3"></textarea>
                    </div>

                    <?php renderCoverPortraitControl('ed_', false, 'Replace Cover Image'); ?>

                    <div id="ed_dup_warning" class="dup-warning-box" style="display: none;"></div>
                </div>

                <div class="modal-ebook-footer">
                    <button type="button" class="btn btn-secondary" onclick="document.getElementById('editBookModal').classList.remove('open')">Cancel</button>
                    <button type="submit" id="ed_submit_btn" class="btn btn-green">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openEditBookModal(book) {
            document.getElementById('ed_ebook_id').value = book.ebook_id || '';
            document.getElementById('ed_confirm_duplicate').value = '0';
            document.getElementById('ed_title').value = book.title || '';
            const edSubjSel = document.getElementById('ed_subject_id');
            if (edSubjSel) {
                edSubjSel.value = book.subject_id ? String(book.subject_id) : '';
                if (!edSubjSel.value && book.subject) {
                    matchSubjectSelectByMeta(edSubjSel, book.subject, book.campus || '');
                }
            }
            document.getElementById('ed_author').value = book.author || '';
            document.getElementById('ed_publisher').value = book.publisher || '';
            document.getElementById('ed_year_ed').value = book.year_published_edition || '';
            document.getElementById('ed_language').value = book.language || '';
            document.getElementById('ed_isbn').value = book.isbn || '';
            document.getElementById('ed_tags').value = book.tags || '';
            document.getElementById('ed_desc').value = book.description || '';
            document.getElementById('ed_file_path').value = book.file_path || '';
            const st = document.getElementById('ed_meta_status');
            if (st) st.style.display = 'none';
            const edState = getCoverState('ed_');
            edState.customDataUrl = '';
            edState.baseCoverUrl = book.cover_url || '';
            const edCoverInput = document.getElementById('ed_cover');
            if (edCoverInput) edCoverInput.value = '';
            setCoverPortraitPreview(
                'ed_',
                edState.baseCoverUrl,
                edState.baseCoverUrl ? 'Current cover image — click portrait to replace.' : 'No cover image yet. Click portrait to upload one.',
                false
            );
            renderDuplicateWarningBox('ed_', []);
            document.getElementById('editBookModal').classList.add('open');
            checkUploadDuplicates('ed_');
        }

        async function handleEditBookSubmit(event, form) {
            const confirmEl = document.getElementById('ed_confirm_duplicate');
            if (confirmEl && confirmEl.value === '1') {
                return true;
            }
            event.preventDefault();
            if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
                return false;
            }
            const submitBtn = document.getElementById('ed_submit_btn');
            if (submitBtn) {
                submitBtn.disabled = true;
                setUploadButtonContent(submitBtn, true, 'Checking Catalog...');
            }
            const dups = await checkUploadDuplicates('ed_');
            if (submitBtn) {
                submitBtn.disabled = false;
                setUploadButtonContent(submitBtn, false, 'Save Changes');
            }
            if (!dups || dups.length === 0) {
                if (confirmEl) confirmEl.value = '1';
                form.submit();
                return true;
            }
            if (await confirmDuplicateAction(dups, 'Save Anyway')) {
                if (confirmEl) confirmEl.value = '1';
                form.submit();
            }
            return false;
        }

        async function readExistingBookFileMetadata() {
            const ebookId = document.getElementById('ed_ebook_id').value;
            const statusBox = document.getElementById('ed_meta_status');
            const btn = document.getElementById('ed_read_meta_btn');
            if (!ebookId) return;

            if (btn) btn.disabled = true;
            setMetaStatusBox(statusBox, 'info', 'Reading embedded metadata from NAS file...');
            try {
                const fd = new FormData();
                fd.append('action', 'read_ebook_file_metadata');
                fd.append('ebook_id', ebookId);
                const res = await fetch('ebooks.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd
                });
                const data = await res.json();
                if (!data.ok) {
                    setMetaStatusBox(statusBox, 'warning', data.message || 'Unable to read NAS file metadata.');
                    return;
                }
                if (data.locked) {
                    setMetaStatusBox(statusBox, 'warning', data.message);
                    return;
                }
                const count = applyMetadataToInputs('ed_', data.metadata || {}, '', false);
                if (count > 0) {
                    setMetaStatusBox(statusBox, 'success', 'Loaded ' + count + ' non-empty metadata field(s) from the file. Click "Save Changes" to update the database.');
                    scheduleDuplicateCheck('ed_');
                } else {
                    setMetaStatusBox(statusBox, 'info', 'No non-empty embedded tags were found inside this file.');
                }
            } catch (err) {
                console.error(err);
                setMetaStatusBox(statusBox, 'warning', 'Error reading metadata from NAS file.');
            } finally {
                if (btn) btn.disabled = false;
            }
        }
    </script>
    <?php
}

/**
 * Render the shared read-only E-Book Details Modal and its JS controller.
 */
function renderViewEbookModal(): void {
    ?>
    <div class="modal-backdrop" id="viewBookModal">
        <div class="modal-card" style="max-width: 700px;">
            <div class="modal-header">
                <h3 class="modal-title">E-Book Details</h3>
                <button type="button" class="modal-close" onclick="closeViewBookModal()" aria-label="Close">&times;</button>
            </div>

            <div class="book-detail-grid">
                <div class="book-detail-cover">
                    <img id="vw_cover_img" src="" alt="Book Cover" style="display: none;">
                    <div id="vw_cover_placeholder" style="display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.45rem; color: var(--primary); padding: 1rem; text-align: center;">
                        <svg viewBox="0 0 24 24" width="44" height="44" fill="none" stroke="currentColor" stroke-width="1.5">
                            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                        </svg>
                        <span id="vw_cover_format" class="badge badge-green">E-BOOK</span>
                    </div>
                </div>

                <div class="book-detail-info">
                    <div class="book-detail-meta-row" style="margin-bottom: 0.55rem;">
                        <span class="badge badge-green" id="vw_subject_badge"></span>
                        <span class="badge badge-blue" id="vw_format_badge"></span>
                        <span class="badge badge-green" id="vw_status_badge"></span>
                        <span class="badge badge-gray" id="vw_nas_badge"></span>
                    </div>

                    <div style="font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-muted); font-weight: 700; margin-bottom: 0.2rem;">
                        Title of Book/Reference
                    </div>
                    <h2 class="book-detail-title" id="vw_title" style="margin-bottom: 0.75rem;"></h2>

                    <div style="background: #F8FAFC; border: 1px solid var(--border); border-radius: 10px; padding: 0.75rem 0.9rem; margin-bottom: 0.9rem; display: grid; gap: 0.42rem; font-size: 0.83rem;">
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Book Code:</strong>
                            <span class="code-pill" id="vw_book_code"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Subject:</strong>
                            <span id="vw_subject"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Campus:</strong>
                            <span id="vw_campus"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Author:</strong>
                            <span id="vw_author"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Place of Publication / Publisher:</strong>
                            <span id="vw_publisher"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Year Published / Edition:</strong>
                            <span id="vw_year_ed"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Language:</strong>
                            <span id="vw_language"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">ISBN:</strong>
                            <span id="vw_isbn"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">Tags:</strong>
                            <span id="vw_tags"></span>
                        </div>
                        <div id="vw_added_row" style="display: none;">
                            <strong style="color: var(--text); font-weight: 600;">Cataloged:</strong>
                            <span id="vw_added_info" style="color: var(--text-muted);"></span>
                        </div>
                        <div>
                            <strong style="color: var(--text); font-weight: 600;">File Path (NAS):</strong>
                            <code id="vw_file_path" style="font-size: 0.77rem; color: var(--text-muted); word-break: break-all;"></code>
                        </div>
                    </div>

                    <div>
                        <div class="book-detail-desc-title">Description</div>
                        <div class="book-detail-desc" id="vw_description" style="white-space: pre-line; margin-bottom: 0;"></div>
                    </div>
                </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.6rem; flex-wrap: wrap; border-top: 1px solid var(--border); margin-top: 1.25rem; padding-top: 1rem;">
                <button type="button" class="btn btn-secondary" onclick="closeViewBookModal()">Close</button>
                <div style="display: inline-flex; gap: 0.5rem; flex-wrap: wrap;">
                    <button type="button" class="btn btn-secondary" onclick="editFromViewBookModal()">Edit Metadata</button>
                    <a id="vw_read_link" href="#" class="btn btn-green">Read E-Book</a>
                </div>
            </div>
        </div>
    </div>

    <script>
        let currentViewBook = null;

        function setViewMetaField(elementId, value, fallbackText) {
            const el = document.getElementById(elementId);
            if (!el) return;
            const trimmed = (value || '').trim();
            if (trimmed !== '') {
                el.textContent = trimmed;
                el.style.color = 'var(--text)';
                el.style.fontStyle = 'normal';
            } else {
                el.textContent = fallbackText;
                el.style.color = 'var(--text-muted)';
                el.style.fontStyle = 'italic';
            }
        }

        function openViewBookModal(book) {
            currentViewBook = book || {};
            const format = (currentViewBook.format || 'FILE').toUpperCase();

            const coverImg = document.getElementById('vw_cover_img');
            const coverPlaceholder = document.getElementById('vw_cover_placeholder');
            const coverFormat = document.getElementById('vw_cover_format');
            if (currentViewBook.cover_url) {
                coverImg.src = currentViewBook.cover_url;
                coverImg.style.display = 'block';
                coverPlaceholder.style.display = 'none';
            } else {
                coverImg.removeAttribute('src');
                coverImg.style.display = 'none';
                coverPlaceholder.style.display = 'flex';
                coverFormat.textContent = format;
            }

            document.getElementById('vw_subject_badge').textContent = currentViewBook.subject || 'General';

            const fmtBadge = document.getElementById('vw_format_badge');
            fmtBadge.textContent = format;
            fmtBadge.className = 'badge ' + (format === 'EPUB' ? 'badge-amber' : 'badge-blue');

            const isActive = (currentViewBook.status || 'active') === 'active';
            const statusBadge = document.getElementById('vw_status_badge');
            statusBadge.textContent = isActive ? 'Active' : 'Archived';
            statusBadge.className = 'badge ' + (isActive ? 'badge-green' : 'badge-gray');

            const nasBadge = document.getElementById('vw_nas_badge');
            nasBadge.textContent = currentViewBook.file_exists ? 'On NAS' : 'Missing on Disk';
            nasBadge.className = 'badge ' + (currentViewBook.file_exists ? 'badge-gray' : 'badge-red');

            document.getElementById('vw_title').textContent = currentViewBook.title || '';
            const vwCodeEl = document.getElementById('vw_book_code');
            if (vwCodeEl) vwCodeEl.textContent = currentViewBook.book_code || '—';

            const subjDisplay = currentViewBook.subject
                ? (currentViewBook.subject + (currentViewBook.subject_code ? (' (' + currentViewBook.subject_code + ')') : ''))
                : 'General';
            setViewMetaField('vw_subject', subjDisplay, 'General');
            setViewMetaField('vw_campus', currentViewBook.campus, 'Main Campus');
            setViewMetaField('vw_author', currentViewBook.author, 'Not specified');
            setViewMetaField('vw_publisher', currentViewBook.publisher, 'Not specified');
            setViewMetaField('vw_year_ed', currentViewBook.year_published_edition, 'Not specified');
            setViewMetaField('vw_language', currentViewBook.language, 'Not specified');
            setViewMetaField('vw_isbn', currentViewBook.isbn, 'Not specified');
            const vwTagsEl = document.getElementById('vw_tags');
            if (vwTagsEl) {
                vwTagsEl.innerHTML = '';
                const vwTagList = String(currentViewBook.tags || '')
                    .split(/[,;]+/)
                    .map(function (t) { return t.trim(); })
                    .filter(Boolean);
                if (vwTagList.length > 0) {
                    const row = document.createElement('span');
                    row.className = 'book-tags-row';
                    row.style.display = 'inline-flex';
                    row.style.verticalAlign = 'middle';
                    vwTagList.forEach(function (t) {
                        const chip = document.createElement('span');
                        chip.className = 'book-tag-chip';
                        chip.textContent = t;
                        row.appendChild(chip);
                    });
                    vwTagsEl.appendChild(row);
                    vwTagsEl.style.fontStyle = 'normal';
                } else {
                    setViewMetaField('vw_tags', '', 'Not specified');
                }
            }
            setViewMetaField('vw_description', currentViewBook.description, 'No description provided.');

            const addedParts = [];
            if (currentViewBook.added_by) addedParts.push('By ' + currentViewBook.added_by);
            if (currentViewBook.created_at) addedParts.push('on ' + currentViewBook.created_at);
            const addedRow = document.getElementById('vw_added_row');
            const addedInfo = document.getElementById('vw_added_info');
            if (addedParts.length > 0) {
                addedInfo.textContent = addedParts.join(' ');
                addedRow.style.display = 'block';
            } else {
                addedRow.style.display = 'none';
            }

            document.getElementById('vw_file_path').textContent = currentViewBook.file_path || 'Not set';
            document.getElementById('vw_read_link').href = 'reader.php?ebook_id=' + encodeURIComponent(currentViewBook.ebook_id || '');

            document.getElementById('viewBookModal').classList.add('open');
        }

        function closeViewBookModal() {
            const modal = document.getElementById('viewBookModal');
            if (modal) modal.classList.remove('open');
        }

        function editFromViewBookModal() {
            const book = currentViewBook;
            closeViewBookModal();
            if (book && typeof openEditBookModal === 'function') {
                openEditBookModal(book);
            }
        }

        document.addEventListener('click', function (e) {
            const viewModal = document.getElementById('viewBookModal');
            if (viewModal && e.target === viewModal) {
                closeViewBookModal();
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeViewBookModal();
            }
        });
    </script>
    <?php
}
