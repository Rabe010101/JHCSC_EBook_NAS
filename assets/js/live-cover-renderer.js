// assets/js/live-cover-renderer.js — Option 3 Live Page-1 PDF & EPUB Cover Renderer (Zero Cover Storage)
(function () {
    const MAX_CONCURRENT = 2;
    const renderedMemoryMap = new Map(); // In-tab memory only; zero disk/NAS cover files
    const inFlightMap = new Map();
    const queue = [];
    let activeWorkers = 0;
    let observer = null;

    function ensurePdfJsReady() {
        if (window.pdfjsLib) {
            if (window.pdfjsLib.GlobalWorkerOptions && !window.pdfjsLib.GlobalWorkerOptions.workerSrc) {
                window.pdfjsLib.GlobalWorkerOptions.workerSrc = '../assets/js/vendor/pdf.worker.min.js';
            }
            return Promise.resolve(window.pdfjsLib);
        }
        if (window.__pdfJsLoadPromise) {
            return window.__pdfJsLoadPromise;
        }
        window.__pdfJsLoadPromise = new Promise(function (resolve, reject) {
            const script = document.createElement('script');
            script.src = '../assets/js/vendor/pdf.min.js';
            script.onload = function () {
                if (window.pdfjsLib && window.pdfjsLib.GlobalWorkerOptions) {
                    window.pdfjsLib.GlobalWorkerOptions.workerSrc = '../assets/js/vendor/pdf.worker.min.js';
                }
                resolve(window.pdfjsLib);
            };
            script.onerror = function () {
                reject(new Error('Failed to load pdf.js'));
            };
            document.head.appendChild(script);
        });
        return window.__pdfJsLoadPromise;
    }

    function applyCoverToElements(imgEl, placeholderEl, srcUrl) {
        if (!imgEl || !srcUrl) return;
        imgEl.onload = function () {
            imgEl.style.display = 'block';
            if (placeholderEl) placeholderEl.style.display = 'none';
        };
        imgEl.onerror = function () {
            imgEl.style.display = 'none';
            if (placeholderEl) placeholderEl.style.display = 'flex';
        };
        imgEl.src = srcUrl;
    }

    async function renderPdfFirstPageDataUrl(bookCode, targetWidth) {
        const key = String(bookCode || '').toUpperCase();
        if (!key) return '';
        if (renderedMemoryMap.has(key)) {
            return renderedMemoryMap.get(key);
        }
        if (inFlightMap.has(key)) {
            return inFlightMap.get(key);
        }

        const jobPromise = (async function () {
            let loadingTask = null;
            try {
                const pdfLib = await ensurePdfJsReady();
                const streamUrl = '../cover_stream.php?code=' + encodeURIComponent(key);
                loadingTask = pdfLib.getDocument({
                    url: streamUrl,
                    disableAutoFetch: true,
                    disableStream: true
                });
                const pdf = await loadingTask.promise;
                const page = await pdf.getPage(1);

                const baseVp = page.getViewport({ scale: 1 });
                const widthGoal = targetWidth || 300;
                const scale = Math.max(0.35, Math.min(1.6, widthGoal / Math.max(1, baseVp.width)));
                const viewport = page.getViewport({ scale: scale });

                const canvas = document.createElement('canvas');
                canvas.width = Math.round(viewport.width);
                canvas.height = Math.round(viewport.height);
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#FFFFFF';
                ctx.fillRect(0, 0, canvas.width, canvas.height);

                await page.render({ canvasContext: ctx, viewport: viewport }).promise;
                const dataUrl = canvas.toDataURL('image/jpeg', 0.82);
                renderedMemoryMap.set(key, dataUrl);
                canvas.width = 0;
                canvas.height = 0;
                return dataUrl;
            } catch (err) {
                return '';
            } finally {
                inFlightMap.delete(key);
                if (loadingTask && typeof loadingTask.destroy === 'function') {
                    try { await loadingTask.destroy(); } catch (e) {}
                }
            }
        })();

        inFlightMap.set(key, jobPromise);
        return jobPromise;
    }

    function pumpQueue() {
        while (activeWorkers < MAX_CONCURRENT && queue.length > 0) {
            const imgEl = queue.shift();
            if (!imgEl || !imgEl.isConnected || imgEl.dataset.coverLoaded === '1') {
                continue;
            }
            activeWorkers++;
            (async function (el) {
                try {
                    const code = (el.getAttribute('data-live-cover-code') || '').trim();
                    const ext = (el.getAttribute('data-live-cover-ext') || 'pdf').toLowerCase();
                    const wrap = el.parentElement;
                    const placeholder = wrap ? wrap.querySelector('[data-cover-placeholder]') : null;

                    if (!code) return;

                    if (ext === 'epub') {
                        el.dataset.coverLoaded = '1';
                        applyCoverToElements(el, placeholder, '../cover_stream.php?code=' + encodeURIComponent(code));
                        return;
                    }

                    const dataUrl = await renderPdfFirstPageDataUrl(code, 280);
                    if (dataUrl) {
                        el.dataset.coverLoaded = '1';
                        applyCoverToElements(el, placeholder, dataUrl);
                    }
                } finally {
                    activeWorkers--;
                    pumpQueue();
                }
            })(imgEl);
        }
    }

    function enqueueCoverImg(imgEl) {
        if (!imgEl || imgEl.dataset.coverQueued === '1' || imgEl.dataset.coverLoaded === '1') {
            return;
        }
        const code = (imgEl.getAttribute('data-live-cover-code') || '').trim().toUpperCase();
        if (code && renderedMemoryMap.has(code)) {
            const wrap = imgEl.parentElement;
            const placeholder = wrap ? wrap.querySelector('[data-cover-placeholder]') : null;
            imgEl.dataset.coverLoaded = '1';
            applyCoverToElements(imgEl, placeholder, renderedMemoryMap.get(code));
            return;
        }
        imgEl.dataset.coverQueued = '1';
        queue.push(imgEl);
        pumpQueue();
    }

    function getObserver() {
        if (observer || !('IntersectionObserver' in window)) {
            return observer;
        }
        observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    observer.unobserve(entry.target);
                    enqueueCoverImg(entry.target);
                }
            });
        }, { rootMargin: '160px 0px' });
        return observer;
    }

    window.initLiveBookCovers = function (root) {
        const scope = root || document;
        const imgs = scope.querySelectorAll('img[data-live-cover-code]');
        const obs = getObserver();
        imgs.forEach(function (img) {
            if (img.dataset.coverLoaded === '1' || img.dataset.coverObserved === '1') {
                return;
            }
            const wrap = img.parentElement;
            if (wrap && wrap.offsetParent === null) {
                return;
            }
            img.dataset.coverObserved = '1';
            if (obs && wrap) {
                // Observe wrapper since img starts with display: none
                wrap.__coverImgTarget = img;
                obs.observe(wrap);
            } else {
                enqueueCoverImg(img);
            }
        });
    };

    // Support observing either wrapper or img in IntersectionObserver
    const origGetObserver = getObserver;
    observer = null;
    function ensureWrapperObserver() {
        if (observer || !('IntersectionObserver' in window)) {
            return observer;
        }
        observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    observer.unobserve(entry.target);
                    const targetImg = entry.target.__coverImgTarget || entry.target;
                    enqueueCoverImg(targetImg);
                }
            });
        }, { rootMargin: '160px 0px' });
        return observer;
    }

    window.initLiveBookCovers = function (root) {
        const scope = root || document;
        const imgs = scope.querySelectorAll('img[data-live-cover-code]');
        const obs = ensureWrapperObserver();
        imgs.forEach(function (img) {
            if (img.dataset.coverLoaded === '1' || img.dataset.coverObserved === '1') {
                return;
            }
            const wrap = img.parentElement;
            if (wrap && wrap.offsetParent === null) {
                return;
            }
            img.dataset.coverObserved = '1';
            if (obs && wrap) {
                wrap.__coverImgTarget = img;
                obs.observe(wrap);
            } else {
                enqueueCoverImg(img);
            }
        });
    };

    window.renderModalLiveCover = async function (bookCode, formatOrExt, imgEl, placeholderEl) {
        if (!imgEl) return;
        const code = String(bookCode || '').trim().toUpperCase();
        const ext = String(formatOrExt || 'pdf').trim().toLowerCase();

        imgEl.removeAttribute('src');
        imgEl.style.display = 'none';
        if (placeholderEl) placeholderEl.style.display = 'flex';
        if (!code) return;

        imgEl.dataset.modalCode = code;

        if (ext === 'epub') {
            applyCoverToElements(imgEl, placeholderEl, '../cover_stream.php?code=' + encodeURIComponent(code));
            return;
        }

        const dataUrl = await renderPdfFirstPageDataUrl(code, 340);
        if (dataUrl && imgEl.dataset.modalCode === code) {
            applyCoverToElements(imgEl, placeholderEl, dataUrl);
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        window.initLiveBookCovers(document);
    });
})();
