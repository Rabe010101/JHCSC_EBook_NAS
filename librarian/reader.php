<?php
/**
 * librarian/reader.php — Built-In PDF & EPUB Reader for Librarians
 * Allows administrators to preview and read full e-book contents directly from NAS storage.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/nas_helper.php';

if (empty($_SESSION['role']) || $_SESSION['role'] !== 'librarian') {
    header('Location: ../index.php');
    exit;
}

$ebookId = (int) ($_GET['ebook_id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT e.*,
           s.subject_name AS subject,
           s.campus
    FROM ebooks e
    INNER JOIN subjects s ON s.subject_id = e.subject_id
    WHERE e.ebook_id = ?
    LIMIT 1
");
$stmt->execute([$ebookId]);
$ebook = $stmt->fetch();

if (!$ebook) {
    setFlashToast('error', 'E-Book record not found.');
    header('Location: ebooks.php');
    exit;
}

$filePath   = resolveEbookPhysicalPath($ebook['file_path']);
$fileExists = is_file($filePath);
$ext        = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
$isEpub     = ($ext === 'epub');

/**
 * Extract readable HTML chapters from an .epub file using ZipArchive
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
        $cleanPath = preg_replace('/#.*$/', '', $internalPath);
        $rawHtml   = $zip->getFromName($cleanPath);
        if ($rawHtml === false) {
            continue;
        }

        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $rawHtml, $bodyMatch)) {
            $bodyHtml = $bodyMatch[1];
        } else {
            $bodyHtml = $rawHtml;
        }

        $cleanHtml = strip_tags($bodyHtml, '<h1><h2><h3><h4><h5><h6><p><br><blockquote><ul><ol><li><em><i><strong><b><u><hr><table><thead><tbody><tr><th><td><span><div>');
        $textCheck = trim(html_entity_decode(strip_tags($cleanHtml)));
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
    $currentEpubChapter = max(1, min($totalChapters, (int) ($_GET['page'] ?? 1)));
}

// Fallback return URL
$returnUrl = !empty($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'ebooks.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($ebook['title']) ?> — Reader Preview</title>
    <link rel="icon" type="image/png" sizes="32x32" href="../assets/icons/favicon-32.png">
    <link rel="stylesheet" href="../assets/css/style.css?v=59">
    <script src="../assets/js/reader-helpers.js?v=1"></script>
</head>
<body style="background: #1E293B;">
    <header class="reader-toolbar">
        <div class="reader-toolbar-left">
            <a href="<?= htmlspecialchars($returnUrl) ?>" class="reader-btn">&larr; Back</a>
            <div class="reader-toolbar-meta">
                <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <span class="reader-toolbar-title">
                        <?= htmlspecialchars($ebook['title']) ?>
                    </span>
                    <span style="font-size: 0.72rem; padding: 0.15rem 0.55rem; background: #064E3B; color: #6EE7B7; border-radius: 999px; font-weight: 700;">
                        Librarian Preview
                    </span>
                </div>
                <div class="reader-toolbar-sub">
                    <?= htmlspecialchars($ebook['subject']) ?>
                    <?php if (!empty($ebook['author'])): ?> &bull; <?= htmlspecialchars($ebook['author']) ?><?php endif; ?>
                    &bull; <?= strtoupper($ext) ?>
                </div>
            </div>
        </div>

        <?php if ($fileExists && !$isEpub): ?>
            <!-- PDF Reader Toolbar -->
            <div class="reader-controls">
                <div class="reader-page-pill">
                    <span>Page <strong id="page-current">1</strong> of <strong id="page-total">...</strong></span>
                </div>

                <span class="reader-divider">|</span>

                <button type="button" class="reader-btn" onclick="changeZoom(-0.2)" title="Zoom Out">&minus;</button>
                <span id="zoom-label" style="font-size: 0.8rem; min-width: 44px; text-align: center; color: #F8FAFC;">100%</span>
                <button type="button" class="reader-btn" onclick="changeZoom(0.2)" title="Zoom In">&plus;</button>
                <button type="button" class="reader-btn" onclick="resetZoom()" title="Reset Zoom">Fit</button>
            </div>
        <?php elseif ($fileExists && $isEpub): ?>
            <!-- EPUB Reader Toolbar -->
            <div class="reader-controls">
                <div class="reader-page-pill">
                    <span>Section <strong id="epub-section-current"><?= (int) $currentEpubChapter ?></strong> of <strong><?= (int) $totalChapters ?></strong></span>
                </div>
            </div>
        <?php endif; ?>
    </header>

    <main class="reader-stage">
        <?php if (!$fileExists): ?>
            <div class="card" style="max-width: 480px; text-align: center; margin-top: 3rem;">
                <h2 style="font-size: 1.1rem; color: var(--danger); margin-bottom: 0.5rem;">File Not Found</h2>
                <p style="font-size: 0.88rem; color: var(--text-muted); margin-bottom: 1rem;">
                    The e-book file could not be located on the NAS storage path:<br>
                    <code style="word-break: break-all; font-size: 0.8rem;"><?= htmlspecialchars($filePath) ?></code>
                </p>
                <a href="<?= htmlspecialchars($returnUrl) ?>" class="btn btn-green">&larr; Go Back</a>
            </div>
        <?php elseif ($isEpub): ?>
            <?php if (!empty($epubChapters)): ?>
                <div class="epub-continuous-wrap" id="epub-continuous-wrap">
                    <?php foreach ($epubChapters as $idx => $chapterHtml): ?>
                        <?php $secNum = $idx + 1; ?>
                        <article class="epub-paper epub-section-slot" id="epub-section-<?= $secNum ?>" data-section="<?= $secNum ?>">
                            <div class="epub-section-header">
                                <span><?= htmlspecialchars($ebook['title']) ?></span>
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
            <div id="pdf-loading" style="color: #E2E8F0; font-size: 0.92rem; margin: 2.5rem 0; text-align: center;">
                <div style="font-weight: 600; margin-bottom: 0.35rem;">Loading E-Book...</div>
                <div style="font-size: 0.8rem; color: #94A3B8;">Streaming directly from NAS storage</div>
            </div>
            <div class="pdf-pages-stack" id="pdf-pages-stack"></div>
        <?php endif; ?>
    </main>

    <?php if ($fileExists && $isEpub): ?>
        <script>
            const totalSections = <?= (int) $totalChapters ?>;
            let currentSection = <?= (int) $currentEpubChapter ?>;
            let isProgrammaticScroll = false;

            const sectionCurrentEl = document.getElementById('epub-section-current');
            const sectionEls = Array.from(document.querySelectorAll('.epub-section-slot'));

            function updateEpubToolbar(sec) {
                currentSection = sec;
                if (sectionCurrentEl) {
                    sectionCurrentEl.textContent = sec;
                }
            }

            function scrollToSection(secNum, smooth) {
                const target = Math.max(1, Math.min(totalSections, secNum));
                const el = document.getElementById('epub-section-' + target);
                if (!el) return;
                isProgrammaticScroll = true;
                updateEpubToolbar(target);
                el.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
                setTimeout(function() { isProgrammaticScroll = false; }, smooth ? 550 : 120);
            }

            ['touchstart', 'wheel', 'pointerdown'].forEach(function(evt) {
                window.addEventListener(evt, function() { isProgrammaticScroll = false; }, { passive: true });
            });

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
            pdfjsLib.GlobalWorkerOptions.workerSrc = '../assets/js/vendor/pdf.worker.min.js';

            const pdfUrl = 'stream.php?ebook_id=<?= (int) $ebookId ?>';
            let pdfDoc = null;
            let pageNum = 1;
            let basePageWidth = 612;
            let basePageHeight = 792;
            let scale = (window.innerWidth <= 860) ? 1.0 : 1.2;
            let defaultWidth = 734;
            let defaultHeight = 950;
            let pageObserver = null;
            let isProgrammaticScroll = false;
            let slotEls = [];
            let programmaticUnlockTimer = null;

            const stageEl = document.querySelector('.reader-stage');
            const stackEl = document.getElementById('pdf-pages-stack');

            function cancelProgrammaticScroll() {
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
                programmaticUnlockTimer = setTimeout(function() {
                    programmaticUnlockTimer = null;
                    isProgrammaticScroll = false;
                }, smooth ? 550 : 120);
            }

            function applyZoom(newScale) {
                if (!pdfDoc) return;
                const anchorPage = pageNum;
                scale = newScale;
                ReaderHelpers.setZoomOverflowState(stageEl, scale);
                if (zoomLabelEl) {
                    zoomLabelEl.textContent = Math.round(scale * 100) + '%';
                }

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
                const newScale = Math.round((scale + delta) * 10) / 10;
                if (newScale >= 0.6 && newScale <= 3.0) {
                    applyZoom(newScale);
                }
            }

            function resetZoom() {
                applyZoom(window.innerWidth <= 860 ? 1.0 : 1.2);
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
                applyZoom(scale);
            }, 220);

            const loadingTask = pdfjsLib.getDocument({
                url: pdfUrl,
                cMapUrl: '../assets/js/vendor/cmaps/',
                cMapPacked: true
            });

            loadingTask.promise.then(function(doc) {
                pdfDoc = doc;
                document.getElementById('page-total').textContent = doc.numPages;

                return pdfDoc.getPage(1).then(function(firstPage) {
                    const vp1 = firstPage.getViewport({ scale: 1.0 });
                    basePageWidth = vp1.width;
                    basePageHeight = vp1.height;
                    ReaderHelpers.setZoomOverflowState(stageEl, scale);
                    const dims = computeEffectiveDimensions(basePageWidth, basePageHeight);
                    defaultWidth = dims.width;
                    defaultHeight = dims.height;

                    buildPageSlots();
                    if (loadingEl) loadingEl.style.display = 'none';
                    updateToolbarControls(1);
                    renderSinglePageSlot(1);
                    if (pdfDoc.numPages >= 2) renderSinglePageSlot(2);
                });
            }).catch(function(err) {
                if (loadingEl) {
                    loadingEl.innerHTML =
                        '<div style="color: #F87171; font-weight: 600;">Failed to load PDF document</div>' +
                        '<div style="font-size: 0.8rem; color: #CBD5E1; margin-top: 0.35rem;">' + (err.message || 'Stream error') + '</div>';
                }
            });
        </script>
    <?php endif; ?>
</body>
</html>
