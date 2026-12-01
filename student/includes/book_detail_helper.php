<?php
/**
 * student/includes/book_detail_helper.php — Shared Student Catalog Card & Modal Helpers
 * Used by `student/browse.php` and `student/favorites.php` to avoid duplicating
 * bibliographic formatting, payload serialization, and the Book Details modal/JS.
 */

/**
 * Build payload array passed to `openBookDetailModal(...)` for an e-book card.
 */
function buildStudentBookPayload(array $book, string $ext, bool $hasCover, bool $isFav, ?array $activeLn): array {
    return [
        'ebook_id'               => (int) $book['ebook_id'],
        'title'                  => (string) ($book['title'] ?? ''),
        'author'                 => (string) ($book['author'] ?? ''),
        'publisher'              => (string) ($book['publisher'] ?? ''),
        'year_published_edition' => (string) ($book['year_published_edition'] ?? ''),
        'language'               => (string) ($book['language'] ?? ''),
        'isbn'                   => (string) ($book['isbn'] ?? ''),
        'tags'                   => (string) ($book['tags'] ?? ''),
        'subject'                => (string) ($book['subject'] ?? ''),
        'format'                 => $ext ?: 'PDF',
        'description'            => (string) ($book['description'] ?? ''),
        'cover_image'            => $hasCover ? ('../' . $book['cover_image']) : '',
        'is_fav'                 => $isFav,
        'is_borrowed'            => !empty($activeLn),
        'has_read'               => !empty($activeLn['has_read']),
        'loan_id'                => $activeLn ? (int) $activeLn['loan_id'] : 0,
        'remaining_time'         => $activeLn ? formatRemainingTime($activeLn['expires_at']) : '',
        'last_page'              => $activeLn ? (int) $activeLn['last_page'] : 1,
    ];
}

/**
 * Build HTML-escaped searchable text across bibliographic fields for live filtering.
 */
function buildStudentBookSearchText(array $book): string {
    $parts = [
        $book['title'] ?? '',
        $book['author'] ?? '',
        $book['publisher'] ?? '',
        $book['year_published_edition'] ?? '',
        $book['language'] ?? '',
        $book['isbn'] ?? '',
        $book['tags'] ?? '',
        $book['subject'] ?? '',
    ];
    return htmlspecialchars(trim(implode(' ', array_filter($parts, static function ($v) {
        return $v !== '';
    }))), ENT_QUOTES, 'UTF-8');
}

/**
 * Format compact secondary card line (Author & Year Published / Edition).
 */
function formatStudentCardMeta(array $book): string {
    $author = !empty($book['author']) ? htmlspecialchars($book['author']) : 'JHCSC Library Resource';
    $yearEd = trim((string) ($book['year_published_edition'] ?? ''));
    return $yearEd !== '' ? ($author . ' &bull; ' . htmlspecialchars($yearEd)) : $author;
}

/**
 * Render a unified student e-book catalog card across Catalog, My Borrowed Books, and Favorites.
 *
 * Options:
 * - `active_loan` (?array): Active loan row (`loan_id`, `expires_at`, `has_read`, `last_page`).
 * - `expired_loan` (?array): Expired loan row (`expires_at`, `has_read`, `last_page`).
 * - `is_fav` (bool): Whether this book is in the student's favorites.
 * - `card_id` (string): Optional DOM `id` attribute (e.g. `fav-card-12`).
 * - `include_search_attrs` (bool): Include `data-search-item`, `data-subject`, `data-search-text`.
 */
function renderStudentEbookCard(array $book, array $options = []): void {
    $ebookId            = (int) $book['ebook_id'];
    $ext                = strtoupper(pathinfo((string) ($book['file_path'] ?? ''), PATHINFO_EXTENSION));
    $isFav              = !empty($options['is_fav']);
    $activeLn           = $options['active_loan'] ?? null;
    $expiredLn          = $options['expired_loan'] ?? null;
    $cardId             = trim((string) ($options['card_id'] ?? ''));
    $includeSearchAttrs = !empty($options['include_search_attrs']);
    $hasCover           = !empty($book['cover_image']) && is_file(__DIR__ . '/../../' . $book['cover_image']);
    $bookData           = buildStudentBookPayload($book, $ext, $hasCover, $isFav, $activeLn);
    $encodedBookJson    = htmlspecialchars(json_encode($bookData), ENT_QUOTES, 'UTF-8');
    $subjectLabel       = (string) ($book['subject'] ?? 'General');
    ?>
    <div
        class="ebook-card"
        <?= $cardId !== '' ? 'id="' . htmlspecialchars($cardId, ENT_QUOTES, 'UTF-8') . '"' : '' ?>
        <?= $includeSearchAttrs ? 'data-search-item' : '' ?>
        data-ebook-id="<?= $ebookId ?>"
        <?= $includeSearchAttrs ? 'data-subject="' . htmlspecialchars($subjectLabel, ENT_QUOTES, 'UTF-8') . '"' : '' ?>
        data-format="<?= htmlspecialchars(strtolower($ext)) ?>"
        <?= $includeSearchAttrs ? 'data-search-text="' . buildStudentBookSearchText($book) . '"' : '' ?>
        onclick='openBookDetailModal(<?= $encodedBookJson ?>)'
    >
        <div class="ebook-cover-wrap">
            <button
                type="button"
                class="fav-btn <?= $isFav ? 'active' : '' ?>"
                onclick="event.stopPropagation(); toggleFavorite(<?= $ebookId ?>, this)"
                title="<?= $isFav ? 'Remove from Favorites' : 'Add to Favorites' ?>"
                aria-label="<?= $isFav ? 'Remove Favorite' : 'Toggle Favorite' ?>"
            >
                <svg viewBox="0 0 24 24">
                    <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                </svg>
            </button>

            <?php if ($hasCover): ?>
                <img src="../<?= htmlspecialchars($book['cover_image']) ?>" alt="<?= htmlspecialchars($book['title']) ?>">
            <?php else: ?>
                <div class="ebook-cover-placeholder">
                    <svg viewBox="0 0 24 24">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                    </svg>
                    <span style="font-size: 0.72rem; font-weight: 700; opacity: 0.85;">JHCSC E-BOOKS</span>
                </div>
            <?php endif; ?>
        </div>

        <div class="ebook-body">
            <div class="ebook-cat" title="<?= htmlspecialchars($subjectLabel) ?>"><?= htmlspecialchars($subjectLabel) ?></div>
            <h3 class="ebook-title" title="<?= htmlspecialchars($book['title']) ?>">
                <?= htmlspecialchars($book['title']) ?>
            </h3>
            <div class="ebook-meta">
                <?= formatStudentCardMeta($book) ?>
            </div>

            <div class="ebook-footer">
                <?php if ($activeLn): ?>
                    <?php $hasRead = !empty($activeLn['has_read']); ?>
                    <div class="ebook-footer-status">
                        <span class="badge badge-green">
                            <?= htmlspecialchars(formatRemainingTime($activeLn['expires_at'])) ?>
                        </span>
                        <span class="ebook-page-label">
                            <?= $hasRead ? ('Page ' . (int) $activeLn['last_page']) : 'Page 1' ?>
                        </span>
                    </div>
                    <a
                        href="reader.php?loan_id=<?= (int) $activeLn['loan_id'] ?>"
                        class="btn btn-sm btn-green ebook-action-btn"
                        onclick="event.stopPropagation();"
                    >
                        <?= $hasRead ? 'Continue Reading &rarr;' : 'Read Now &rarr;' ?>
                    </a>
                <?php elseif ($expiredLn): ?>
                    <?php $hasRead = !empty($expiredLn['has_read']); ?>
                    <div class="ebook-footer-status">
                        <span class="badge badge-gray">
                            Expired <?= date('M j', strtotime((string) $expiredLn['expires_at'])) ?>
                        </span>
                        <span class="ebook-page-label">
                            <?= $hasRead ? ('Page ' . (int) $expiredLn['last_page']) : 'Not started' ?>
                        </span>
                    </div>
                    <button
                        type="button"
                        class="btn btn-sm btn-secondary ebook-action-btn"
                        onclick='event.stopPropagation(); openBookDetailModal(<?= $encodedBookJson ?>, true)'
                    >
                        Borrow Again
                    </button>
                <?php else: ?>
                    <span class="btn btn-sm btn-secondary ebook-action-btn">
                        View Details &rarr;
                    </span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render the shared Book Details modal and its associated client-side actions.
 *
 * Options:
 * - `defaultIsFav` (bool): Default favorite flag when no card button exists in DOM.
 * - `removeCardOnUnfav` (bool): Remove the card from the grid when unfavorited (favorites page).
 */
function renderStudentBookDetailModal(array $options = []): void {
    $defaultIsFav      = !empty($options['defaultIsFav']);
    $removeCardOnUnfav = !empty($options['removeCardOnUnfav']);
    ?>
<!-- Book Details Modal -->
<div class="modal-backdrop" id="bookDetailModal" onclick="handleModalBackdropClick(event)">
    <div class="modal-card" style="max-width: 620px; width: 95%;">
        <div class="modal-header" style="border-bottom: 1px solid var(--border); padding-bottom: 0.75rem; margin-bottom: 0.5rem;">
            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                <span class="badge badge-green" id="modalSubjectBadge"></span>
            </div>
            <button type="button" class="modal-close" onclick="closeBookDetailModal()">&times;</button>
        </div>

        <div class="book-detail-grid">
            <!-- Left: Cover -->
            <div class="book-detail-cover">
                <img id="modalCoverImg" src="" alt="Book Cover" style="display: none;">
                <div id="modalCoverPlaceholder" class="ebook-cover-placeholder">
                    <svg viewBox="0 0 24 24">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                    </svg>
                    <span style="font-size: 0.72rem; font-weight: 700; opacity: 0.85;">JHCSC E-BOOKS</span>
                </div>
            </div>

            <!-- Right: Information & Action -->
            <div class="book-detail-info">
                <h2 class="book-detail-title" id="modalBookTitle"></h2>
                <div class="book-detail-author" id="modalBookAuthor"></div>

                <div id="modalBookMetaList" style="display: none; flex-direction: column; gap: 0.25rem; font-size: 0.8rem; color: var(--text-muted); margin-bottom: 0.85rem;">
                    <div id="modalBookPublisherRow" style="display: none;">
                        <strong style="color: var(--text); font-weight: 600;">Place of Publication / Publisher:</strong>
                        <span id="modalBookPublisher"></span>
                    </div>
                    <div id="modalBookYearRow" style="display: none;">
                        <strong style="color: var(--text); font-weight: 600;">Year Published / Edition:</strong>
                        <span id="modalBookYear"></span>
                    </div>
                    <div id="modalBookLanguageRow" style="display: none;">
                        <strong style="color: var(--text); font-weight: 600;">Language:</strong>
                        <span id="modalBookLanguage"></span>
                    </div>
                    <div id="modalBookIsbnRow" style="display: none;">
                        <strong style="color: var(--text); font-weight: 600;">ISBN:</strong>
                        <span id="modalBookIsbn"></span>
                    </div>
                </div>

                <div id="modalBookTagsArea" style="display: none; margin-bottom: 0.85rem;">
                    <div class="book-detail-desc-title" style="margin-bottom: 0.35rem;">Tags</div>
                    <div id="modalBookTags" class="book-tags-row"></div>
                </div>

                <div>
                    <div class="book-detail-desc-title">Description</div>
                    <div class="book-detail-desc" id="modalBookDescription"></div>
                </div>

                <!-- Borrow Action Form (if not borrowed) -->
                <div id="modalBorrowArea">
                    <button
                        type="button"
                        id="modalBorrowInitBtn"
                        class="btn btn-green"
                        style="width: 100%; justify-content: center; padding: 0.72rem 1.25rem; font-size: 0.92rem;"
                        onclick="showBorrowConfirmation()"
                    >
                        Borrow
                    </button>

                    <!-- Yes / No Borrow Confirmation Prompt -->
                    <form
                        method="POST"
                        action="browse.php"
                        id="modalBorrowForm"
                        onsubmit="handleBorrowSubmit(event)"
                        style="display: none; margin: 0; background: #F0FDF4; border: 1px solid #86EFAC; border-radius: 10px; padding: 0.85rem 0.95rem;"
                    >
                        <input type="hidden" name="action" value="borrow_ebook">
                        <input type="hidden" name="ebook_id" id="modalBorrowEbookId" value="">
                        <input type="hidden" name="loan_days" value="7">

                        <div style="font-size: 0.82rem; color: #14532D; line-height: 1.45; margin-bottom: 0.75rem; text-align: center;">
                            <strong>Confirm Borrow:</strong> This e-book will be available in your library for <strong>1 week (7 days)</strong> and will automatically expire afterward. Do you want to borrow it?
                        </div>

                        <div style="display: flex; gap: 0.55rem;">
                            <button
                                type="submit"
                                id="modalBorrowBtn"
                                class="btn btn-green"
                                style="flex: 1; justify-content: center; padding: 0.55rem 0.9rem; font-size: 0.86rem;"
                            >
                                Yes
                            </button>
                            <button
                                type="button"
                                class="btn btn-secondary"
                                style="flex: 1; justify-content: center; padding: 0.55rem 0.9rem; font-size: 0.86rem;"
                                onclick="hideBorrowConfirmation()"
                            >
                                No
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Continue Reading (if already active loan) -->
                <div id="modalContinueArea" style="display: none;">
                    <div style="background: #EFF6FF; border: 1px solid #BFDBFE; border-radius: 8px; padding: 0.55rem 0.75rem; margin-bottom: 0.65rem; font-size: 0.8rem; color: #1E40AF; display: flex; justify-content: space-between; align-items: center;">
                        <span>Active Loan: <strong id="modalRemainingTime"></strong></span>
                        <span id="modalLastPageBadge" style="font-weight: 600;">Page 1</span>
                    </div>
                    <a id="modalContinueBtn" href="#" class="btn btn-green" style="width: 100%; justify-content: center; padding: 0.72rem 1.25rem; font-size: 0.92rem;">
                        Continue Reading &rarr;
                    </a>
                </div>

                <!-- Add / Remove Favorite Button -->
                <button type="button" class="modal-fav-btn" id="modalFavBtn" onclick="toggleModalFavorite()">
                    <svg viewBox="0 0 24 24">
                        <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                    </svg>
                    <span id="modalFavText">Add to Favorites</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    const REMOVE_CARD_ON_UNFAV = <?= $removeCardOnUnfav ? 'true' : 'false' ?>;
    let currentModalEbookId = 0;
    let currentModalIsFav = <?= $defaultIsFav ? 'true' : 'false' ?>;

    function updateModalFavButton(isFav) {
        const btn = document.getElementById('modalFavBtn');
        const txt = document.getElementById('modalFavText');
        if (!btn || !txt) return;

        if (isFav) {
            btn.classList.add('active');
            txt.textContent = 'Remove from Favorites';
            btn.title = 'Remove from Favorites';
        } else {
            btn.classList.remove('active');
            txt.textContent = 'Add to Favorites';
            btn.title = 'Add to Favorites';
        }
    }

    function setOptionalMetaRow(rowId, valId, value) {
        const row = document.getElementById(rowId);
        const valEl = document.getElementById(valId);
        if (!row || !valEl) return false;
        const trimmed = (value || '').trim();
        if (trimmed !== '') {
            valEl.textContent = trimmed;
            row.style.display = '';
            return true;
        }
        valEl.textContent = '';
        row.style.display = 'none';
        return false;
    }

    function showBorrowConfirmation() {
        const initBtn = document.getElementById('modalBorrowInitBtn');
        const confirmForm = document.getElementById('modalBorrowForm');
        if (initBtn) initBtn.style.display = 'none';
        if (confirmForm) confirmForm.style.display = 'block';
    }

    function hideBorrowConfirmation() {
        const initBtn = document.getElementById('modalBorrowInitBtn');
        const confirmForm = document.getElementById('modalBorrowForm');
        if (confirmForm) confirmForm.style.display = 'none';
        if (initBtn) initBtn.style.display = '';
    }

    function openBookDetailModal(data, autoConfirmBorrow) {
        currentModalEbookId = data.ebook_id || 0;
        hideBorrowConfirmation();

        const card = document.querySelector(`.ebook-card[data-ebook-id="${currentModalEbookId}"]`);
        if (card) {
            const cardFavBtn = card.querySelector('.fav-btn');
            currentModalIsFav = cardFavBtn ? cardFavBtn.classList.contains('active') : !!data.is_fav;
        } else {
            currentModalIsFav = !!data.is_fav;
        }
        updateModalFavButton(currentModalIsFav);

        const activeLoanId = card && card.dataset.loanId ? parseInt(card.dataset.loanId, 10) : 0;
        const effectiveBorrowed = !!data.is_borrowed || activeLoanId > 0;
        const effectiveLoanId = data.loan_id || activeLoanId;
        const effectiveRemaining = (card && card.dataset.remainingTime) || data.remaining_time || 'Active';

        document.getElementById('modalSubjectBadge').textContent = data.subject || 'General';
        const fmtBadge = document.getElementById('modalFormatBadge');
        if (fmtBadge) fmtBadge.textContent = data.format || 'PDF';
        document.getElementById('modalBookTitle').textContent = data.title || 'Untitled';
        document.getElementById('modalBookAuthor').textContent = data.author ? ('Author: ' + data.author) : 'Author: JHCSC Library Resource';

        const hasPub  = setOptionalMetaRow('modalBookPublisherRow', 'modalBookPublisher', data.publisher);
        const hasYear = setOptionalMetaRow('modalBookYearRow', 'modalBookYear', data.year_published_edition);
        const hasLang = setOptionalMetaRow('modalBookLanguageRow', 'modalBookLanguage', data.language);
        const hasIsbn = setOptionalMetaRow('modalBookIsbnRow', 'modalBookIsbn', data.isbn);
        const metaList = document.getElementById('modalBookMetaList');
        if (metaList) {
            metaList.style.display = (hasPub || hasYear || hasLang || hasIsbn) ? 'flex' : 'none';
        }

        const tagsArea = document.getElementById('modalBookTagsArea');
        const tagsRow  = document.getElementById('modalBookTags');
        if (tagsArea && tagsRow) {
            tagsRow.innerHTML = '';
            const tagItems = String(data.tags || '')
                .split(/[,;]+/)
                .map(function (t) { return t.trim(); })
                .filter(Boolean);
            if (tagItems.length > 0) {
                tagItems.forEach(function (t) {
                    const chip = document.createElement('span');
                    chip.className = 'book-tag-chip';
                    chip.textContent = t;
                    tagsRow.appendChild(chip);
                });
                tagsArea.style.display = 'block';
            } else {
                tagsArea.style.display = 'none';
            }
        }

        const descEl = document.getElementById('modalBookDescription');
        if (data.description && data.description.trim() !== '') {
            descEl.textContent = data.description;
            descEl.style.color = 'var(--text)';
            descEl.style.fontStyle = 'normal';
        } else {
            descEl.textContent = 'No summary or description provided for this e-book.';
            descEl.style.color = 'var(--text-muted)';
            descEl.style.fontStyle = 'italic';
        }

        const coverImg = document.getElementById('modalCoverImg');
        const placeholder = document.getElementById('modalCoverPlaceholder');
        if (data.cover_image) {
            coverImg.src = data.cover_image;
            coverImg.style.display = 'block';
            placeholder.style.display = 'none';
        } else {
            coverImg.src = '';
            coverImg.style.display = 'none';
            placeholder.style.display = 'flex';
        }

        const borrowArea = document.getElementById('modalBorrowArea');
        const continueArea = document.getElementById('modalContinueArea');

        if (effectiveBorrowed) {
            borrowArea.style.display = 'none';
            continueArea.style.display = 'block';
            document.getElementById('modalRemainingTime').textContent = effectiveRemaining;
            if (data.has_read) {
                document.getElementById('modalLastPageBadge').textContent = 'Bookmark: Page ' + (data.last_page || 1);
                document.getElementById('modalContinueBtn').innerHTML = 'Continue Reading &rarr;';
            } else {
                document.getElementById('modalLastPageBadge').textContent = 'Not started yet';
                document.getElementById('modalContinueBtn').innerHTML = 'Read &rarr;';
            }
            document.getElementById('modalContinueBtn').href = 'reader.php?loan_id=' + encodeURIComponent(effectiveLoanId);
        } else {
            borrowArea.style.display = 'block';
            continueArea.style.display = 'none';
            document.getElementById('modalBorrowEbookId').value = data.ebook_id;
            if (autoConfirmBorrow) {
                showBorrowConfirmation();
            }
        }

        const modalEl = document.getElementById('bookDetailModal');
        if (modalEl && !modalEl.classList.contains('open')) {
            modalEl.classList.add('open');
            if (typeof window.setPageScrollLocked === 'function') {
                window.setPageScrollLocked(true);
            }
            const cardEl = modalEl.querySelector('.modal-card');
            if (cardEl) cardEl.scrollTop = 0;
        }
    }

    function closeBookDetailModal() {
        const modalEl = document.getElementById('bookDetailModal');
        if (modalEl && modalEl.classList.contains('open')) {
            modalEl.classList.remove('open');
            if (typeof window.setPageScrollLocked === 'function') {
                window.setPageScrollLocked(false);
            }
        }
    }

    function handleModalBackdropClick(e) {
        if (e.target.id === 'bookDetailModal') {
            closeBookDetailModal();
        }
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeBookDetailModal();
        }
    });

    function removeCardFromFavorites(ebookId) {
        const card = document.getElementById('fav-card-' + ebookId)
            || document.querySelector(`.ebook-card[data-ebook-id="${ebookId}"]`);
        if (!card) return;
        card.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
        card.style.opacity = '0';
        card.style.transform = 'scale(0.95)';
        setTimeout(() => {
            card.remove();
            const remaining = document.querySelectorAll('.ebook-grid .ebook-card');
            if (remaining.length === 0) {
                const paginationBar = document.querySelector('[data-pagination]');
                if (paginationBar) paginationBar.style.display = 'none';

                const grid = document.querySelector('.ebook-grid');
                if (grid) {
                    grid.outerHTML = `
                        <div class="card" style="text-align: center; padding: 3rem 1.5rem; color: var(--text-muted);">
                            <h3 style="font-size: 1.05rem; color: var(--text); margin-bottom: 0.35rem;">No Favorites Yet</h3>
                            <p style="font-size: 0.88rem; margin-bottom: 1.15rem;">
                                Click the heart icon on any book in the catalog to save it here.
                            </p>
                            <a href="browse.php" class="btn btn-green">Explore Catalog</a>
                        </div>
                    `;
                }
            } else {
                const filterForm = document.querySelector('[data-live-filter-form]');
                if (filterForm) {
                    filterForm.dispatchEvent(new Event('submit'));
                }
            }
        }, 250);
    }

    async function sendFavoriteToggle(ebookId) {
        const formData = new FormData();
        formData.append('action', 'toggle_favorite');
        formData.append('ebook_id', ebookId);
        const res = await fetch('browse.php', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: formData
        });
        return res.json();
    }

    async function toggleModalFavorite() {
        if (!currentModalEbookId) return;
        const btn = document.getElementById('modalFavBtn');
        if (btn) btn.disabled = true;

        try {
            const data = await sendFavoriteToggle(currentModalEbookId);
            if (data.ok) {
                currentModalIsFav = !!data.favorited;
                updateModalFavButton(currentModalIsFav);

                const card = document.querySelector(`.ebook-card[data-ebook-id="${currentModalEbookId}"]`);
                if (card) {
                    const cardFavBtn = card.querySelector('.fav-btn');
                    if (cardFavBtn) {
                        cardFavBtn.classList.toggle('active', currentModalIsFav);
                        cardFavBtn.title = currentModalIsFav ? 'Remove from Favorites' : 'Add to Favorites';
                    }
                }

                if (REMOVE_CARD_ON_UNFAV && !currentModalIsFav) {
                    removeCardFromFavorites(currentModalEbookId);
                }

                if (typeof Toast !== 'undefined') {
                    if (currentModalIsFav) {
                        Toast.success('Added to your Favorites.');
                    } else {
                        Toast.info('Removed from your Favorites.');
                    }
                }
            }
        } catch (err) {
            console.error(err);
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function toggleFavorite(ebookId, btn) {
        try {
            const data = await sendFavoriteToggle(ebookId);
            if (data.ok) {
                btn.classList.toggle('active', data.favorited);
                btn.title = data.favorited ? 'Remove from Favorites' : 'Add to Favorites';

                if (currentModalEbookId === ebookId) {
                    currentModalIsFav = !!data.favorited;
                    updateModalFavButton(currentModalIsFav);
                }

                if (REMOVE_CARD_ON_UNFAV && !data.favorited) {
                    removeCardFromFavorites(ebookId);
                }

                if (typeof Toast !== 'undefined') {
                    if (data.favorited) {
                        Toast.success('Added to your Favorites.');
                    } else {
                        Toast.info('Removed from your Favorites.');
                    }
                }
            }
        } catch (err) {
            console.error(err);
        }
    }

    async function handleBorrowSubmit(e) {
        e.preventDefault();
        const btn = document.getElementById('modalBorrowBtn');
        const ebookId = document.getElementById('modalBorrowEbookId').value;
        if (!ebookId) return;

        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Borrowing...';
        }

        try {
            const formData = new FormData();
            formData.append('action', 'borrow_ebook');
            formData.append('ebook_id', ebookId);
            formData.append('loan_days', '7');

            const res = await fetch('browse.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            });
            const data = await res.json();
            if (data.ok) {
                if (typeof Toast !== 'undefined') {
                    Toast.success('E-book borrowed successfully! Added to My Borrowed Books.');
                }

                const borrowArea = document.getElementById('modalBorrowArea');
                const continueArea = document.getElementById('modalContinueArea');
                if (borrowArea && continueArea) {
                    borrowArea.style.display = 'none';
                    continueArea.style.display = 'block';
                    document.getElementById('modalRemainingTime').textContent = data.remaining_time || '7d left';
                    document.getElementById('modalLastPageBadge').textContent = 'Not started yet';
                    document.getElementById('modalContinueBtn').innerHTML = 'Read &rarr;';
                    document.getElementById('modalContinueBtn').href = 'reader.php?loan_id=' + encodeURIComponent(data.loan_id);
                }

                const card = document.querySelector(`.ebook-card[data-ebook-id="${ebookId}"]`);
                if (card) {
                    const safeTime = String(data.remaining_time || '7d left').replace(/[<>&"]/g, '');
                    const safeLoanId = encodeURIComponent(data.loan_id);
                    card.dataset.loanId = String(data.loan_id || '');
                    card.dataset.remainingTime = safeTime;
                    const footer = card.querySelector('.ebook-footer');
                    if (footer) {
                        footer.innerHTML = `
                            <div class="ebook-footer-status">
                                <span class="badge badge-green">${safeTime}</span>
                                <span class="ebook-page-label">Page 1</span>
                            </div>
                            <a href="reader.php?loan_id=${safeLoanId}" class="btn btn-sm btn-green ebook-action-btn" onclick="event.stopPropagation();">
                                Read Now &rarr;
                            </a>
                        `;
                    }
                }
            } else {
                if (typeof Toast !== 'undefined') {
                    Toast.error(data.message || 'Unable to borrow this e-book.');
                }
            }
        } catch (err) {
            console.error(err);
            document.getElementById('modalBorrowForm').submit();
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Yes';
            }
        }
    }
</script>
<?php
}
