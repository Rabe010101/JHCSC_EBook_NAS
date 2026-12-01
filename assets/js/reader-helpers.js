// assets/js/reader-helpers.js — Shared smooth scroll tracking, width-only resize & zero-jump rendering for PDF/EPUB readers
(function (global) {
    function findVisibleIndex(items, probeY) {
        const len = items.length;
        if (len === 0) return 0;

        let low = 0;
        let high = len - 1;
        let candidate = 0;

        while (low <= high) {
            const mid = (low + high) >> 1;
            const rect = items[mid].getBoundingClientRect();
            if (rect.top <= probeY) {
                candidate = mid;
                if (rect.bottom >= probeY) {
                    return mid;
                }
                low = mid + 1;
            } else {
                high = mid - 1;
            }
        }
        return candidate;
    }

    function attachScrollPageTracker(getItems, getCurrentNum, onNumChange, isLocked, probeRatio) {
        let rafPending = false;

        function evaluate() {
            rafPending = false;
            if (isLocked && isLocked()) return;
            const items = getItems();
            if (!items || items.length === 0) return;

            const probeY = typeof probeRatio === 'function'
                ? probeRatio()
                : Math.round(window.innerHeight * (probeRatio || 0.35));
            const nextNum = findVisibleIndex(items, probeY) + 1;

            if (nextNum !== getCurrentNum()) {
                onNumChange(nextNum);
            }
        }

        window.addEventListener('scroll', function () {
            if (rafPending) return;
            rafPending = true;
            requestAnimationFrame(evaluate);
        }, { passive: true });
    }

    function attachWidthResizeListener(onWidthChange, delayMs) {
        let lastWidth = window.innerWidth;
        let timer = null;

        window.addEventListener('resize', function () {
            const curWidth = window.innerWidth;
            if (curWidth === lastWidth) {
                return;
            }
            lastWidth = curWidth;
            if (timer) clearTimeout(timer);
            timer = setTimeout(function () {
                onWidthChange(curWidth);
            }, delayMs || 220);
        });
    }

    function updateSlotBoundsPreservingScroll(slot, newWidth, newHeight, isProgrammatic) {
        const oldRect = slot.getBoundingClientRect();
        const oldHeight = oldRect.height;

        slot.style.width = newWidth + 'px';
        slot.style.minHeight = newHeight + 'px';

        if (!isProgrammatic && oldHeight > 0 && oldRect.bottom < 120) {
            const newHeightActual = slot.getBoundingClientRect().height;
            const delta = Math.round(newHeightActual - oldHeight);
            if (delta !== 0) {
                window.scrollBy(0, delta);
            }
        }
    }

    function computePageDimensions(pageWidthAt1, pageHeightAt1, scale) {
        const vw = document.documentElement.clientWidth || window.innerWidth;
        const pad = vw <= 640 ? 12 : 36;
        const availW = Math.max(260, vw - pad);
        let displayWidth;

        if (vw <= 860) {
            displayWidth = Math.floor(availW * scale);
        } else {
            displayWidth = Math.floor(Math.min(pageWidthAt1 * scale, availW * Math.max(1, scale / 1.2)));
        }
        const ratio = pageHeightAt1 / Math.max(1, pageWidthAt1);
        const displayHeight = Math.round(displayWidth * ratio);
        return { width: displayWidth, height: displayHeight };
    }

    function setZoomOverflowState(stageEl, scale) {
        if (!stageEl) return;
        stageEl.classList.toggle('is-zoomed', scale > 1.05);
    }

    global.ReaderHelpers = {
        findVisibleIndex: findVisibleIndex,
        attachScrollPageTracker: attachScrollPageTracker,
        attachWidthResizeListener: attachWidthResizeListener,
        updateSlotBoundsPreservingScroll: updateSlotBoundsPreservingScroll,
        computePageDimensions: computePageDimensions,
        setZoomOverflowState: setZoomOverflowState
    };
})(window);
