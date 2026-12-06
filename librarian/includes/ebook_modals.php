<?php
/**
 * librarian/includes/ebook_modals.php — Shared Metadata Helpers & Upload/Edit Modals (Pure NAS)
 * Uses `book_code` + `subject_key` (`[CAMPUS_SHORT]-[SUBJECT_CODE]`) and Option 3 live Page-1 covers.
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
        $resolved   = function_exists('resolveEbookPhysicalPath') ? resolveEbookPhysicalPath($filePath) : '';
        $fileExists = ($resolved !== '' && is_file($resolved));
    }

    $ext       = strtoupper((string) ($book['ext'] ?? pathinfo($filePath, PATHINFO_EXTENSION)));
    $createdAt = !empty($book['created_at']) ? date('M j, Y', strtotime((string) $book['created_at'])) : '';
    $bookCode  = (string) ($book['book_code'] ?? '');

    $payload = [
        'book_code'              => $bookCode,
        'subject_id'             => (string) ($book['subject_id'] ?? ($book['subject_key'] ?? '')),
        'title'                  => (string) ($book['title'] ?? ''),
        'subject'                => (string) ($book['subject'] ?? ''),
        'subject_code'           => (string) ($book['subject_code'] ?? ''),
        'author'                 => (string) ($book['author'] ?? ''),
        'publisher'              => (string) ($book['publisher'] ?? ''),
        'year_published_edition' => (string) ($book['year_published_edition'] ?? ''),
        'language'               => (string) ($book['language'] ?? ''),
        'isbn'                   => (string) ($book['isbn'] ?? ''),
        'tags'                   => (string) ($book['tags'] ?? ''),
        'description'            => (string) ($book['description'] ?? ''),
        'status'                 => (string) ($book['status'] ?? 'active'),
        'file_path'              => $filePath,
        'format'                 => $ext !== '' ? $ext : 'FILE',
        'file_exists'            => (bool) $fileExists,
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
    $payload  = buildEbookEditJsonPayload($book, $fileExists);
    $isActive = ($book['status'] ?? 'active') === 'active';
    $bookCode = (string) ($book['book_code'] ?? '');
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
            <input type="hidden" name="book_code" value="<?= htmlspecialchars($bookCode, ENT_QUOTES, 'UTF-8') ?>">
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
 * Pre-compute initial paginated row visibility & display count in PHP (keyed by `book_code`).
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
    $rawQ        = trim($searchQuery);
    $tokens      = $rawQ !== '' ? (preg_split('/\s+/', mb_strtolower($rawQ, 'UTF-8')) ?: []) : [];

    $matchedCodes = [];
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
            $ext = strtolower((string) ($book['ext'] ?? pathinfo((string) ($book['file_path'] ?? ''), PATHINFO_EXTENSION)));
            if ($ext !== $normFormat) {
                continue;
            }
        }
        if (!empty($tokens)) {
            $hay = mb_strtolower(buildLibrarianBookSearchRaw($book), 'UTF-8');
            $allTokensMatch = true;
            foreach ($tokens as $tok) {
                if ($tok !== '' && mb_strpos($hay, $tok, 0, 'UTF-8') === false) {
                    $allTokensMatch = false;
                    break;
                }
            }
            if (!$allTokensMatch) {
                continue;
            }
        }
        $matchedCodes[] = (string) ($book['book_code'] ?? '');
    }

    $totalMatched = count($matchedCodes);
    $totalPages   = $pageSize > 0 ? max(1, (int) ceil($totalMatched / $pageSize)) : 1;
    $clampedPage  = max(1, min($page, $totalPages));

    if ($pageSize > 0) {
        $startIdx   = ($clampedPage - 1) * $pageSize;
        $endIdx     = min($startIdx + $pageSize, $totalMatched);
        $visibleIds = array_flip(array_slice($matchedCodes, $startIdx, $pageSize));
        $countText  = $totalMatched > $pageSize
            ? (($startIdx + 1) . '–' . $endIdx . ' of ' . $totalMatched)
            : (string) $totalMatched;
    } else {
        $visibleIds = array_flip($matchedCodes);
        $countText  = (string) $totalMatched;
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
    $parts   = [];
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
    $bookCode      = (string) ($book['book_code'] ?? '');
    $ext           = strtoupper((string) ($book['ext'] ?? pathinfo((string) ($book['file_path'] ?? ''), PATHINFO_EXTENSION)));
    $resolvedFile  = resolveEbookPhysicalPath((string) ($book['file_path'] ?? ''));
    $fileExists    = is_file($resolvedFile);
    $metaLineHtml  = formatLibrarianBookMetaLine($book);
    $metaLinePlain = trim(html_entity_decode(strip_tags($metaLineHtml), ENT_QUOTES, 'UTF-8'));
    $subjectText   = (string) ($book['subject'] ?? '');
    ?>
    <tr
        data-search-item
        data-book-code="<?= htmlspecialchars($bookCode, ENT_QUOTES, 'UTF-8') ?>"
        <?php if ($includeSubjectCol): ?>
            data-subject="<?= htmlspecialchars($subjectText, ENT_QUOTES, 'UTF-8') ?>"
        <?php endif; ?>
        data-format="<?= htmlspecialchars(strtolower($ext), ENT_QUOTES, 'UTF-8') ?>"
        data-status="<?= htmlspecialchars((string) ($book['status'] ?? 'active'), ENT_QUOTES, 'UTF-8') ?>"
        data-search-text="<?= buildLibrarianBookSearchText($book) ?>"
        <?= $isInitiallyVisible ? '' : 'style="display: none;"' ?>
        title="Double-click to view and read contents"
    >
        <td>
            <div class="ebook-cell-flex">
                <a href="reader.php?code=<?= urlencode($bookCode) ?>" style="display: block; flex-shrink: 0; position: relative;" title="Click to read">
                    <img
                        data-live-cover-code="<?= htmlspecialchars($bookCode, ENT_QUOTES, 'UTF-8') ?>"
                        data-live-cover-ext="<?= htmlspecialchars(strtolower($ext ?: 'pdf'), ENT_QUOTES, 'UTF-8') ?>"
                        alt="Cover"
                        width="40"
                        height="54"
                        style="display: none; width: 40px; height: 54px; object-fit: cover; border-radius: 6px; border: 1px solid var(--border);"
                    >
                    <div data-cover-placeholder style="width: 40px; height: 54px; border-radius: 6px; background: var(--primary-light); color: var(--primary); display: flex; align-items: center; justify-content: center; font-size: 0.7rem; font-weight: 700;">
                        <?= htmlspecialchars($ext ?: 'BOOK') ?>
                    </div>
                </a>

                <div class="ebook-cell-body">
                    <div class="ebook-title-clamp">
                        <a href="reader.php?code=<?= urlencode($bookCode) ?>" class="ebook-title-link" title="<?= htmlspecialchars((string) ($book['title'] ?? '')) ?>">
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
            <span class="code-pill" title="<?= htmlspecialchars($bookCode) ?>"><?= htmlspecialchars($bookCode) ?></span>
        </td>
        <?php if ($includeSubjectCol): ?>
            <td>
                <span class="badge badge-green catalog-subject-pill" title="<?= htmlspecialchars($subjectText) ?>">
                    <span class="catalog-subject-text"><?= htmlspecialchars($subjectText) ?></span>
                </span>
            </td>
        <?php endif; ?>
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
 * Render grouped Subject `<optgroup>/<option>` list (`Subject Name — Campus`) from established NAS subjects.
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
                <?php $subjKey = (string) ($s['subject_id'] ?? ($s['subject_key'] ?? '')); ?>
                <option
                    value="<?= htmlspecialchars($subjKey, ENT_QUOTES, 'UTF-8') ?>"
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
 * Emit shared `window.JHCSC_EXISTING_SUBJECTS` and the Custom Subject Picker controller
 * (matches the Course selection dropdown design from `register.php`, plus inline "+ Create new subject").
 */
function renderSubjectDatalistAndJs(array $establishedSubjects): void {
    static $pickerJsEmitted = false;
    if ($pickerJsEmitted) {
        return;
    }
    $pickerJsEmitted = true;

    $jsRows = [];
    foreach ($establishedSubjects as $s) {
        $name = trim((string) ($s['subject_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $jsRows[] = [
            'subject_name' => $name,
            'subject_code' => (string) ($s['subject_code'] ?? ''),
            'subject_key'  => (string) ($s['subject_key'] ?? ''),
        ];
    }
    ?>
    <script>
        window.JHCSC_EXISTING_SUBJECTS = <?= json_encode($jsRows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

        window.JHCSCSubjectPicker = (function () {
            function computeAutoCode(subjectName) {
                const trimmed = String(subjectName || '').trim().replace(/\s+/g, ' ');
                if (!trimmed) return 'GEN';
                let baseCode = '';
                const courseMatch = trimmed.match(/^([A-Za-z]{2,8})\s*[-–]?\s*(\d{2,4}[A-Za-z]?)\b/);
                if (courseMatch) {
                    baseCode = (courseMatch[1] + courseMatch[2]).toUpperCase().replace(/[^A-Z0-9_-]/g, '').slice(0, 20);
                } else {
                    const stopWords = ['of', 'and', 'the', 'in', 'for', 'to', 'on', 'with', 'a', 'an'];
                    const words = trimmed.split(/[^A-Za-z0-9]+/).filter(Boolean);
                    let sigWords = words.filter(function (w) { return stopWords.indexOf(w.toLowerCase()) === -1; }).map(function (w) { return w.toUpperCase(); });
                    if (sigWords.length === 0) sigWords = words.map(function (w) { return w.toUpperCase(); });
                    if (sigWords.length === 0) baseCode = 'GEN';
                    else if (sigWords.length === 1) baseCode = sigWords[0].slice(0, 4);
                    else {
                        let initials = sigWords.map(function (sw) { return sw.charAt(0); }).join('');
                        baseCode = (initials.length < 2 ? sigWords[0].slice(0, 4) : initials).slice(0, 12);
                    }
                }
                const list = Array.isArray(window.JHCSC_EXISTING_SUBJECTS) ? window.JHCSC_EXISTING_SUBJECTS : [];
                const used = {};
                list.forEach(function (s) { used[String(s.subject_code || '').toUpperCase()] = true; });
                let finalCode = baseCode || 'SUBJ';
                let suffix = 2;
                while (used[finalCode.toUpperCase()]) {
                    finalCode = baseCode.slice(0, 16) + suffix;
                    suffix++;
                }
                return finalCode;
            }

            function closeAll(exceptRoot) {
                document.querySelectorAll('.jhcsc-subject-picker.open').forEach(function (el) {
                    if (el !== exceptRoot) el.classList.remove('open');
                });
            }

            function renderOptions(prefix, query) {
                const listEl  = document.getElementById(prefix + 'subject_picker_list');
                const inputEl = document.getElementById(prefix + 'subject');
                if (!listEl) return;

                const qClean   = String(query || '').trim().replace(/\s+/g, ' ');
                const qLow     = qClean.toLowerCase();
                const curVal   = inputEl ? inputEl.value.trim() : '';
                const curLow   = curVal.toLowerCase();
                const subjects = Array.isArray(window.JHCSC_EXISTING_SUBJECTS) ? window.JHCSC_EXISTING_SUBJECTS : [];

                listEl.innerHTML = '';

                let matchedCount = 0;

                subjects.forEach(function (s) {
                    const sName = String(s.subject_name || '').trim();
                    const sCode = String(s.subject_code || '').trim();
                    if (qLow !== '' && sName.toLowerCase().indexOf(qLow) === -1 && sCode.toLowerCase().indexOf(qLow) === -1) {
                        return;
                    }
                    matchedCount++;
                    const isSelected = (curLow !== '' && sName.toLowerCase() === curLow);
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'custom-select-option' + (isSelected ? ' is-selected' : '');

                    const main = document.createElement('span');
                    main.className = 'custom-select-opt-main';
                    main.textContent = sName;
                    btn.appendChild(main);

                    if (isSelected) {
                        btn.insertAdjacentHTML('beforeend', '<svg class="custom-select-opt-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>');
                    }

                    btn.addEventListener('click', function () {
                        selectValue(prefix, sName, true);
                    });
                    listEl.appendChild(btn);
                });

                if (matchedCount === 0) {
                    const empty = document.createElement('div');
                    empty.style.cssText = 'padding: 0.9rem 0.75rem; text-align: center; font-size: 0.82rem; color: var(--text-muted);';
                    empty.textContent = qClean !== ''
                        ? 'No matching subjects found. Type a new subject in the field above.'
                        : 'No existing subjects yet. Type a new subject in the field above.';
                    listEl.appendChild(empty);
                }
            }

            function syncUI(prefix) {
                const inputEl = document.getElementById(prefix + 'subject');
                const hintEl  = document.getElementById(prefix + 'subject_match_hint');
                if (!inputEl || !hintEl) return;

                const val = inputEl.value.trim().replace(/\s+/g, ' ');
                if (val === '') {
                    hintEl.style.display = 'none';
                    hintEl.textContent = '';
                    return;
                }

                const list = Array.isArray(window.JHCSC_EXISTING_SUBJECTS) ? window.JHCSC_EXISTING_SUBJECTS : [];
                const exists = list.some(function (s) {
                    return String(s.subject_name || '').trim().toLowerCase() === val.toLowerCase();
                });
                if (exists) {
                    hintEl.style.display = 'none';
                    hintEl.textContent = '';
                } else {
                    hintEl.textContent = 'New subject — auto code: ' + computeAutoCode(val) + ' (can be edited later in Subjects)';
                    hintEl.style.display = 'block';
                }
            }

            function selectValue(prefix, value, isManual) {
                const inputEl = document.getElementById(prefix + 'subject');
                const rootEl  = document.getElementById(prefix + 'subject_picker');
                if (inputEl) {
                    inputEl.value = String(value || '').trim().replace(/\s+/g, ' ');
                    if (isManual) inputEl.dataset.autofilled = '0';
                }
                syncUI(prefix);
                if (rootEl) rootEl.classList.remove('open');
            }

            function toggle(prefix) {
                const rootEl   = document.getElementById(prefix + 'subject_picker');
                const searchEl = document.getElementById(prefix + 'subject_picker_search');
                if (!rootEl) return;
                const willOpen = !rootEl.classList.contains('open');
                closeAll(rootEl);
                if (willOpen) {
                    rootEl.classList.add('open');
                    if (searchEl) searchEl.value = '';
                    renderOptions(prefix, '');
                    setTimeout(function () { if (searchEl) searchEl.focus(); }, 25);
                } else {
                    rootEl.classList.remove('open');
                }
            }

            function handleSearchKeydown(prefix, event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeAll(null);
                    return;
                }
                if (event.key === 'Enter') {
                    event.preventDefault();
                    const listEl = document.getElementById(prefix + 'subject_picker_list');
                    const firstBtn = listEl ? listEl.querySelector('button.custom-select-option') : null;
                    if (firstBtn) firstBtn.click();
                }
            }

            document.addEventListener('click', function (e) {
                if (!e.target.closest('.jhcsc-subject-picker')) {
                    closeAll(null);
                }
            });

            return {
                toggle: toggle,
                renderOptions: renderOptions,
                selectValue: selectValue,
                syncUI: syncUI,
                handleSearchKeydown: handleSearchKeydown,
                closeAll: closeAll
            };
        })();

        window.JHCSCTagInput = (function () {
            function parseTagList(rawStr) {
                const seen = {};
                const out = [];
                String(rawStr || '').split(/[,;\n]+/).forEach(function (part) {
                    const clean = part.trim().replace(/\s+/g, ' ');
                    if (!clean) return;
                    const key = clean.toLowerCase();
                    if (!seen[key]) {
                        seen[key] = true;
                        out.push(clean);
                    }
                });
                return out;
            }

            function render(prefix) {
                const hiddenEl = document.getElementById(prefix + 'tags');
                const pillsEl  = document.getElementById(prefix + 'tags_pills');
                if (!hiddenEl || !pillsEl) return;

                const tags = parseTagList(hiddenEl.value);
                hiddenEl.value = tags.join(', ');
                pillsEl.innerHTML = '';

                tags.forEach(function (tag) {
                    const chip = document.createElement('span');
                    chip.className = 'tag-pill-chip';

                    const text = document.createElement('span');
                    text.textContent = tag;
                    chip.appendChild(text);

                    const rm = document.createElement('button');
                    rm.type = 'button';
                    rm.className = 'tag-pill-remove';
                    rm.setAttribute('aria-label', 'Remove ' + tag);
                    rm.textContent = '×';
                    rm.addEventListener('click', function () {
                        removeTag(prefix, tag);
                    });
                    chip.appendChild(rm);
                    pillsEl.appendChild(chip);
                });
            }

            function addRaw(prefix, rawText, isManual) {
                const hiddenEl = document.getElementById(prefix + 'tags');
                if (!hiddenEl) return;
                const incoming = parseTagList(rawText);
                if (incoming.length === 0) return;

                const current = parseTagList(hiddenEl.value);
                const seen = {};
                current.forEach(function (t) { seen[t.toLowerCase()] = true; });
                incoming.forEach(function (t) {
                    const k = t.toLowerCase();
                    if (!seen[k]) {
                        seen[k] = true;
                        current.push(t);
                    }
                });
                hiddenEl.value = current.join(', ');
                if (isManual) hiddenEl.dataset.autofilled = '0';
                render(prefix);
            }

            function removeTag(prefix, tagToRemove) {
                const hiddenEl = document.getElementById(prefix + 'tags');
                if (!hiddenEl) return;
                const target = String(tagToRemove || '').toLowerCase();
                const next = parseTagList(hiddenEl.value).filter(function (t) {
                    return t.toLowerCase() !== target;
                });
                hiddenEl.value = next.join(', ');
                hiddenEl.dataset.autofilled = '0';
                render(prefix);
            }

            function setFromString(prefix, rawStr) {
                const hiddenEl = document.getElementById(prefix + 'tags');
                const textEl   = document.getElementById(prefix + 'tags_input');
                if (hiddenEl) hiddenEl.value = String(rawStr || '');
                if (textEl) textEl.value = '';
                render(prefix);
            }

            function commitPending(prefix) {
                const textEl = document.getElementById(prefix + 'tags_input');
                if (!textEl) return;
                const val = textEl.value.trim();
                if (val !== '') {
                    addRaw(prefix, val, true);
                    textEl.value = '';
                }
            }

            function handleKeydown(prefix, event) {
                const textEl = event.target;
                if (event.key === 'Enter' || event.key === ',') {
                    event.preventDefault();
                    const val = textEl.value.trim();
                    if (val !== '') {
                        addRaw(prefix, val, true);
                        textEl.value = '';
                    }
                }
            }

            function handleInput(prefix, inputEl) {
                if (inputEl.value.indexOf(',') !== -1) {
                    addRaw(prefix, inputEl.value, true);
                    inputEl.value = '';
                }
            }

            return {
                render: render,
                setFromString: setFromString,
                commitPending: commitPending,
                handleKeydown: handleKeydown,
                handleInput: handleInput
            };
        })();
    </script>
    <style>
        .tag-pills-list {
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            margin-top: 0.45rem;
        }
        .tag-pills-list:empty {
            display: none;
        }
        .tag-pill-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.32rem;
            padding: 0.2rem 0.42rem 0.2rem 0.62rem;
            border-radius: 999px;
            background: #ECFDF5;
            border: 1px solid #A7F3D0;
            color: #065F46;
            font-size: 0.78rem;
            font-weight: 600;
            line-height: 1.25;
            max-width: 100%;
        }
        .tag-pill-remove {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 16px;
            height: 16px;
            border: none;
            border-radius: 50%;
            background: rgba(6, 95, 70, 0.12);
            color: #065F46;
            font-size: 0.82rem;
            line-height: 1;
            padding: 0;
            cursor: pointer;
            transition: background-color 0.12s ease, color 0.12s ease;
        }
        .tag-pill-remove:hover {
            background: #065F46;
            color: #FFFFFF;
        }
    </style>
    <?php
}

/**
 * Render Discord-style Tag Pill Input (press Enter after typing a tag to add a removable pill below).
 */
function renderTagPillInput(string $prefix): void {
    ?>
    <input type="hidden" id="<?= $prefix ?>tags" name="tags" value="">
    <input
        type="text"
        id="<?= $prefix ?>tags_input"
        maxlength="100"
        placeholder="Type a tag and press Enter..."
        autocomplete="off"
        onkeydown="window.JHCSCTagInput.handleKeydown('<?= $prefix ?>', event)"
        oninput="window.JHCSCTagInput.handleInput('<?= $prefix ?>', this)"
    >
    <div class="tag-pills-list" id="<?= $prefix ?>tags_pills"></div>
    <?php
}

/**
 * Render the custom Course-style Subject Picker:
 * - Top text input lets the librarian type a brand-new subject directly.
 * - Right chevron button opens the clean searchable dropdown of existing subjects.
 */
function renderSubjectComboPicker(string $prefix): void {
    ?>
    <div class="custom-select is-inline-mode jhcsc-subject-picker" id="<?= $prefix ?>subject_picker">
        <div style="position: relative; display: flex; align-items: center;">
            <input
                type="text"
                id="<?= $prefix ?>subject"
                name="subject"
                maxlength="100"
                required
                autocomplete="off"
                placeholder="Type a new subject or select from list..."
                style="padding-right: 2.6rem;"
                oninput="this.dataset.autofilled='0'; window.JHCSCSubjectPicker.syncUI('<?= $prefix ?>');"
                onfocus="window.JHCSCSubjectPicker.closeAll(null);"
            >
            <button
                type="button"
                id="<?= $prefix ?>subject_picker_trigger"
                onclick="window.JHCSCSubjectPicker.toggle('<?= $prefix ?>')"
                title="Browse existing subjects"
                aria-label="Browse existing subjects"
                aria-haspopup="listbox"
                style="position: absolute; right: 0; top: 0; bottom: 0; width: 2.5rem; display: flex; align-items: center; justify-content: center; background: transparent; border: none; border-left: 1px solid var(--border); border-radius: 0 9px 9px 0; cursor: pointer; color: #64748B;"
            >
                <svg class="custom-select-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
            </button>
        </div>
        <div class="custom-select-dropdown" role="listbox">
            <div class="custom-select-search-wrap">
                <input
                    type="text"
                    class="custom-select-search"
                    id="<?= $prefix ?>subject_picker_search"
                    placeholder="Search existing subjects..."
                    autocomplete="off"
                    oninput="window.JHCSCSubjectPicker.renderOptions('<?= $prefix ?>', this.value)"
                    onkeydown="window.JHCSCSubjectPicker.handleSearchKeydown('<?= $prefix ?>', event)"
                >
            </div>
            <div class="custom-select-list" id="<?= $prefix ?>subject_picker_list"></div>
        </div>
    </div>
    <div id="<?= $prefix ?>subject_match_hint" style="display: none; margin-top: 0.35rem; font-size: 0.76rem; color: #065F46; background: #ECFDF5; border: 1px solid #A7F3D0; padding: 0.35rem 0.6rem; border-radius: 6px;"></div>
    <?php
}

/**
 * Render the Upload New E-Book Modal for Pure NAS storage (Option 3 live Page-1 preview, zero cover file storage).
 */
function renderUploadEbookModal(string $modalId = 'uploadModal', array $establishedSubjects = [], ?array $fixedSubject = null): void {
    static $uploadInspectJsEmitted = false;
    renderSubjectDatalistAndJs($establishedSubjects);
    $prefix     = $fixedSubject !== null ? 'subj_up_' : 'up_';
    $fixedLabel = $fixedSubject !== null
        ? (string) ($fixedSubject['subject_name'] ?? '')
        : '';
    $fixedKey   = $fixedSubject !== null ? (string) ($fixedSubject['subject_id'] ?? ($fixedSubject['subject_key'] ?? '')) : '';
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
                        <label for="<?= $prefix ?>title">Title of Book/Reference</label>
                        <input type="text" id="<?= $prefix ?>title" name="title" placeholder="e.g. Discrete Mathematics: An Open Introduction" oninput="this.dataset.autofilled='0'">
                    </div>

                    <?php if ($fixedSubject !== null): ?>
                        <input type="hidden" name="subject" value="<?= htmlspecialchars((string) ($fixedSubject['subject_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <div class="form-group">
                            <label>Subject</label>
                            <input
                                type="text"
                                value="<?= htmlspecialchars($fixedLabel) ?>"
                                disabled
                                style="background: #F8FAFC; color: var(--text-muted);"
                            >
                        </div>
                    <?php else: ?>
                        <div class="form-group">
                            <label for="<?= $prefix ?>subject">Subject</label>
                            <?php renderSubjectComboPicker($prefix); ?>
                        </div>
                    <?php endif; ?>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="<?= $prefix ?>author">Author</label>
                            <input type="text" id="<?= $prefix ?>author" name="author" placeholder="e.g. Oscar Levin" oninput="this.dataset.autofilled='0'">
                        </div>

                        <div class="form-group">
                            <label for="<?= $prefix ?>publisher">Place of Publication / Publisher</label>
                            <input type="text" id="<?= $prefix ?>publisher" name="publisher" placeholder="e.g. Routledge" oninput="this.dataset.autofilled='0'">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="<?= $prefix ?>year_ed">Year Published / Edition</label>
                            <input type="text" id="<?= $prefix ?>year_ed" name="year_published_edition" maxlength="100" placeholder="e.g. 2024 or 2024 / 4th ed." oninput="this.dataset.autofilled='0'">
                        </div>

                        <div class="form-group">
                            <label for="<?= $prefix ?>language">Language</label>
                            <input type="text" id="<?= $prefix ?>language" name="language" maxlength="50" placeholder="e.g. English" oninput="this.dataset.autofilled='0'">
                        </div>
                    </div>

                    <div class="form-row" style="align-items: start;">
                        <div class="form-group">
                            <label for="<?= $prefix ?>isbn">ISBN</label>
                            <input type="text" id="<?= $prefix ?>isbn" name="isbn" maxlength="50" placeholder="e.g. 9780446581523" oninput="this.dataset.autofilled='0'">
                        </div>

                        <div class="form-group">
                            <label for="<?= $prefix ?>tags_input">Tags</label>
                            <?php renderTagPillInput($prefix); ?>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="<?= $prefix ?>desc">Description</label>
                        <textarea id="<?= $prefix ?>desc" name="description" rows="3" placeholder="Brief summary or course reference..." oninput="this.dataset.autofilled='0'"></textarea>
                    </div>

                    <!-- Cover Preview -->
                    <div class="form-group">
                        <label>Cover Preview</label>
                        <div class="cover-picker-row">
                            <div class="cover-portrait-box" id="<?= $prefix ?>cover_portrait" style="cursor: default;">
                                <img id="<?= $prefix ?>cover_preview_img" src="" alt="Cover Preview" style="display: none;">
                                <div class="cover-portrait-placeholder" id="<?= $prefix ?>cover_placeholder">
                                    <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                                    </svg>
                                    <span>Page 1</span>
                                </div>
                            </div>
                            <div class="cover-picker-meta">
                                <div class="cover-picker-hint" id="<?= $prefix ?>cover_hint"></div>
                            </div>
                        </div>
                    </div>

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
        @keyframes ebookUploadSpin { to { transform: rotate(360deg); } }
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
        .upload-status-row { display: flex; align-items: flex-start; gap: 0.45rem; }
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
        .modal-card .btn:disabled { opacity: 0.72; cursor: not-allowed; }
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
            const o  = opts || {};
            boxEl.style.display    = 'block';
            boxEl.style.background = st.bg;
            boxEl.style.border     = '1px solid ' + st.border;
            boxEl.style.color      = st.color;
            boxEl.innerHTML        = '';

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

        function suggestSubjectCodeJS(subjectName) {
            const trimmed = String(subjectName || '').trim().replace(/\s+/g, ' ');
            if (!trimmed) return 'GEN';
            const courseMatch = trimmed.match(/^([A-Za-z]{2,8})\s*[-–]?\s*(\d{2,4}[A-Za-z]?)\b/);
            if (courseMatch) {
                return (courseMatch[1] + courseMatch[2]).toUpperCase().replace(/[^A-Z0-9_-]/g, '').slice(0, 20);
            }
            const stopWords = ['of', 'and', 'the', 'in', 'for', 'to', 'on', 'with', 'a', 'an'];
            const words = trimmed.split(/[^A-Za-z0-9]+/).filter(Boolean);
            let sigWords = words.filter(function (w) { return stopWords.indexOf(w.toLowerCase()) === -1; }).map(function (w) { return w.toUpperCase(); });
            if (sigWords.length === 0) sigWords = words.map(function (w) { return w.toUpperCase(); });
            if (sigWords.length === 0) return 'GEN';
            if (sigWords.length === 1) return sigWords[0].slice(0, 4);
            let initials = sigWords.map(function (sw) { return sw.charAt(0); }).join('');
            if (initials.length < 2) initials = sigWords[0].slice(0, 4);
            return initials.slice(0, 12);
        }

        function updateSubjectCodePreview(prefix) {
            if (window.JHCSCSubjectPicker) {
                window.JHCSCSubjectPicker.syncUI(prefix);
            }
        }

        function applyMetadataToInputs(prefix, meta, fallbackTitle, respectManualEdits) {
            const subjInput = document.getElementById(prefix + 'subject');
            let subjectFilled = false;
            const rawSubj = (meta.subject || '').trim();

            if (subjInput && rawSubj !== '') {
                if (!respectManualEdits || subjInput.value.trim() === '' || subjInput.dataset.autofilled === '1') {
                    subjInput.value = rawSubj;
                    if (respectManualEdits) subjInput.dataset.autofilled = '1';
                    subjectFilled = true;
                }
            }
            if (subjInput) {
                updateSubjectCodePreview(prefix);
            }

            const map = [
                ['title',     (meta.title && meta.title.trim()) ? meta.title : (fallbackTitle || '')],
                ['author',    meta.author || ''],
                ['publisher', meta.publisher || ''],
                ['year_ed',   meta.year_published_edition || ''],
                ['language',  meta.language || ''],
                ['isbn',      meta.isbn || ''],
                ['tags',      meta.tags || ''],
                ['desc',      meta.description || '']
            ];
            let filled = subjectFilled ? 1 : 0;
            map.forEach(function ([suffix, val]) {
                const el = document.getElementById(prefix + suffix);
                if (!el) return;
                if (respectManualEdits) {
                    const isEmpty = el.value.trim() === '';
                    const wasAuto = el.dataset.autofilled === '1';
                    if (!isEmpty && !wasAuto) return;
                    if (val !== '') {
                        el.value = val;
                        el.dataset.autofilled = '1';
                        filled++;
                    } else if (wasAuto) {
                        el.value = '';
                        el.dataset.autofilled = '1';
                    }
                } else if (val !== '') {
                    el.value = val;
                    filled++;
                }
            });
            if (window.JHCSCTagInput) {
                window.JHCSCTagInput.render(prefix);
            }
            return filled;
        }

        function setCoverPortraitPreview(prefix, imgUrl, hintText) {
            const box         = document.getElementById(prefix + 'cover_portrait');
            const img         = document.getElementById(prefix + 'cover_preview_img');
            const placeholder = document.getElementById(prefix + 'cover_placeholder');
            const hint        = document.getElementById(prefix + 'cover_hint');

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
                s.onerror = function () { reject(new Error('Could not load PDF renderer library.')); };
                document.head.appendChild(s);
            });
            return window.__pdfJsLoadPromise;
        }

        async function renderPdfPage1PreviewOnly(file, prefix, token) {
            let blobUrl = '';
            let loadingTask = null;
            try {
                const pdfLib = await ensurePdfJsLoaded();
                blobUrl = URL.createObjectURL(file);
                loadingTask = pdfLib.getDocument({ url: blobUrl });
                const pdf = await loadingTask.promise;
                const page = await pdf.getPage(1);
                const baseViewport = page.getViewport({ scale: 1 });
                const scale = Math.max(0.4, Math.min(1.6, 320 / Math.max(1, baseViewport.width)));
                const viewport = page.getViewport({ scale: scale });

                const canvas = document.createElement('canvas');
                canvas.width = Math.round(viewport.width);
                canvas.height = Math.round(viewport.height);
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#FFFFFF';
                ctx.fillRect(0, 0, canvas.width, canvas.height);

                await page.render({ canvasContext: ctx, viewport: viewport }).promise;
                const ls = getLockedState(prefix);
                if (ls.inspectToken !== token || isLockedBook(prefix)) return;
                setCoverPortraitPreview(prefix, canvas.toDataURL('image/jpeg', 0.82), 'Live Page 1 preview (no separate image file saved).');
            } catch (err) {
                const isPasswordErr = !!(err && (err.name === 'PasswordException' || /password/i.test(String(err.message || ''))));
                if (isPasswordErr) {
                    markLockedBook(prefix, 'This e-book requires a password and is not accepted right now.', true);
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
        function isLockedBook(prefix) { return !!getLockedState(prefix).locked; }
        function markLockedBook(prefix, message, notifyToast) {
            const ls = getLockedState(prefix);
            const alreadyLocked = ls.locked;
            ls.locked = true;
            ls.message = message || 'This e-book requires a password and is not accepted right now.';
            const statusBox = document.getElementById(prefix + 'meta_status');
            if (statusBox) setMetaStatusBox(statusBox, 'warning', ls.message);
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

            if (pillEl) pillEl.style.display = isLoading ? 'inline-flex' : 'none';
            if (pillTxtEl && pillLabel) pillTxtEl.textContent = pillLabel;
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
            if (cancelBtn) cancelBtn.disabled = !!isSubmitting;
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
                : 'Uploading e-book and writing metadata to NAS... Please wait.';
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
            if (ls.submitting) return;
            if (ls.xhr) {
                try { ls.xhr.abort(); } catch (e) {}
                ls.xhr = null;
            }
            ls.inspectToken++;
            ls.inspectPromise = null;
            setFileInspectLoading(prefix, false, '');
            const modalEl = document.getElementById(modalId);
            if (modalEl) modalEl.classList.remove('open');
        }

        function formatDuplicateReasonLabel(reasonsStr) {
            const parts = String(reasonsStr || '')
                .split(',')
                .map(function (part) { return part.trim().replace(/^Same\s+/i, ''); })
                .filter(Boolean);
            return parts.length > 0 ? parts.join(', ') : 'Match';
        }

        function buildDuplicateWarningBoxElement(dups) {
            const panel = document.createElement('div');
            panel.className = 'dup-warning-box';

            const heading = document.createElement('strong');
            heading.className = 'dup-warning-heading';
            heading.textContent = dups.length > 1 ? ('Duplicate found (' + dups.length + ' matches)') : 'Duplicate found';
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

                const metaText = [d.book_code || '', d.subject || '', d.status === 'archived' ? 'Archived' : 'Active']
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
            if (!box) return;
            const list = Array.isArray(dups) ? dups : [];
            box.innerHTML = '';
            if (list.length === 0) {
                box.style.display = 'none';
                box.className = 'dup-warning-box';
                return;
            }
            const built = buildDuplicateWarningBoxElement(list);
            while (built.firstChild) box.appendChild(built.firstChild);
            box.style.display = 'block';
        }

        async function checkUploadDuplicates(prefix) {
            const titleEl    = document.getElementById(prefix + 'title');
            const authorEl   = document.getElementById(prefix + 'author');
            const isbnEl     = document.getElementById(prefix + 'isbn');
            const fileEl     = document.getElementById(prefix + 'ebook_file');
            const bookCodeEl = document.getElementById(prefix + 'book_code');

            const title       = titleEl ? titleEl.value.trim() : '';
            const author      = authorEl ? authorEl.value.trim() : '';
            const isbn        = isbnEl ? isbnEl.value.trim() : '';
            const filename    = (fileEl && fileEl.files && fileEl.files[0]) ? fileEl.files[0].name : '';
            const excludeCode = bookCodeEl ? bookCodeEl.value.trim() : '';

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
                if (excludeCode) fd.append('exclude_book_code', excludeCode);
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
                return [];
            }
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
            if (window.JHCSCTagInput) window.JHCSCTagInput.commitPending(prefix);
            const fileEl = document.getElementById(prefix + 'ebook_file');
            const selectedFile = (fileEl && fileEl.files && fileEl.files[0]) ? fileEl.files[0] : null;
            if (selectedFile && EBOOK_UPLOAD_LIMITS.max_bytes > 0 && selectedFile.size > EBOOK_UPLOAD_LIMITS.max_bytes) {
                event.preventDefault();
                const overMsg = 'File size (' + formatUploadByteSize(selectedFile.size) + ') exceeds the server HTTP upload limit (' + EBOOK_UPLOAD_LIMITS.max_label + '). Copy files this large directly into the NAS storage folder to auto-import.';
                if (typeof Toast !== 'undefined' && typeof Toast.error === 'function') Toast.error(overMsg, { title: 'File Too Large' });
                else window.alert(overMsg);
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
                if (typeof Toast !== 'undefined' && typeof Toast.error === 'function') Toast.error(rejectMsg, { title: 'Upload Rejected' });
                else window.alert(rejectMsg);
                return false;
            }

            if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
                return false;
            }

            const submitBtn = document.getElementById(prefix + 'submit_btn');
            if (submitBtn) {
                submitBtn.disabled = true;
                setUploadButtonContent(submitBtn, true, 'Checking NAS Catalog...');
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
                        try { resolve(JSON.parse(xhr.responseText)); }
                        catch (e) { reject(e); }
                    } else {
                        reject(new Error('HTTP ' + xhr.status));
                    }
                };
                xhr.onerror = function () { reject(new Error('Network error during metadata read')); };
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
            const ls = getLockedState(prefix);

            if (ls.xhr) {
                try { ls.xhr.abort(); } catch (e) {}
                ls.xhr = null;
            }
            const inspectToken = ++ls.inspectToken;

            clearLockedBook(prefix);
            ls.inspectPromise = null;
            setFileInspectLoading(prefix, false, '');
            if (confirmEl) confirmEl.value = '0';
            if (inspectedEl) inspectedEl.value = '0';
            renderDuplicateWarningBox(prefix, []);

            if (!file) {
                if (statusBox) statusBox.style.display = 'none';
                setCoverPortraitPreview(prefix, '', '');
                return;
            }

            const baseTitle = file.name.replace(/\.[^.]+$/, '').replace(/[_]+/g, ' ').replace(/\s+/g, ' ').trim();
            if (EBOOK_UPLOAD_LIMITS.max_bytes > 0 && file.size > EBOOK_UPLOAD_LIMITS.max_bytes) {
                applyMetadataToInputs(prefix, {}, baseTitle, true);
                setMetaStatusBox(statusBox, 'warning', 'File size (' + formatUploadByteSize(file.size) + ') exceeds the server HTTP upload limit (' + EBOOK_UPLOAD_LIMITS.max_label + ').');
                return;
            }

            if (/\.pdf$/i.test(file.name) && file.size <= EBOOK_UPLOAD_LIMITS.cover_bytes) {
                renderPdfPage1PreviewOnly(file, prefix, inspectToken);
            } else {
                setCoverPortraitPreview(prefix, '', 'Reading embedded cover...');
            }

            const isLargeFile = (file.size >= EBOOK_UPLOAD_LIMITS.large_warn_bytes);
            const sizeText    = formatUploadByteSize(file.size);
            const boxKind     = isLargeFile ? 'large_loading' : 'loading';

            setFileInspectLoading(prefix, true, isLargeFile ? 'Loading large file...' : 'Reading tags...');
            setMetaStatusBox(statusBox, boxKind, 'Reading PDF/EPUB metadata (' + sizeText + ')...', {
                spinner: true,
                progress: 0,
                indeterminate: !isLargeFile
            });

            const req = uploadInspectXhr(file, function (loaded, total) {
                if (ls.inspectToken !== inspectToken) return;
                const pct = Math.round((loaded / total) * 100);
                setFileInspectLoading(prefix, true, pct < 100 ? ('Reading file (' + pct + '%)...') : 'Extracting tags...');
                setMetaStatusBox(statusBox, boxKind, pct < 100 ? ('Reading PDF/EPUB metadata (' + pct + '%)...') : 'Extracting embedded tags on server...', {
                    spinner: true,
                    progress: pct,
                    indeterminate: pct >= 100
                });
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
                    markLockedBook(prefix, data.message, true);
                    setCoverPortraitPreview(prefix, '', 'Password-protected e-books are not accepted.');
                    return;
                }
                applyMetadataToInputs(prefix, data.metadata || {}, data.fallback_title || baseTitle, true);
                if (data.cover_preview) {
                    setCoverPortraitPreview(prefix, data.cover_preview, 'Live EPUB cover preview (streamed directly from file).');
                }
                if (inspectedEl) inspectedEl.value = '1';
                setMetaStatusBox(statusBox, 'success', data.message);
            })();
            ls.inspectPromise = doInspect;
            try {
                await doInspect;
            } catch (err) {
                if (ls.inspectToken !== inspectToken || (err && err.name === 'AbortError')) return;
                if (!isLockedBook(prefix)) {
                    applyMetadataToInputs(prefix, {}, baseTitle, true);
                    setMetaStatusBox(statusBox, 'info', 'Could not preview embedded tags; Title pre-filled from filename.');
                }
            } finally {
                if (ls.inspectToken === inspectToken) {
                    ls.xhr = null;
                    if (ls.inspectPromise === doInspect) ls.inspectPromise = null;
                    setFileInspectLoading(prefix, false, '');
                }
            }
        }
    </script>
        <?php
    endif;
}

/**
 * Render the shared Edit E-Book Metadata Modal (writes directly to the NAS `.pdf` / `.epub` file).
 */
function renderEditEbookModal(array $establishedSubjects = []): void {
    renderSubjectDatalistAndJs($establishedSubjects);
    ?>
    <div class="modal-backdrop" id="editBookModal">
        <div class="modal-card modal-ebook">
            <div class="modal-header">
                <h3 class="modal-title">Edit E-Book Metadata</h3>
                <button type="button" class="modal-close" onclick="document.getElementById('editBookModal').classList.remove('open')">&times;</button>
            </div>

            <form method="POST" action="ebooks.php" onsubmit="return handleEditBookSubmit(event, this)">
                <input type="hidden" name="action" value="edit_ebook">
                <input type="hidden" id="ed_book_code" name="book_code" value="">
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
                        <input type="text" id="ed_title" name="title" required>
                    </div>

                    <div class="form-group">
                        <label for="ed_subject">Subject</label>
                        <?php renderSubjectComboPicker('ed_'); ?>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="ed_author">Author</label>
                            <input type="text" id="ed_author" name="author">
                        </div>

                        <div class="form-group">
                            <label for="ed_publisher">Place of Publication / Publisher</label>
                            <input type="text" id="ed_publisher" name="publisher">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="ed_year_ed">Year Published / Edition</label>
                            <input type="text" id="ed_year_ed" name="year_published_edition" maxlength="100" placeholder="e.g. 2024 or 2024 / 4th ed.">
                        </div>

                        <div class="form-group">
                            <label for="ed_language">Language</label>
                            <input type="text" id="ed_language" name="language" maxlength="50" placeholder="e.g. English">
                        </div>
                    </div>

                    <div class="form-row" style="align-items: start;">
                        <div class="form-group">
                            <label for="ed_isbn">ISBN</label>
                            <input type="text" id="ed_isbn" name="isbn" maxlength="50" placeholder="e.g. 9780446581523">
                        </div>

                        <div class="form-group">
                            <label for="ed_tags_input">Tags</label>
                            <?php renderTagPillInput('ed_'); ?>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="ed_desc">Description</label>
                        <textarea id="ed_desc" name="description" rows="3"></textarea>
                    </div>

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
        window.__libLiveMetaCache = window.__libLiveMetaCache || new Map();
        let editModalLoadToken = 0;

        async function fetchSingleNasFileMetadata(bookCode) {
            const key = String(bookCode || '').trim().toUpperCase();
            if (!key) return null;
            if (window.__libLiveMetaCache.has(key)) {
                return window.__libLiveMetaCache.get(key);
            }
            const fd = new FormData();
            fd.append('action', 'read_ebook_file_metadata');
            fd.append('book_code', key);
            const res = await fetch('ebooks.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: fd
            });
            const data = await res.json();
            if (data && data.ok && !data.locked && data.metadata) {
                window.__libLiveMetaCache.set(key, data.metadata);
                return data.metadata;
            }
            return null;
        }

        function openEditBookModal(book) {
            const code = String(book.book_code || '').trim();
            const myToken = ++editModalLoadToken;

            document.getElementById('ed_book_code').value = code;
            document.getElementById('ed_confirm_duplicate').value = '0';
            document.getElementById('ed_title').value = book.title || '';
            const edSubjInput = document.getElementById('ed_subject');
            if (edSubjInput) edSubjInput.value = book.subject || '';
            if (window.JHCSCSubjectPicker) window.JHCSCSubjectPicker.syncUI('ed_');
            document.getElementById('ed_author').value = book.author || '';
            document.getElementById('ed_publisher').value = book.publisher || '';
            document.getElementById('ed_year_ed').value = book.year_published_edition || '';
            document.getElementById('ed_language').value = book.language || '';
            document.getElementById('ed_isbn').value = book.isbn || '';
            if (window.JHCSCTagInput) window.JHCSCTagInput.setFromString('ed_', book.tags || '');
            else document.getElementById('ed_tags').value = book.tags || '';
            document.getElementById('ed_desc').value = book.description || '';
            document.getElementById('ed_file_path').value = book.file_path || '';
            const st = document.getElementById('ed_meta_status');
            if (st) st.style.display = 'none';
            renderDuplicateWarningBox('ed_', []);
            document.getElementById('editBookModal').classList.add('open');

            // Auto-load non-cached fields (`publisher`, `language`, `description`) live from the single NAS file
            if (code && !book.description && !book.publisher && !book.language) {
                const submitBtn = document.getElementById('ed_submit_btn');
                if (submitBtn) {
                    submitBtn.disabled = true;
                    setUploadButtonContent(submitBtn, true, 'Loading NAS Fields...');
                }
                fetchSingleNasFileMetadata(code).then(function (liveMeta) {
                    if (editModalLoadToken !== myToken) return;
                    if (liveMeta) {
                        const pubEl  = document.getElementById('ed_publisher');
                        const langEl = document.getElementById('ed_language');
                        const descEl = document.getElementById('ed_desc');
                        if (pubEl && !pubEl.value) pubEl.value = liveMeta.publisher || '';
                        if (langEl && !langEl.value) langEl.value = liveMeta.language || '';
                        if (descEl && !descEl.value) descEl.value = liveMeta.description || '';
                    }
                }).catch(function () {}).finally(function () {
                    if (editModalLoadToken === myToken && submitBtn) {
                        submitBtn.disabled = false;
                        setUploadButtonContent(submitBtn, false, 'Save Changes');
                    }
                });
            }
        }

        async function handleEditBookSubmit(event, form) {
            if (window.JHCSCTagInput) window.JHCSCTagInput.commitPending('ed_');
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
                setUploadButtonContent(submitBtn, true, 'Saving to NAS...');
            }
            if (confirmEl) confirmEl.value = '1';
            form.submit();
            return true;
        }

        async function readExistingBookFileMetadata() {
            const bookCode = document.getElementById('ed_book_code').value;
            const statusBox = document.getElementById('ed_meta_status');
            const btn = document.getElementById('ed_read_meta_btn');
            if (!bookCode) return;

            if (btn) btn.disabled = true;
            setMetaStatusBox(statusBox, 'info', 'Reading embedded metadata from NAS file...');
            try {
                const fd = new FormData();
                fd.append('action', 'read_ebook_file_metadata');
                fd.append('book_code', bookCode);
                const res = await fetch('ebooks.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd
                });
                const data = await res.json();
                if (!data.ok || data.locked) {
                    setMetaStatusBox(statusBox, 'warning', data.message || 'Unable to read NAS file metadata.');
                    return;
                }
                const count = applyMetadataToInputs('ed_', data.metadata || {}, '', false);
                if (count > 0) {
                    setMetaStatusBox(statusBox, 'success', 'Loaded ' + count + ' non-empty metadata field(s) directly from the NAS file.');
                } else {
                    setMetaStatusBox(statusBox, 'info', 'No non-empty embedded tags were found inside this file.');
                }
            } catch (err) {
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
        let viewModalLoadToken = 0;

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
            if (coverFormat) coverFormat.textContent = format;
            if (typeof window.renderModalLiveCover === 'function') {
                window.renderModalLiveCover(currentViewBook.book_code || '', format, coverImg, coverPlaceholder);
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
            setViewMetaField('vw_author', currentViewBook.author, 'Not specified');
            const needLiveRead = !!(currentViewBook.book_code && !currentViewBook.description && !currentViewBook.publisher && !currentViewBook.language);
            setViewMetaField('vw_publisher', currentViewBook.publisher, needLiveRead ? 'Reading from NAS file...' : 'Not specified');
            setViewMetaField('vw_year_ed', currentViewBook.year_published_edition, 'Not specified');
            setViewMetaField('vw_language', currentViewBook.language, needLiveRead ? 'Reading from NAS file...' : 'Not specified');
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
            setViewMetaField('vw_description', currentViewBook.description, needLiveRead ? 'Reading summary from NAS file...' : 'No description provided.');

            document.getElementById('vw_file_path').textContent = currentViewBook.file_path || 'Not set';
            document.getElementById('vw_read_link').href = 'reader.php?code=' + encodeURIComponent(currentViewBook.book_code || '');

            document.getElementById('viewBookModal').classList.add('open');

            if (needLiveRead && typeof fetchSingleNasFileMetadata === 'function') {
                const myViewToken = ++viewModalLoadToken;
                const codeForView = currentViewBook.book_code;
                fetchSingleNasFileMetadata(codeForView).then(function (liveMeta) {
                    if (viewModalLoadToken !== myViewToken) return;
                    if (liveMeta) {
                        currentViewBook.publisher   = liveMeta.publisher || '';
                        currentViewBook.language    = liveMeta.language || '';
                        currentViewBook.description = liveMeta.description || '';
                    }
                    setViewMetaField('vw_publisher', currentViewBook.publisher, 'Not specified');
                    setViewMetaField('vw_language', currentViewBook.language, 'Not specified');
                    setViewMetaField('vw_description', currentViewBook.description, 'No description provided.');
                }).catch(function () {
                    if (viewModalLoadToken !== myViewToken) return;
                    setViewMetaField('vw_publisher', '', 'Not specified');
                    setViewMetaField('vw_language', '', 'Not specified');
                    setViewMetaField('vw_description', '', 'No description provided.');
                });
            }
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
            if (viewModal && e.target === viewModal) closeViewBookModal();
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeViewBookModal();
        });
    </script>
    <?php
}
