(function () {
    'use strict';

    var lastFocused = null;

    function modals() {
        return Array.prototype.slice.call(document.querySelectorAll('.modal'));
    }

    function panelOf(modal) {
        return modal.querySelector('.modal-dialog');
    }

    function isOpen(modal) {
        return modal.classList.contains('open');
    }

    function open(modal) {
        if (!modal || isOpen(modal)) return;
        lastFocused = document.activeElement;
        // Start from a clean form: a cancelled dialog must not leak typed
        // values (or a password) into the next open.
        var form = modal.querySelector('[data-modal-form]');
        if (form && typeof form.reset === 'function') form.reset();
        modal.classList.add('open');
        show(modal);
    }

    function show(modal) {
        modal.removeAttribute('aria-hidden');
        document.body.classList.add('modal-open');
        var focusable = panelOf(modal).querySelector(
            'input:not([type=hidden]):not([readonly]), select, textarea, button'
        );
        if (focusable) focusable.focus();
    }

    function close(modal) {
        if (!modal || !isOpen(modal)) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        if (!modals().some(isOpen)) document.body.classList.remove('modal-open');
        if (lastFocused && lastFocused.focus) lastFocused.focus();
        lastFocused = null;
    }

    function closeAll() {
        modals().forEach(close);
    }

    function fieldMap(modal) {
        var map = {};
        Array.prototype.forEach.call(modal.querySelectorAll('[data-modal-field]'), function (el) {
            map[el.getAttribute('data-modal-field')] = el;
        });
        return map;
    }

    function fillFromTrigger(modal, trigger) {
        if (!trigger) return;
        var fields = fieldMap(modal);
        Object.keys(fields).forEach(function (key) {
            var value = trigger.getAttribute('data-' + key);
            if (value === null) return;
            fields[key].value = value;
        });
        var title = trigger.getAttribute('data-modal-title');
        if (title) {
            var titleEl = modal.querySelector('[data-modal-title-text]');
            if (titleEl) titleEl.textContent = title;
        }
        var errors = modal.querySelector('[data-modal-errors]');
        if (errors) errors.innerHTML = '';
    }

    function openById(id, trigger) {
        open(document.getElementById(id));
        if (trigger) fillFromTrigger(document.getElementById(id), trigger);
    }

    function init() {
        if (!document.querySelector('.modal')) return;

        // Dialogs the server re-opened after a validation error (no-JS safe
        // deep links) need the same runtime treatment: scroll lock + focus.
        var preopened = document.querySelectorAll('.modal.open');
        Array.prototype.forEach.call(preopened, show);
        if (preopened.length && window.location.search) {
            window.history.replaceState(null, '', window.location.pathname);
        }

        document.addEventListener('click', function (e) {
            var opener = e.target.closest ? e.target.closest('[data-modal-open]') : null;
            if (opener) {
                e.preventDefault();
                openById(opener.getAttribute('data-modal-open'), opener);
                return;
            }

            var closer = e.target.closest ? e.target.closest('[data-modal-close]') : null;
            if (!closer) return;
            e.preventDefault();
            var owner = closer.closest('.modal');
            if (closer.hasAttribute('data-modal-close-all') || !owner) closeAll();
            else close(owner);
        });

        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            closeAll();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.IMSModal = { open: open, close: close, closeAll: closeAll };
})();
