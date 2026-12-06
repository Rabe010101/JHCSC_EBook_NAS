// assets/js/live-search.js — Instant-as-you-type search, dropdown filtering, tabs, pagination & modal scroll-lock
(function () {
    let scrollLockCount = 0;
    let savedScrollY = 0;

    window.setPageScrollLocked = function (locked) {
        if (locked) {
            if (scrollLockCount === 0) {
                savedScrollY = window.scrollY || window.pageYOffset || 0;
                document.documentElement.classList.add('modal-scroll-locked');
                document.body.classList.add('modal-scroll-locked');
                document.body.style.top = (-savedScrollY) + 'px';
            }
            scrollLockCount++;
        } else {
            if (scrollLockCount === 0) return;
            scrollLockCount = Math.max(0, scrollLockCount - 1);
            if (scrollLockCount === 0) {
                document.documentElement.classList.remove('modal-scroll-locked');
                document.body.classList.remove('modal-scroll-locked');
                document.body.style.top = '';
                window.scrollTo(0, savedScrollY);
            }
        }
    };
})();

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-live-filter-form]').forEach(function (form) {
        const scopeSelector = form.getAttribute('data-live-filter-form') || 'body';
        const scope = document.querySelector(scopeSelector) || document;
        const items = Array.from(scope.querySelectorAll('[data-search-item]'));
        const countEl = document.querySelector('[data-search-count]');
        const emptyEl = scope.querySelector('[data-search-empty]') || document.querySelector('[data-search-empty]');
        const paginationEl = document.querySelector('[data-pagination]');
        const pageSize = parseInt(form.getAttribute('data-page-size') || '0', 10);

        const qInput = form.querySelector('input[name="q"]');
        const subjectSelect = form.querySelector('select[name="subject"], select[name="cat"]');
        const formatSelect = form.querySelector('select[name="format"]');
        const statusInput = form.querySelector('select[name="status"], input[name="status"]');
        const campusSelect = form.querySelector('select[name="campus"]');
        const courseSelect = form.querySelector('select[name="course"]');
        const statusTabs = document.querySelectorAll('[data-status-tab]');

        let currentPage = 1;
        try {
            const p = parseInt(new URLSearchParams(window.location.search).get('page') || '1', 10);
            if (p > 0) currentPage = p;
        } catch (e) {}

        function updateTabActionsVisibility(status) {
            document.querySelectorAll('[data-active-tab-action]').forEach(function (act) {
                act.style.display = (status === 'archived' || status === 'inactive') ? 'none' : '';
            });
        }

        // Status Tabs click handling (e.g. Active vs Archived tabs)
        if (statusTabs.length > 0) {
            statusTabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    statusTabs.forEach(t => t.classList.remove('active'));
                    tab.classList.add('active');
                    const targetStatus = tab.getAttribute('data-status-tab') || '';
                    if (statusInput) {
                        statusInput.value = targetStatus;
                    }

                    updateTabActionsVisibility(targetStatus);

                    try {
                        const url = new URL(window.location);
                        if (targetStatus && targetStatus !== 'all') {
                            url.searchParams.set('tab', targetStatus);
                        } else {
                            url.searchParams.delete('tab');
                        }
                        url.searchParams.delete('page');
                        window.history.replaceState({}, '', url);
                    } catch (e) {}

                    applyFilter(false);
                });
            });
        }

        // Prevent Enter key from reloading the page
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            applyFilter(false);
        });

        function buildPageNumbers(current, total) {
            if (total <= 7) {
                const arr = [];
                for (let i = 1; i <= total; i++) arr.push(i);
                return arr;
            }
            const pages = [1];
            if (current > 3) pages.push('...');
            const start = Math.max(2, current - 1);
            const end = Math.min(total - 1, current + 1);
            for (let i = start; i <= end; i++) pages.push(i);
            if (current < total - 2) pages.push('...');
            pages.push(total);
            return pages;
        }

        function renderPagination(totalMatched, totalPages) {
            if (!paginationEl) return;

            if (pageSize <= 0 || totalMatched <= pageSize) {
                paginationEl.style.display = 'none';
                paginationEl.innerHTML = '';
                return;
            }

            paginationEl.style.display = '';
            paginationEl.innerHTML = '';

            const info = document.createElement('div');
            info.className = 'pagination-info';
            info.textContent = 'Page ' + currentPage + ' of ' + totalPages;
            paginationEl.appendChild(info);

            const controls = document.createElement('div');
            controls.className = 'pagination-controls';

            const prevBtn = document.createElement('button');
            prevBtn.type = 'button';
            prevBtn.className = 'page-btn';
            prevBtn.innerHTML = '&larr; Prev';
            prevBtn.disabled = currentPage <= 1;
            prevBtn.addEventListener('click', function () {
                if (currentPage > 1) {
                    currentPage--;
                    applyFilter(true);
                }
            });
            controls.appendChild(prevBtn);

            const pageNums = buildPageNumbers(currentPage, totalPages);
            pageNums.forEach(function (p) {
                if (p === '...') {
                    const dots = document.createElement('span');
                    dots.className = 'page-dots';
                    dots.textContent = '...';
                    controls.appendChild(dots);
                } else {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'page-btn' + (p === currentPage ? ' active' : '');
                    btn.textContent = String(p);
                    btn.addEventListener('click', function () {
                        if (currentPage !== p) {
                            currentPage = p;
                            applyFilter(true);
                        }
                    });
                    controls.appendChild(btn);
                }
            });

            const nextBtn = document.createElement('button');
            nextBtn.type = 'button';
            nextBtn.className = 'page-btn';
            nextBtn.innerHTML = 'Next &rarr;';
            nextBtn.disabled = currentPage >= totalPages;
            nextBtn.addEventListener('click', function () {
                if (currentPage < totalPages) {
                    currentPage++;
                    applyFilter(true);
                }
            });
            controls.appendChild(nextBtn);

            paginationEl.appendChild(controls);
        }

        function applyFilter(keepPage) {
            if (!keepPage) {
                currentPage = 1;
            }

            const rawQ = qInput ? qInput.value.trim().toLowerCase() : '';
            const tokens = rawQ ? rawQ.split(/\s+/).filter(Boolean) : [];
            const subjectVal = subjectSelect ? subjectSelect.value.trim().toLowerCase() : '';
            const formatVal = formatSelect ? formatSelect.value.toLowerCase() : '';
            const statusVal = statusInput ? statusInput.value.toLowerCase() : '';
            const campusVal = campusSelect ? campusSelect.value : '';
            const courseVal = courseSelect ? courseSelect.value : '';

            const matchedItems = [];

            items.forEach(function (item) {
                if (!item.isConnected) return;
                const hay = (item.getAttribute('data-search-text') || item.textContent || '').toLowerCase();
                const itemSubject = (item.getAttribute('data-subject') || item.getAttribute('data-cat') || '').trim().toLowerCase();
                const itemFormat = (item.getAttribute('data-format') || '').toLowerCase();
                const itemStatus = (item.getAttribute('data-status') || '').toLowerCase();
                const itemCampus = item.getAttribute('data-campus') || '';
                const itemCourse = item.getAttribute('data-course') || '';

                let match = true;

                if (tokens.length > 0) {
                    for (let i = 0; i < tokens.length; i++) {
                        if (!hay.includes(tokens[i])) {
                            match = false;
                            break;
                        }
                    }
                }

                if (match && subjectVal && subjectVal !== '0' && itemSubject !== subjectVal) {
                    match = false;
                }
                if (match && formatVal && itemFormat !== formatVal) {
                    match = false;
                }
                if (match && statusVal && statusVal !== 'all' && itemStatus !== statusVal) {
                    match = false;
                }
                if (match && campusVal && itemCampus !== campusVal) {
                    match = false;
                }
                if (match && courseVal && itemCourse !== courseVal) {
                    match = false;
                }

                if (match) {
                    matchedItems.push(item);
                } else {
                    item.style.display = 'none';
                }
            });

            const totalMatched = matchedItems.length;

            if (pageSize > 0) {
                const totalPages = Math.max(1, Math.ceil(totalMatched / pageSize));
                if (currentPage > totalPages) currentPage = totalPages;
                if (currentPage < 1) currentPage = 1;

                const startIdx = (currentPage - 1) * pageSize;
                const endIdx = Math.min(startIdx + pageSize, totalMatched);

                matchedItems.forEach(function (item, idx) {
                    item.style.display = (idx >= startIdx && idx < endIdx) ? '' : 'none';
                });

                if (countEl) {
                    if (totalMatched > pageSize) {
                        countEl.textContent = (startIdx + 1) + '–' + endIdx + ' of ' + totalMatched;
                    } else {
                        countEl.textContent = totalMatched;
                    }
                }

                try {
                    const url = new URL(window.location);
                    if (currentPage > 1) {
                        url.searchParams.set('page', String(currentPage));
                    } else {
                        url.searchParams.delete('page');
                    }
                    window.history.replaceState({}, '', url);

                    scope.querySelectorAll('input[name="return_url"]').forEach(function (inp) {
                        const base = inp.value.replace(/&page=\d+/g, '');
                        inp.value = currentPage > 1 ? (base + '&page=' + currentPage) : base;
                    });
                } catch (e) {}

                renderPagination(totalMatched, totalPages);
            } else {
                matchedItems.forEach(function (item) {
                    item.style.display = '';
                });
                if (countEl) {
                    countEl.textContent = totalMatched;
                }
            }

            if (typeof window.initLiveBookCovers === 'function') {
                window.initLiveBookCovers(scope);
            }

            if (emptyEl) {
                const hasEmpty = (totalMatched === 0 && items.length > 0);
                emptyEl.style.display = hasEmpty ? '' : 'none';
                if (hasEmpty) {
                    const emptyMsg = emptyEl.querySelector('[data-empty-msg]');
                    if (emptyMsg) {
                        const itemType = emptyMsg.getAttribute('data-item-type') || 'e-books';
                        const hasFilter = rawQ || (subjectVal && subjectVal !== '0') || formatVal || campusVal || courseVal;
                        if (hasFilter) {
                            emptyMsg.textContent = 'No ' + itemType + ' match your search or filter.';
                        } else if (statusVal === 'archived') {
                            emptyMsg.textContent = 'No archived ' + itemType + ' in this view.';
                        } else if (statusVal === 'inactive') {
                            emptyMsg.textContent = 'No deactivated ' + itemType + ' in this view.';
                        } else {
                            emptyMsg.textContent = 'No active ' + itemType + ' in this view.';
                        }
                    }
                }
            }
        }

        if (qInput) qInput.addEventListener('input', function () { applyFilter(false); });
        if (subjectSelect) subjectSelect.addEventListener('change', function () { applyFilter(false); });
        if (formatSelect) formatSelect.addEventListener('change', function () { applyFilter(false); });
        if (statusInput) {
            statusInput.addEventListener('change', function () { applyFilter(false); });
            statusInput.addEventListener('input', function () { applyFilter(false); });
        }
        if (campusSelect) campusSelect.addEventListener('change', function () { applyFilter(false); });
        if (courseSelect) courseSelect.addEventListener('change', function () { applyFilter(false); });

        // Run once on load
        if (pageSize > 0 || (qInput && qInput.value) || (subjectSelect && subjectSelect.value && subjectSelect.value !== '0') ||
            (formatSelect && formatSelect.value) || (statusInput && statusInput.value) ||
            (campusSelect && campusSelect.value) || (courseSelect && courseSelect.value)) {
            applyFilter(true);
        }
    });

    // Global double-click row handler to open e-book in reader by book_code
    document.addEventListener('dblclick', function (e) {
        const row = e.target.closest('tr[data-book-code], tr[data-ebook-id]');
        if (!row) return;
        if (e.target.closest('button, a, input, select, textarea, form, .modal-card, .modal-backdrop')) {
            return;
        }
        const bookCode = row.getAttribute('data-book-code') || row.getAttribute('data-ebook-id');
        if (bookCode) {
            window.location.href = 'reader.php?code=' + encodeURIComponent(bookCode);
        }
    });

    // Global User Menu Dropdown Handler (topbar avatar)
    document.addEventListener('click', function (e) {
        const toggleBtn = e.target.closest('.user-avatar-btn');
        const openMenus = document.querySelectorAll('.user-menu-dropdown.open');

        if (toggleBtn) {
            const dropdown = toggleBtn.closest('.user-menu-dropdown');
            const wasOpen = dropdown.classList.contains('open');

            openMenus.forEach(function (m) {
                m.classList.remove('open');
                const btn = m.querySelector('.user-avatar-btn');
                if (btn) btn.setAttribute('aria-expanded', 'false');
            });

            if (!wasOpen) {
                dropdown.classList.add('open');
                toggleBtn.setAttribute('aria-expanded', 'true');
            }
            return;
        }

        if (!e.target.closest('.user-menu-dropdown')) {
            openMenus.forEach(function (m) {
                m.classList.remove('open');
                const btn = m.querySelector('.user-avatar-btn');
                if (btn) btn.setAttribute('aria-expanded', 'false');
            });
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.user-menu-dropdown.open').forEach(function (m) {
                m.classList.remove('open');
                const btn = m.querySelector('.user-avatar-btn');
                if (btn) {
                    btn.setAttribute('aria-expanded', 'false');
                    btn.focus();
                }
            });
        }
    });
});

