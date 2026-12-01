// assets/js/custom-select.js — Responsive custom dropdown (desktop) & bottom-sheet picker (mobile <= 640px)
(function (global) {
    'use strict';

    const MOBILE_BREAKPOINT = 640;
    const instances = [];

    let sheetState = null;
    let lockCount = 0;
    let savedScrollY = 0;

    function toggleScrollLock(locked) {
        if (typeof global.setPageScrollLocked === 'function') {
            global.setPageScrollLocked(locked);
            return;
        }
        if (locked) {
            if (lockCount === 0) {
                savedScrollY = global.scrollY || global.pageYOffset || 0;
                document.documentElement.classList.add('modal-scroll-locked');
                document.body.classList.add('modal-scroll-locked');
                document.body.style.top = (-savedScrollY) + 'px';
            }
            lockCount++;
        } else {
            if (lockCount === 0) return;
            lockCount = Math.max(0, lockCount - 1);
            if (lockCount === 0) {
                document.documentElement.classList.remove('modal-scroll-locked');
                document.body.classList.remove('modal-scroll-locked');
                document.body.style.top = '';
                global.scrollTo(0, savedScrollY);
            }
        }
    }

    function parseOptionLabel(text) {
        const clean = (text || '').trim();
        const match = clean.match(/^([A-Za-z0-9]+)\s+[\u2014\u2013-]\s+(.+)$/);
        if (match) {
            return { badge: match[1], main: match[2], raw: clean };
        }
        return { badge: '', main: clean, raw: clean };
    }

    function createChevronSvg() {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'custom-select-chevron');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2.2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');
        const poly = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
        poly.setAttribute('points', '6 9 12 15 18 9');
        svg.appendChild(poly);
        return svg;
    }

    function createCheckSvg() {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'custom-select-opt-check');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2.5');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');
        const poly = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
        poly.setAttribute('points', '20 6 9 17 4 12');
        svg.appendChild(poly);
        return svg;
    }

    function getEnabledOptions(selectEl) {
        return Array.from(selectEl.options)
            .filter(function (opt) { return !opt.disabled && opt.value !== ''; })
            .map(function (opt) {
                return { value: opt.value, text: opt.textContent || '' };
            });
    }

    function getPlaceholderText(selectEl) {
        const placeholderOpt = Array.from(selectEl.options).find(function (opt) {
            return opt.value === '';
        });
        return placeholderOpt ? placeholderOpt.textContent.trim() : 'Select an option';
    }

    function filterListItems(listEl, emptyEl, query) {
        const q = (query || '').trim().toLowerCase();
        let visible = 0;
        Array.from(listEl.children).forEach(function (child) {
            if (!child.classList.contains('custom-select-option')) return;
            const hay = (child.getAttribute('data-search-text') || '').toLowerCase();
            const show = !q || hay.indexOf(q) !== -1;
            child.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        if (emptyEl) {
            emptyEl.style.display = visible === 0 ? '' : 'none';
        }
    }

    function populateOptionList(listEl, emptyEl, selectEl, onSelect) {
        listEl.innerHTML = '';
        const currentVal = selectEl.value;
        const opts = getEnabledOptions(selectEl);

        opts.forEach(function (optData) {
            const parts = parseOptionLabel(optData.text);
            const selected = optData.value === currentVal;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'custom-select-option' + (selected ? ' is-selected' : '');
            btn.setAttribute('role', 'option');
            btn.setAttribute('aria-selected', selected ? 'true' : 'false');
            btn.setAttribute('data-search-text', parts.raw);

            const content = document.createElement('span');
            content.className = 'custom-select-opt-content';

            if (parts.badge) {
                const badgeEl = document.createElement('span');
                badgeEl.className = 'custom-select-opt-badge';
                badgeEl.textContent = parts.badge;
                content.appendChild(badgeEl);
            }

            const mainEl = document.createElement('span');
            mainEl.className = 'custom-select-opt-main';
            mainEl.textContent = parts.main;
            content.appendChild(mainEl);

            btn.appendChild(content);
            btn.appendChild(createCheckSvg());

            btn.addEventListener('click', function () {
                onSelect(optData.value);
            });

            listEl.appendChild(btn);
        });

        if (emptyEl) {
            emptyEl.style.display = opts.length === 0 ? '' : 'none';
            listEl.appendChild(emptyEl);
        }

        const activeBtn = listEl.querySelector('.custom-select-option.is-selected');
        if (activeBtn) {
            requestAnimationFrame(function () {
                activeBtn.scrollIntoView({ block: 'nearest' });
            });
        }
        return opts.length;
    }

    function ensureMobileSheet() {
        if (sheetState) return sheetState;

        const backdrop = document.createElement('div');
        backdrop.className = 'form-sheet-backdrop';
        backdrop.id = 'formSelectSheetBackdrop';
        backdrop.setAttribute('aria-hidden', 'true');

        const panel = document.createElement('div');
        panel.className = 'form-sheet-panel';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-modal', 'true');
        panel.setAttribute('aria-labelledby', 'formSelectSheetTitle');

        const handle = document.createElement('div');
        handle.className = 'form-sheet-handle';
        handle.setAttribute('aria-hidden', 'true');

        const head = document.createElement('div');
        head.className = 'form-sheet-head';

        const titleEl = document.createElement('h2');
        titleEl.className = 'form-sheet-title';
        titleEl.id = 'formSelectSheetTitle';

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'form-sheet-close';
        closeBtn.setAttribute('aria-label', 'Close');
        closeBtn.textContent = '\u00d7';

        head.appendChild(titleEl);
        head.appendChild(closeBtn);

        const searchWrap = document.createElement('div');
        searchWrap.className = 'form-sheet-search-wrap';

        const searchInput = document.createElement('input');
        searchInput.type = 'text';
        searchInput.className = 'custom-select-search';
        searchInput.autocomplete = 'off';
        searchWrap.appendChild(searchInput);

        const listEl = document.createElement('div');
        listEl.className = 'form-sheet-list';
        listEl.setAttribute('role', 'listbox');

        const emptyEl = document.createElement('div');
        emptyEl.className = 'custom-select-empty';
        emptyEl.textContent = 'No matching options found.';
        emptyEl.style.display = 'none';

        panel.appendChild(handle);
        panel.appendChild(head);
        panel.appendChild(searchWrap);
        panel.appendChild(listEl);
        backdrop.appendChild(panel);
        document.body.appendChild(backdrop);

        sheetState = {
            backdrop: backdrop,
            panel: panel,
            titleEl: titleEl,
            closeBtn: closeBtn,
            searchWrap: searchWrap,
            searchInput: searchInput,
            listEl: listEl,
            emptyEl: emptyEl,
            activeInst: null
        };

        closeBtn.addEventListener('click', closeMobileSheet);
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                closeMobileSheet();
            }
        });
        searchInput.addEventListener('input', function () {
            filterListItems(listEl, emptyEl, searchInput.value);
        });

        return sheetState;
    }

    function closeMobileSheet() {
        if (!sheetState || !sheetState.backdrop.classList.contains('open')) return;
        const prevInst = sheetState.activeInst;
        sheetState.backdrop.classList.remove('open');
        sheetState.backdrop.setAttribute('aria-hidden', 'true');
        sheetState.activeInst = null;
        if (prevInst) {
            prevInst.trigger.setAttribute('aria-expanded', 'false');
        }
        toggleScrollLock(false);
    }

    function openMobileSheet(inst) {
        const sheet = ensureMobileSheet();
        if (sheet.activeInst && sheet.activeInst !== inst) {
            sheet.activeInst.trigger.setAttribute('aria-expanded', 'false');
        }
        const alreadyOpen = sheet.backdrop.classList.contains('open');

        sheet.activeInst = inst;
        sheet.titleEl.textContent = inst.title;
        sheet.searchInput.value = '';
        sheet.searchInput.placeholder = inst.searchPlaceholder;

        populateOptionList(sheet.listEl, sheet.emptyEl, inst.selectEl, function (val) {
            inst.commitValue(val);
            closeMobileSheet();
        });

        sheet.searchWrap.style.display = inst.searchable ? '' : 'none';
        sheet.listEl.scrollTop = 0;

        if (!alreadyOpen) {
            sheet.backdrop.classList.add('open');
            sheet.backdrop.setAttribute('aria-hidden', 'false');
            toggleScrollLock(true);
        }
        inst.trigger.setAttribute('aria-expanded', 'true');
    }

    function closeAllDesktop(exceptInst) {
        instances.forEach(function (inst) {
            if (inst !== exceptInst) {
                inst.closeDesktop();
            }
        });
    }

    function closeAll() {
        closeAllDesktop(null);
        closeMobileSheet();
    }

    function initSelect(selectEl) {
        if (!selectEl || selectEl.dataset.customSelectInit === '1') return;
        selectEl.dataset.customSelectInit = '1';
        selectEl.classList.add('sr-only-select');

        const title = selectEl.getAttribute('data-picker-title') || getPlaceholderText(selectEl);
        const searchPlaceholder = selectEl.getAttribute('data-search-placeholder') || 'Search options...';
        const searchable = selectEl.getAttribute('data-searchable') === 'true';
        const inlinePlacement = selectEl.getAttribute('data-inline-dropdown') || '';

        const wrap = document.createElement('div');
        wrap.className = 'custom-select' + (inlinePlacement ? ' is-inline-mode' : '');

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'custom-select-trigger is-placeholder';
        trigger.setAttribute('aria-haspopup', 'listbox');
        trigger.setAttribute('aria-expanded', 'false');

        const labelSpan = document.createElement('span');
        labelSpan.className = 'custom-select-label';
        trigger.appendChild(labelSpan);
        trigger.appendChild(createChevronSvg());

        const dropdown = document.createElement('div');
        dropdown.className = 'custom-select-dropdown';
        dropdown.setAttribute('role', 'dialog');
        dropdown.setAttribute('aria-label', title);

        const ddSearchWrap = document.createElement('div');
        ddSearchWrap.className = 'custom-select-search-wrap';
        const ddSearchInput = document.createElement('input');
        ddSearchInput.type = 'text';
        ddSearchInput.className = 'custom-select-search';
        ddSearchInput.placeholder = searchPlaceholder;
        ddSearchInput.autocomplete = 'off';
        ddSearchWrap.appendChild(ddSearchInput);

        const ddList = document.createElement('div');
        ddList.className = 'custom-select-list';
        ddList.setAttribute('role', 'listbox');

        const ddEmpty = document.createElement('div');
        ddEmpty.className = 'custom-select-empty';
        ddEmpty.textContent = 'No matching options found.';
        ddEmpty.style.display = 'none';

        dropdown.appendChild(ddSearchWrap);
        dropdown.appendChild(ddList);
        wrap.appendChild(trigger);
        wrap.appendChild(dropdown);
        selectEl.insertAdjacentElement('afterend', wrap);

        selectEl._customTrigger = trigger;

        const inst = {
            selectEl: selectEl,
            wrap: wrap,
            trigger: trigger,
            labelSpan: labelSpan,
            title: title,
            searchPlaceholder: searchPlaceholder,
            searchable: searchable,
            inlinePlacement: inlinePlacement,
            closeDesktop: closeDesktop,
            syncState: syncState
        };

        function syncState() {
            const selectedOpt = selectEl.selectedOptions && selectEl.selectedOptions[0];
            const hasVal = Boolean(selectedOpt && selectedOpt.value !== '' && !selectedOpt.disabled);

            labelSpan.textContent = hasVal
                ? selectedOpt.textContent.trim()
                : getPlaceholderText(selectEl);

            trigger.disabled = selectEl.disabled;
            trigger.classList.toggle('is-placeholder', !hasVal);
            trigger.classList.toggle('has-value', hasVal);
            trigger.classList.toggle('input-invalid', selectEl.classList.contains('input-invalid'));
        }

        inst.commitValue = function (val) {
            if (selectEl.value !== val) {
                selectEl.value = val;
                selectEl.classList.remove('input-invalid');
                selectEl.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                selectEl.classList.remove('input-invalid');
            }
            syncState();
        };

        function closeDesktop() {
            wrap.classList.remove('open', 'open-upward');
            trigger.setAttribute('aria-expanded', 'false');
        }

        function openDesktop() {
            closeAllDesktop(inst);
            closeMobileSheet();

            ddSearchInput.value = '';
            populateOptionList(ddList, ddEmpty, selectEl, function (val) {
                inst.commitValue(val);
                closeDesktop();
                trigger.focus();
            });
            ddSearchWrap.style.display = inst.searchable ? '' : 'none';

            const rect = trigger.getBoundingClientRect();
            const spaceBelow = global.innerHeight - rect.bottom;
            const openUpward = inst.inlinePlacement === 'up' || (inst.inlinePlacement !== 'down' && spaceBelow < 240 && rect.top > 250);
            wrap.classList.toggle('open-upward', openUpward);
            wrap.classList.add('open');
            trigger.setAttribute('aria-expanded', 'true');

            if (inst.searchable) {
                setTimeout(function () { ddSearchInput.focus(); }, 20);
            }
        }

        function togglePicker() {
            if (selectEl.disabled) return;
            if (!inst.inlinePlacement && global.innerWidth <= MOBILE_BREAKPOINT) {
                openMobileSheet(inst);
            } else if (wrap.classList.contains('open')) {
                closeDesktop();
            } else {
                openDesktop();
            }
        }

        trigger.addEventListener('click', togglePicker);
        trigger.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                togglePicker();
            }
        });

        ddSearchInput.addEventListener('input', function () {
            filterListItems(ddList, ddEmpty, ddSearchInput.value);
        });

        if (selectEl.id) {
            const labelEl = document.querySelector('label[for="' + selectEl.id + '"]');
            if (labelEl) {
                labelEl.addEventListener('click', function (e) {
                    e.preventDefault();
                    if (!selectEl.disabled) {
                        togglePicker();
                    }
                });
            }
        }

        selectEl.addEventListener('change', syncState);

        const observer = new MutationObserver(function () {
            syncState();
            if (wrap.classList.contains('open')) {
                openDesktop();
            } else if (sheetState && sheetState.activeInst === inst && sheetState.backdrop.classList.contains('open')) {
                openMobileSheet(inst);
            }
        });
        observer.observe(selectEl, {
            childList: true,
            attributes: true,
            attributeFilter: ['disabled', 'class']
        });

        syncState();
        instances.push(inst);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('select[data-custom-select]').forEach(initSelect);
    });

    document.addEventListener('click', function (e) {
        instances.forEach(function (inst) {
            if (inst.wrap.classList.contains('open') && !inst.wrap.contains(e.target)) {
                inst.closeDesktop();
            }
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeAll();
        }
    });

    let lastWindowWidth = global.innerWidth;
    global.addEventListener('resize', function () {
        if (global.innerWidth !== lastWindowWidth) {
            lastWindowWidth = global.innerWidth;
            closeAll();
        }
    });

    global.CustomSelectPicker = {
        initSelect: initSelect,
        syncAll: function () {
            instances.forEach(function (inst) { inst.syncState(); });
        },
        closeAll: closeAll
    };
})(window);
