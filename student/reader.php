<?php
/**
 * student/reader.php — Built-In PDF & EPUB Reader with Auto-Bookmarking (`reading_logs`)
 * Verifies an active digital loan (`ebook_loans`), resumes at `reading_logs.last_page`,
 * and saves page progress automatically as the user reads.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/loan_helper.php';
require_once __DIR__ . '/../includes/nas_helper.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: ../index.php');
    exit;
}

$studentId = (int) ($_SESSION['student_id'] ?? 0);
$loanId    = (int) ($_GET['loan_id'] ?? ($_POST['loan_id'] ?? 0));

if ($loanId <= 0) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_page') {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => 'Missing or invalid loan ID.']);
        exit;
    }
    setFlashToast('warning', 'Unable to open e-book because no active loan was found. Please borrow the book first.');
    header('Location: loans.php');
    exit;
}

expireOverdueLoans($pdo);

// Verify active loan ownership via book_code
$stmt = $pdo->prepare("
    SELECT el.loan_id,
           el.book_code,
           el.borrowed_at,
           el.expires_at,
           el.status
    FROM ebook_loans el
    WHERE el.loan_id = ? AND el.student_id = ?
    LIMIT 1
");
$stmt->execute([$loanId, $studentId]);
$loanRow = $stmt->fetch();

if (!$loanRow || $loanRow['status'] !== 'active' || strtotime($loanRow['expires_at']) <= time()) {
    header('Location: loans.php');
    exit;
}

$nasBook = getNasBookByCode((string) $loanRow['book_code']);
if (!$nasBook) {
    header('Location: loans.php');
    exit;
}
$loan = array_merge($nasBook, $loanRow);

// Ensure a `reading_logs` entry exists for this loan_id
$logStmt = $pdo->prepare("SELECT log_id, last_page FROM reading_logs WHERE loan_id = ? ORDER BY log_id DESC LIMIT 1");
$logStmt->execute([$loanId]);
$logRow = $logStmt->fetch();

if (!$logRow) {
    // Check if the student previously read this book_code on an earlier loan and carry over the page
    $prevPageStmt = $pdo->prepare("
        SELECT rl.last_page
        FROM reading_logs rl
        INNER JOIN ebook_loans el ON el.loan_id = rl.loan_id
        WHERE el.student_id = ? AND el.book_code = ? AND el.loan_id != ?
        ORDER BY rl.last_read_at DESC
        LIMIT 1
    ");
    $prevPageStmt->execute([$studentId, $loan['book_code'], $loanId]);
    $startPage = (int) ($prevPageStmt->fetchColumn() ?: 1);
    if ($startPage < 1) {
        $startPage = 1;
    }

    $insLog = $pdo->prepare("INSERT INTO reading_logs (loan_id, last_page, last_read_at) VALUES (?, ?, NOW())");
    $insLog->execute([$loanId, $startPage]);
    $lastPage = $startPage;
} else {
    $lastPage = max(1, (int) $logRow['last_page']);
}

// Handle AJAX Bookmark Save (`action = save_page`)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_page') {
    $newPage = max(1, (int) ($_POST['page'] ?? 1));
    $upd = $pdo->prepare("UPDATE reading_logs SET last_page = ?, last_read_at = NOW() WHERE loan_id = ?");
    $upd->execute([$newPage, $loanId]);

    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'last_page' => $newPage]);
    exit;
}

$filePath   = resolveEbookPhysicalPath($loan['file_path']);
$fileExists = is_file($filePath);
$ext        = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
$isEpub     = ($ext === 'epub');

/**
 * Helper to extract ordered readable HTML chapters from an .epub file via PHP ZipArchive.
 */
function loadEpubChapters(string $epubFilePath): array {
    $chapters = [];
    if (!class_exists('ZipArchive') || !is_file($epubFilePath)) {
        return $chapters;
    }

    $zip = new ZipArchive();
    if ($zip->open($epubFilePath) !== true) {
        return $chapters;
    }

    $OrderedFiles = [];

    // 1. Try reading META-INF/container.xml to locate the .opf manifest & spine
    $containerXml = $zip->getFromName('META-INF/container.xml');
    if ($containerXml !== false && preg_match('/full-path=["\']([^"\']+\.opf)["\']/i', $containerXml, $m)) {
        $opfPath = $m[1];
        $opfDir  = dirname($opfPath);
        if ($opfDir === '.' || $opfDir === '\\') {
            $opfDir = '';
        } else {
            $opfDir .= '/';
        }

        $opfContent = $zip->getFromName($opfPath);
        if ($opfContent !== false) {
            $manifest = [];
            if (preg_match_all('/<item\b[^>]*>/i', $opfContent, $itemMatches)) {
                foreach ($itemMatches[0] as $itemTag) {
                    if (preg_match('/\bid=["\']([^"\']+)["\']/i', $itemTag, $idM) &&
                        preg_match('/\bhref=["\']([^"\']+)["\']/i', $itemTag, $hrefM)) {
                        $manifest[$idM[1]] = urldecode($hrefM[1]);
                    }
                }
            }
            if (preg_match_all('/<itemref\b[^>]*\bidref=["\']([^"\']+)["\'][^>]*>/i', $opfContent, $spineMatches)) {
                foreach ($spineMatches[1] as $idRef) {
                    if (isset($manifest[$idRef])) {
                        $OrderedFiles[] = $opfDir . ltrim($manifest[$idRef], '/');
                    }
                }
            }
        }
    }

    // 2. Fallback: scan zip entries for .xhtml / .html / .htm files
    if (empty($OrderedFiles)) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('/\.(xhtml|html|htm)$/i', $name)) {
                $OrderedFiles[] = $name;
            }
        }
        natsort($OrderedFiles);
        $OrderedFiles = array_values($OrderedFiles);
    }

    foreach ($OrderedFiles as $internalPath) {
        // Strip any anchor fragment (#...)
        $cleanPath = preg_replace('/#.*$/', '', $internalPath);
        $rawHtml   = $zip->getFromName($cleanPath);
        if ($rawHtml === false) {
            continue;
        }

        // Extract <body> content if present
        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $rawHtml, $bodyMatch)) {
            $bodyHtml = $bodyMatch[1];
        } else {
            $bodyHtml = $rawHtml;
        }

        // Allow safe formatting tags for clean reading
        $cleanHtml = strip_tags($bodyHtml, '<h1><h2><h3><h4><h5><h6><p><br><blockquote><ul><ol><li><em><i><strong><b><u><hr><table><thead><tbody><tr><th><td><span><div>');
        $textCheck = trim( html_entity_decode(strip_tags($cleanHtml)) );
        if (mb_strlen($textCheck) > 20) {
            $chapters[] = $cleanHtml;
        }
    }

    $zip->close();
    return $chapters;
}

$epubChapters  = [];
$totalChapters = 0;
$currentEpubChapter = 1;

if ($fileExists && $isEpub) {
    $epubChapters  = loadEpubChapters($filePath);
    $totalChapters = max(1, count($epubChapters));
    if (isset($_GET['page'])) {
        $currentEpubChapter = max(1, min($totalChapters, (int) $_GET['page']));
        $upd = $pdo->prepare("UPDATE reading_logs SET last_page = ?, last_read_at = NOW() WHERE loan_id = ?");
        $upd->execute([$currentEpubChapter, $loanId]);
        $lastPage = $currentEpubChapter;
    } else {
        $currentEpubChapter = max(1, min($totalChapters, $lastPage));
        // Update last_read_at timestamp on open
        $upd = $pdo->prepare("UPDATE reading_logs SET last_read_at = NOW() WHERE loan_id = ?");
        $upd->execute([$loanId]);
    }
} elseif ($fileExists && isset($_GET['page'])) {
    $lastPage = max(1, (int) $_GET['page']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($loan['title']) ?> — JHCSC E-Books Reader</title>
    <link rel="icon" type="image/png" sizes="32x32" href="../assets/icons/favicon-32.png">
    <link rel="stylesheet" href="../assets/css/style.css?v=59">
    <script src="../assets/js/reader-helpers.js?v=1"></script>
</head>
<body style="background: #1E293B;">
    <header class="reader-toolbar">
        <div class="reader-toolbar-left">
            <a href="loans.php" class="reader-btn reader-back-btn" aria-label="Back to My Borrowed Books">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="19" y1="12" x2="5" y2="12"></line>
                    <polyline points="12 19 5 12 12 5"></polyline>
                </svg>
                <span>Back</span>
            </a>
            <div class="reader-toolbar-meta">
                <div class="reader-toolbar-title">
                    <?= htmlspecialchars($loan['title']) ?>
                </div>
                <div class="reader-toolbar-sub">
                    <?= htmlspecialchars($loan['subject']) ?> &bull; <?= htmlspecialchars(formatRemainingTime($loan['expires_at'])) ?>
                </div>
            </div>
        </div>

        <?php if ($fileExists && !$isEpub): ?>
            <!-- PDF Reader Controls (Live Page Counter + Compact Zoom + Smart Bookmark) -->
            <div class="reader-controls-row">
                <div class="reader-controls">
                    <div class="reader-page-pill" title="Current page">
                        <span class="reader-page-word">Page </span><strong id="page-current"><?= (int) $lastPage ?></strong><span class="reader-page-sep"> / </span><strong id="page-total">...</strong>
                    </div>

                    <div class="reader-zoom-group" role="group" aria-label="Zoom controls">
                        <button type="button" class="reader-zoom-btn" onclick="changeZoom(-0.2)" title="Zoom Out" aria-label="Zoom Out">&minus;</button>
                        <span id="zoom-label" class="reader-zoom-val">100%</span>
                        <button type="button" class="reader-zoom-btn" onclick="changeZoom(0.2)" title="Zoom In" aria-label="Zoom In">&plus;</button>
                    </div>
                </div>

                <div class="reader-bookmark-bar">
                    <button
                        type="button"
                        class="reader-saved-pill"
                        id="bookmark-status"
                        style="display: none;"
                        onclick="scrollToPage(savedPage, true)"
                        title="Jump to your saved page"
                    >
                        p.<?= (int) $lastPage ?>
                    </button>
                    <button type="button" class="reader-btn reader-save-btn is-saved" id="btn-save-page" onclick="saveCurrentPage()">
                        Saved p.<?= (int) $lastPage ?>
                    </button>
                </div>
            </div>
        <?php elseif ($fileExists && $isEpub): ?>
            <!-- EPUB Reader Controls (Live Section Counter + Smart Bookmark) -->
            <div class="reader-controls-row">
                <div class="reader-controls">
                    <div class="reader-page-pill" title="Current section">
                        <span class="reader-page-word">Section </span><span class="reader-page-short">Sec </span><strong id="epub-section-current"><?= (int) $currentEpubChapter ?></strong><span class="reader-page-sep"> / </span><strong><?= (int) $totalChapters ?></strong>
                    </div>
                </div>

                <div class="reader-bookmark-bar">
                    <button
                        type="button"
                        class="reader-saved-pill"
                        id="bookmark-status"
                        style="display: none;"
                        onclick="scrollToSection(savedSection, true)"
                        title="Jump to your saved section"
                    >
                        Sec <?= (int) $currentEpubChapter ?>
                    </button>
                    <button type="button" class="reader-btn reader-save-btn is-saved" id="btn-save-page" onclick="saveCurrentSection()">
                        Saved Sec <?= (int) $currentEpubChapter ?>
                    </button>
                </div>
            </div>
        <?php endif; ?>
    </header>

    <main class="reader-stage">
        <?php if (!$fileExists): ?>
            <div class="card" style="max-width: 480px; text-align: center;">
                <h2 style="font-size: 1.1rem; color: var(--danger); margin-bottom: 0.5rem;">File Not Found</h2>
                <p style="font-size: 0.88rem; color: var(--text-muted); margin-bottom: 1rem;">
                    This e-book's file could not be located on the library storage drive. Please notify the Librarian.
                </p>
                <a href="browse.php" class="btn btn-green">Return to Catalog</a>
            </div>
        <?php elseif ($isEpub): ?>
            <?php if (!empty($epubChapters)): ?>
                <div class="epub-continuous-wrap" id="epub-continuous-wrap">
                    <?php foreach ($epubChapters as $idx => $chapterHtml): ?>
                        <?php $secNum = $idx + 1; ?>
                        <article class="epub-paper epub-section-slot" id="epub-section-<?= $secNum ?>" data-section="<?= $secNum ?>">
                            <div class="epub-section-header">
                                <span><?= htmlspecialchars($loan['title']) ?></span>
                                <span>Section <?= $secNum ?> of <?= (int) $totalChapters ?></span>
                            </div>
                            <?= $chapterHtml ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <article class="epub-paper">
                    <p>Unable to extract readable chapters from this EPUB file.</p>
                </article>
            <?php endif; ?>
        <?php else: ?>
            <div id="pdf-loading" style="color: #E2E8F0; font-size: 0.92rem; margin: 2rem 0;">
                Loading e-book pages...
            </div>
            <div class="pdf-pages-stack" id="pdf-pages-stack"></div>
        <?php endif; ?>
    </main>

    <?php if ($fileExists): ?>
        <script>
            function syncReaderBookmarkUI(curPos, savedPos, prefix) {
                const bookmarkStatus = document.getElementById('bookmark-status');
                const saveBtn = document.getElementById('btn-save-page');
                const isSame = (curPos === savedPos);
                if (bookmarkStatus) {
                    bookmarkStatus.textContent = 'Jump ' + prefix + savedPos;
                    bookmarkStatus.style.display = isSame ? 'none' : '';
                }
                if (saveBtn) {
                    saveBtn.classList.toggle('is-saved', isSame);
                    saveBtn.textContent = isSame ? ('Saved ' + prefix + curPos) : ('Save ' + prefix + curPos);
                }
            }
        </script>
    <?php endif; ?>

    <?php if ($fileExists && $isEpub): ?>
        <script>
            if ('scrollRestoration' in history) {
                history.scrollRestoration = 'manual';
            }

            const loanId = <?= (int) $loanId ?>;
            const totalSections = <?= (int) $totalChapters ?>;
            let currentSection = <?= (int) $currentEpubChapter ?>;
            let savedSection = currentSection;
            let isProgrammaticScroll = false;

            const sectionCurrentEl = document.getElementById('epub-section-current');
            const saveBtn = document.getElementById('btn-save-page');
            const sectionEls = Array.from(document.querySelectorAll('.epub-section-slot'));

            function updateEpubToolbar(sec) {
                currentSection = sec;
                if (sectionCurrentEl) {
                    sectionCurrentEl.textContent = sec;
                }
                syncReaderBookmarkUI(sec, savedSection, 'Sec ');
            }

            async function saveCurrentSection() {
                if (saveBtn) {
                    saveBtn.disabled = true;
                    saveBtn.textContent = 'Saving...';
                }
                try {
                    const formData = new FormData();
                    formData.append('action', 'save_page');
                    formData.append('loan_id', loanId);
                    formData.append('page', currentSection);

                    const res = await fetch('reader.php?loan_id=' + loanId, {
                        method: 'POST',
                        body: formData
                    });
                    const data = await res.json();
                    if (data.ok) {
                        savedSection = data.last_page;
                        syncReaderBookmarkUI(currentSection, savedSection, 'Sec ');
                    }
                } catch (e) {
                    console.error('Bookmark update failed:', e);
                    syncReaderBookmarkUI(currentSection, savedSection, 'Sec ');
                } finally {
                    if (saveBtn) saveBtn.disabled = false;
                }
            }

            let epubSnapRaf = 0;
            let epubUnlockTimer = null;

            function cancelEpubProgrammaticScroll() {
                if (epubSnapRaf) {
                    cancelAnimationFrame(epubSnapRaf);
                    epubSnapRaf = 0;
                }
                if (epubUnlockTimer) {
                    clearTimeout(epubUnlockTimer);
                    epubUnlockTimer = null;
                }
                isProgrammaticScroll = false;
            }

            ['touchstart', 'wheel', 'pointerdown'].forEach(function(evt) {
                window.addEventListener(evt, cancelEpubProgrammaticScroll, { passive: true });
            });

            function scrollToSection(secNum, smooth) {
                const target = Math.max(1, Math.min(totalSections, secNum));
                const el = document.getElementById('epub-section-' + target);
                if (!el) return;
                cancelEpubProgrammaticScroll();
                isProgrammaticScroll = true;
                updateEpubToolbar(target);
                el.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
                if (!smooth) {
                    epubSnapRaf = requestAnimationFrame(function() {
                        epubSnapRaf = 0;
                        el.scrollIntoView({ behavior: 'auto', block: 'start' });
                    });
                }
                epubUnlockTimer = setTimeout(function() {
                    epubUnlockTimer = null;
                    isProgrammaticScroll = false;
                }, smooth ? 550 : 350);
            }

            ReaderHelpers.attachScrollPageTracker(
                function() { return sectionEls; },
                function() { return currentSection; },
                updateEpubToolbar,
                function() { return isProgrammaticScroll; },
                function() { return 140; }
            );

            window.addEventListener('DOMContentLoaded', function() {
                updateEpubToolbar(currentSection);
                if (currentSection > 1) {
                    scrollToSection(currentSection, false);
                }
            });
        </script>
    <?php elseif ($fileExists && !$isEpub): ?>
        <script src="../assets/js/vendor/pdf.min.js"></script>
        <script>
            if ('scrollRestoration' in history) {
                history.scrollRestoration = 'manual';
            }

            pdfjsLib.GlobalWorkerOptions.workerSrc = '../assets/js/vendor/pdf.worker.min.js';

            const pdfUrl = 'stream.php?loan_id=<?= (int) $loanId ?>';
            const loanId = <?= (int) $loanId ?>;
            let pdfDoc = null;
            let pageNum = <?= (int) $lastPage ?>;
            let savedPage = pageNum;
            let basePageWidth = 612;
            let basePageHeight = 792;
            let scale = (window.innerWidth <= 860) ? 1.0 : 1.2;
            let defaultWidth = 734;
            let defaultHeight = 950;
            let pageObserver = null;
            let isProgrammaticScroll = false;
            let slotEls = [];
            let programmaticSnapRaf = 0;
            let programmaticSnapTimer = null;
            let programmaticUnlockTimer = null;

            const stageEl = document.querySelector('.reader-stage');
            const stackEl = document.getElementById('pdf-pages-stack');

            function cancelProgrammaticScroll() {
                if (programmaticSnapRaf) {
                    cancelAnimationFrame(programmaticSnapRaf);
                    programmaticSnapRaf = 0;
                }
                if (programmaticSnapTimer) {
                    clearTimeout(programmaticSnapTimer);
                    programmaticSnapTimer = null;
                }
                if (programmaticUnlockTimer) {
                    clearTimeout(programmaticUnlockTimer);
                    programmaticUnlockTimer = null;
                }
                isProgrammaticScroll = false;
            }

            ['touchstart', 'wheel', 'pointerdown'].forEach(function(evt) {
                window.addEventListener(evt, cancelProgrammaticScroll, { passive: true });
            });
            const loadingEl = document.getElementById('pdf-loading');
            const pageCurrentEl = document.getElementById('page-current');
            const zoomLabelEl = document.getElementById('zoom-label');
            const bookmarkStatus = document.getElementById('bookmark-status');
            const saveBtn = document.getElementById('btn-save-page');
            const renderedScaleByPage = {};
            const renderingPages = {};

            if (zoomLabelEl) {
                zoomLabelEl.textContent = Math.round(scale * 100) + '%';
            }

            function computeEffectiveDimensions(pageWidthAt1, pageHeightAt1) {
                return ReaderHelpers.computePageDimensions(pageWidthAt1, pageHeightAt1, scale);
            }

            function updateToolbarControls(num) {
                pageNum = num;
                if (pageCurrentEl) {
                    pageCurrentEl.textContent = num;
                }
                syncReaderBookmarkUI(num, savedPage, 'p.');
            }

            async function saveCurrentPage() {
                if (saveBtn) {
                    saveBtn.disabled = true;
                    saveBtn.textContent = 'Saving...';
                }
                try {
                    const formData = new FormData();
                    formData.append('action', 'save_page');
                    formData.append('loan_id', loanId);
                    formData.append('page', pageNum);

                    const res = await fetch('reader.php?loan_id=' + loanId, {
                        method: 'POST',
                        body: formData
                    });
                    const data = await res.json();
                    if (data.ok) {
                        savedPage = data.last_page;
                        syncReaderBookmarkUI(pageNum, savedPage, 'p.');
                    }
                } catch (e) {
                    console.error('Bookmark update failed:', e);
                    syncReaderBookmarkUI(pageNum, savedPage, 'p.');
                } finally {
                    if (saveBtn) saveBtn.disabled = false;
                }
            }

            function renderSinglePageSlot(num) {
                if (!pdfDoc) return;
                const renderKey = scale + ':' + Math.round(defaultWidth);
                if (renderedScaleByPage[num] === renderKey || renderingPages[num]) return;

                const slot = document.getElementById('pdf-page-' + num);
                if (!slot) return;

                renderingPages[num] = true;

                pdfDoc.getPage(num).then(function(page) {
                    const vp1 = page.getViewport({ scale: 1.0 });
                    const dims = computeEffectiveDimensions(vp1.width, vp1.height);
                    const cssScale = dims.width / Math.max(1, vp1.width);
                    const dpr = Math.min(window.devicePixelRatio || 1, 2);
                    const renderViewport = page.getViewport({ scale: cssScale * dpr });

                    ReaderHelpers.updateSlotBoundsPreservingScroll(slot, dims.width, dims.height, isProgrammaticScroll);

                    let canvas = slot.querySelector('canvas');
                    if (!canvas) {
                        canvas = document.createElement('canvas');
                        const placeholder = slot.querySelector('.pdf-page-placeholder');
                        if (placeholder) placeholder.remove();
                        slot.insertBefore(canvas, slot.firstChild);
                    }

                    canvas.width = Math.round(renderViewport.width);
                    canvas.height = Math.round(renderViewport.height);
                    canvas.style.width = dims.width + 'px';
                    canvas.style.height = dims.height + 'px';
                    const ctx = canvas.getContext('2d');

                    return page.render({
                        canvasContext: ctx,
                        viewport: renderViewport
                    }).promise.then(function() {
                        renderedScaleByPage[num] = renderKey;
                        renderingPages[num] = false;
                        if (loadingEl) loadingEl.style.display = 'none';
                    });
                }).catch(function(err) {
                    renderingPages[num] = false;
                    console.error('Page render error:', err);
                });
            }

            function setupPageObserver() {
                if (pageObserver) {
                    pageObserver.disconnect();
                }
                pageObserver = new IntersectionObserver(function(entries) {
                    entries.forEach(function(entry) {
                        if (entry.isIntersecting) {
                            const num = parseInt(entry.target.getAttribute('data-page'), 10);
                            if (num) renderSinglePageSlot(num);
                        }
                    });
                }, {
                    root: null,
                    rootMargin: '1200px 0px 1200px 0px',
                    threshold: 0.01
                });

                const slots = stackEl.querySelectorAll('.pdf-page-slot');
                slots.forEach(function(slot) {
                    pageObserver.observe(slot);
                });
            }

            function buildPageSlots() {
                stackEl.innerHTML = '';
                const total = pdfDoc.numPages;

                for (let i = 1; i <= total; i++) {
                    const slot = document.createElement('div');
                    slot.className = 'pdf-page-slot';
                    slot.id = 'pdf-page-' + i;
                    slot.setAttribute('data-page', String(i));
                    slot.style.width = Math.round(defaultWidth) + 'px';
                    slot.style.minHeight = Math.round(defaultHeight) + 'px';

                    const placeholder = document.createElement('div');
                    placeholder.className = 'pdf-page-placeholder';
                    placeholder.textContent = 'Loading Page ' + i + '...';
                    slot.appendChild(placeholder);

                    const badge = document.createElement('div');
                    badge.className = 'pdf-page-badge';
                    badge.textContent = 'Page ' + i + ' of ' + total;
                    slot.appendChild(badge);

                    stackEl.appendChild(slot);
                }

                slotEls = Array.from(stackEl.children);
                setupPageObserver();
            }

            function scrollToPage(num, smooth) {
                if (!pdfDoc) return;
                const target = Math.max(1, Math.min(pdfDoc.numPages, num));
                const slot = document.getElementById('pdf-page-' + target);
                if (!slot) return;

                cancelProgrammaticScroll();
                isProgrammaticScroll = true;
                updateToolbarControls(target);
                renderSinglePageSlot(target);
                if (target > 1) renderSinglePageSlot(target - 1);
                if (target < pdfDoc.numPages) renderSinglePageSlot(target + 1);

                slot.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
                if (!smooth) {
                    programmaticSnapRaf = requestAnimationFrame(function() {
                        programmaticSnapRaf = 0;
                        slot.scrollIntoView({ behavior: 'auto', block: 'start' });
                    });
                    programmaticSnapTimer = setTimeout(function() {
                        programmaticSnapTimer = null;
                        slot.scrollIntoView({ behavior: 'auto', block: 'start' });
                    }, 120);
                }

                programmaticUnlockTimer = setTimeout(function() {
                    programmaticUnlockTimer = null;
                    isProgrammaticScroll = false;
                }, smooth ? 550 : 380);
            }

            function applyCurrentScaleToSlots(anchorPage) {
                if (!pdfDoc) return;
                ReaderHelpers.setZoomOverflowState(stageEl, scale);
                const dims = computeEffectiveDimensions(basePageWidth, basePageHeight);
                defaultWidth = dims.width;
                defaultHeight = dims.height;

                slotEls.forEach(function(slot) {
                    slot.style.width = defaultWidth + 'px';
                    slot.style.minHeight = defaultHeight + 'px';
                    const c = slot.querySelector('canvas');
                    if (c) {
                        c.style.width = defaultWidth + 'px';
                        c.style.height = defaultHeight + 'px';
                    }
                });

                Object.keys(renderedScaleByPage).forEach(function(k) {
                    delete renderedScaleByPage[k];
                });

                scrollToPage(anchorPage, false);
                setupPageObserver();
            }

            function changeZoom(delta) {
                if (!pdfDoc) return;
                const anchorPage = pageNum;
                scale = Math.max(0.6, Math.min(2.6, Math.round((scale + delta) * 10) / 10));
                if (zoomLabelEl) {
                    zoomLabelEl.textContent = Math.round(scale * 100) + '%';
                }
                applyCurrentScaleToSlots(anchorPage);
            }

            ReaderHelpers.attachScrollPageTracker(
                function() { return slotEls; },
                function() { return pageNum; },
                updateToolbarControls,
                function() { return isProgrammaticScroll; },
                0.35
            );

            ReaderHelpers.attachWidthResizeListener(function() {
                if (!pdfDoc) return;
                applyCurrentScaleToSlots(pageNum);
            }, 220);

            function loadPdfDocument() {
                if (!loanId || loanId <= 0) {
                    if (loadingEl) {
                        loadingEl.textContent = 'No valid loan ID was found. Please return to your library and borrow the e-book again.';
                    }
                    return;
                }
                if (loadingEl) {
                    loadingEl.style.display = '';
                    loadingEl.textContent = 'Loading e-book...';
                }
                pdfjsLib.getDocument(pdfUrl).promise.then(function(pdfDoc_) {
                    pdfDoc = pdfDoc_;
                    document.getElementById('page-total').textContent = pdfDoc.numPages;

                    if (pageNum > pdfDoc.numPages) {
                        pageNum = pdfDoc.numPages;
                        savedPage = pageNum;
                    }

                    return pdfDoc.getPage(1).then(function(firstPage) {
                        const vp1 = firstPage.getViewport({ scale: 1.0 });
                        basePageWidth = vp1.width;
                        basePageHeight = vp1.height;
                        ReaderHelpers.setZoomOverflowState(stageEl, scale);
                        const dims = computeEffectiveDimensions(basePageWidth, basePageHeight);
                        defaultWidth = dims.width;
                        defaultHeight = dims.height;

                        isProgrammaticScroll = true;
                        buildPageSlots();
                        if (loadingEl) loadingEl.style.display = 'none';
                        updateToolbarControls(pageNum);

                        if (pageNum > 1) {
                            scrollToPage(pageNum, false);
                        } else {
                            renderSinglePageSlot(1);
                            if (pdfDoc.numPages >= 2) renderSinglePageSlot(2);
                            programmaticUnlockTimer = setTimeout(function() {
                                programmaticUnlockTimer = null;
                                isProgrammaticScroll = false;
                            }, 200);
                        }
                    });
                }).catch(function(err) {
                    console.error('PDF stream load failed:', err);
                    if (loadingEl) {
                        loadingEl.innerHTML = 'The server is currently busy or this e-book could not be loaded. <button type="button" class="btn btn-sm btn-green" style="margin-left: 0.6rem;" onclick="loadPdfDocument()">Try Again</button>';
                    }
                });
            }

            loadPdfDocument();
        </script>
    <?php endif; ?>
</body>
</html>
