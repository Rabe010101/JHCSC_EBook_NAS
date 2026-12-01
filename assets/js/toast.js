// assets/js/toast.js — Bottom-Right Toast Notification & Confirm Dialog
const Toast = (function () {
    const CONTAINER_ID = 'toast-container';
    const MAX_VISIBLE = 4;

    const DURATIONS = {
        success: 4000,
        info: 5000,
        warning: 7000,
        error: 8000
    };

    const ICONS = {
        success: '✓',
        error: '✕',
        warning: '⚠',
        info: 'ℹ'
    };

    const SR_LABELS = {
        success: 'Success',
        error: 'Error',
        warning: 'Warning',
        info: 'Information'
    };

    const TYPES = ['success', 'error', 'warning', 'info'];
    const EXIT_MS = 240;

    function reducedMotion() {
        return typeof window.matchMedia === 'function'
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }

    function container() {
        let box = document.getElementById(CONTAINER_ID);
        if (box) return box;

        box = document.createElement('div');
        box.id = CONTAINER_ID;
        box.className = 'toast-container';
        box.setAttribute('aria-live', 'polite');
        box.setAttribute('aria-atomic', 'false');
        (document.body || document.documentElement).appendChild(box);
        return box;
    }

    function removeToast(el) {
        if (!el || el.dataset.leaving === '1') return;
        el.dataset.leaving = '1';
        if (el._toastTimer) clearTimeout(el._toastTimer);

        if (reducedMotion()) { el.remove(); return; }

        el.classList.add('toast-leaving');
        setTimeout(() => el.remove(), EXIT_MS);
    }

    function show(opts) {
        opts = opts || {};

        const type = TYPES.indexOf(opts.type) !== -1 ? opts.type : 'info';
        const message = opts.message == null ? '' : String(opts.message);
        const title = opts.title == null ? '' : String(opts.title);
        const duration = typeof opts.duration === 'number' ? opts.duration : DURATIONS[type];

        const box = container();
        const live = [...box.children].filter(c => c.dataset.leaving !== '1');
        for (let i = 0; i <= live.length - MAX_VISIBLE; i++) removeToast(live[i]);

        const el = document.createElement('div');
        el.className = 'toast toast-' + type;
        if (type === 'error' || type === 'warning') el.setAttribute('role', 'alert');

        const icon = document.createElement('span');
        icon.className = 'toast-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = ICONS[type];

        const body = document.createElement('div');
        body.className = 'toast-body';

        const srLabel = document.createElement('span');
        srLabel.className = 'toast-sr';
        srLabel.textContent = SR_LABELS[type] + ':';
        body.appendChild(srLabel);

        if (title) {
            const h = document.createElement('strong');
            h.className = 'toast-title';
            h.textContent = title;
            body.appendChild(h);
        }

        const p = document.createElement('p');
        p.className = 'toast-msg';
        p.textContent = message;
        body.appendChild(p);

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-close';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';
        close.addEventListener('click', () => removeToast(el));

        el.appendChild(icon);
        el.appendChild(body);
        el.appendChild(close);
        box.appendChild(el);

        if (duration > 0) el._toastTimer = setTimeout(() => removeToast(el), duration);

        return function dismiss() { removeToast(el); };
    }

    function typed(type) {
        return function (message, opts) {
            const o = Object.assign({}, opts || {});
            o.type = type;
            o.message = message;
            return show(o);
        };
    }

    function clear() {
        const box = document.getElementById(CONTAINER_ID);
        if (box) [...box.children].forEach(removeToast);
    }

    let openConfirm = null;

    function confirmDialog(opts) {
        opts = opts || {};

        const title = opts.title == null ? 'Are you sure?' : String(opts.title);
        const message = opts.message == null ? '' : String(opts.message);
        const contentNode = (opts.content && opts.content.nodeType) ? opts.content : null;
        const confirmText = opts.confirmText == null ? 'Confirm' : String(opts.confirmText);
        const cancelText = opts.cancelText == null ? 'Cancel' : String(opts.cancelText);
        const danger = !!opts.danger;
        const wide = !!opts.wide;

        if (openConfirm) openConfirm(false);

        return new Promise(resolve => {
            const trigger = document.activeElement;

            const overlay = document.createElement('div');
            overlay.className = 'toast-confirm-overlay';

            const backdrop = document.createElement('div');
            backdrop.className = 'toast-confirm-backdrop';

            const box = document.createElement('div');
            box.className = 'toast-confirm-box'
                + (danger ? ' toast-confirm-danger' : '')
                + (wide ? ' toast-confirm-wide' : '');
            box.setAttribute('role', 'dialog');
            box.setAttribute('aria-modal', 'true');

            const h = document.createElement('h3');
            h.className = 'toast-confirm-title';
            h.textContent = title;
            box.appendChild(h);

            if (contentNode) {
                const bodyWrap = document.createElement('div');
                bodyWrap.className = 'toast-confirm-content';
                bodyWrap.appendChild(contentNode);
                box.appendChild(bodyWrap);
            }

            if (message) {
                const p = document.createElement('p');
                p.className = 'toast-confirm-msg';
                p.textContent = message;
                box.appendChild(p);
            }

            const foot = document.createElement('div');
            foot.className = 'toast-confirm-foot';

            const cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'toast-confirm-cancel';
            cancelBtn.textContent = cancelText;

            const okBtn = document.createElement('button');
            okBtn.type = 'button';
            okBtn.className = 'toast-confirm-ok' + (danger ? ' is-danger' : '');
            okBtn.textContent = confirmText;

            foot.appendChild(cancelBtn);
            foot.appendChild(okBtn);
            box.appendChild(foot);

            overlay.appendChild(backdrop);
            overlay.appendChild(box);
            (document.body || document.documentElement).appendChild(overlay);

            function finish(result) {
                if (openConfirm !== finish) return;
                openConfirm = null;
                overlay.remove();
                if (trigger && typeof trigger.focus === 'function') trigger.focus();
                resolve(result);
            }

            openConfirm = finish;
            cancelBtn.addEventListener('click', () => finish(false));
            okBtn.addEventListener('click', () => finish(true));
            backdrop.addEventListener('click', () => finish(false));
            cancelBtn.focus();
        });
    }

    return {
        show: show,
        success: typed('success'),
        error: typed('error'),
        warning: typed('warning'),
        info: typed('info'),
        confirm: confirmDialog,
        clear: clear
    };
})();

// Automatically convert any server-rendered .alert banners or window.__FLASH_TOASTS into bottom-right Toasts
document.addEventListener('DOMContentLoaded', function () {
    if (Array.isArray(window.__FLASH_TOASTS)) {
        window.__FLASH_TOASTS.forEach(function (t) {
            if (t && t.message) {
                Toast.show({ type: t.type || 'info', message: t.message });
            }
        });
        window.__FLASH_TOASTS = [];
    }

    document.querySelectorAll('.alert.alert-success, .alert.alert-error').forEach(function (el) {
        const msg = el.textContent.trim();
        const isErr = el.classList.contains('alert-error');
        el.remove();
        if (msg) {
            if (isErr) {
                Toast.error(msg);
            } else {
                Toast.success(msg);
            }
        }
    });
});
