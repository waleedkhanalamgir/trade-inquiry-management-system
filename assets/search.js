(function () {
    'use strict';

    var DEBOUNCE_MS = 300;
    var MIN_CHARS = 2;

    function isSamePage(url) {
        return url.origin === window.location.origin && url.pathname === window.location.pathname;
    }

    function initLiveSearch() {
        var form = document.querySelector('form[data-live-search]');
        if (!form) return;

        var results = document.querySelector('[data-search-results]');
        if (!results) return;

        var timer = null;
        var pending = null;
        var seq = 0;
        var lastUrl = window.location.pathname + window.location.search;

        function formUrl(page) {
            var params = new URLSearchParams();
            Array.prototype.forEach.call(form.elements, function (el) {
                if (!el.name || el.disabled) return;
                if (el.type === 'submit' || el.type === 'button') return;
                var value = (el.value || '').trim();
                if (value === '') return;
                params.append(el.name, value);
            });
            if (page) params.set('page', page);
            var qs = params.toString();
            return window.location.pathname + (qs ? '?' + qs : '');
        }

        function setLoading(on) {
            results.classList.toggle('is-loading', on);
        }

        function render(url) {
            var requestUrl = new URL(url, window.location.href);
            if (requestUrl.href === new URL(lastUrl, window.location.href).href) return;
            if (pending) pending.abort();

            pending = new AbortController();
            var token = ++seq;
            setLoading(true);

            fetch(requestUrl.href, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: pending.signal
            })
                .then(function (res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.text();
                })
                .then(function (html) {
                    if (token !== seq) return;
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var fresh = doc.querySelector('[data-search-results]');
                    if (!fresh) {
                        window.location.href = requestUrl.href;
                        return;
                    }
                    results.innerHTML = fresh.innerHTML;
                    lastUrl = requestUrl.pathname + requestUrl.search;
                    window.history.replaceState(null, '', lastUrl);
                })
                .catch(function (err) {
                    if (err.name === 'AbortError' || token !== seq) return;
                    window.location.href = url;
                })
                .then(function () {
                    if (token === seq) setLoading(false);
                });
        }

        function schedule(url) {
            if (timer) window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                render(url);
            }, DEBOUNCE_MS);
        }

        function currentQueryInput() {
            return form.querySelector('input[type="search"], input[type="text"]');
        }

        form.addEventListener('submit', function (e) {
            if (e.submitter && e.submitter.name) return;
            e.preventDefault();
            if (timer) window.clearTimeout(timer);
            render(formUrl());
        });

        form.addEventListener('input', function (e) {
            var el = e.target;
            if (!el.name) return;
            if (el.type === 'checkbox' || el.type === 'radio') {
                render(formUrl());
                return;
            }
            if (el.tagName === 'SELECT') return;
            if (el.tagName === 'INPUT' && (el.type === 'text' || el.type === 'search')) {
                if (el.value.trim().length < MIN_CHARS) {
                    if (timer) window.clearTimeout(timer);
                    render(formUrl());
                    return;
                }
            }
            schedule(formUrl());
        });

        form.addEventListener('change', function (e) {
            var el = e.target;
            if (!el.name) return;
            var instant = el.tagName === 'SELECT'
                || (el.tagName === 'INPUT' && ['date', 'month', 'number', 'checkbox', 'radio'].indexOf(el.type) !== -1);
            if (!instant) return;
            if (timer) window.clearTimeout(timer);
            render(formUrl());
        });

        form.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && currentQueryInput()) {
                currentQueryInput().value = '';
                if (timer) window.clearTimeout(timer);
                render(formUrl());
            }
        });

        results.addEventListener('click', function (e) {
            var node = e.target;
            if (node && node.nodeType !== 1) node = node.parentElement;
            var link = node && node.closest ? node.closest('a') : null;
            if (!link || !link.href) return;
            var target = new URL(link.href, window.location.href);
            if (!isSamePage(target) || target.search.indexOf('page=') === -1) return;
            e.preventDefault();
            if (timer) window.clearTimeout(timer);
            syncForm(target);
            render(target.pathname + target.search);
        });
    }

    function syncForm(url) {
        var form = document.querySelector('form[data-live-search]');
        if (!form) return;
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name) return;
            var value = url.searchParams.get(el.name);
            if (value === null) return;
            if (el.type === 'checkbox') {
                el.checked = url.searchParams.getAll(el.name).indexOf(el.value) !== -1;
            } else {
                el.value = value;
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initLiveSearch);
    } else {
        initLiveSearch();
    }
})();

// Searchable dropdown for assigned_to filter
(function () {
    'use strict';
    function initSearchableSelect() {
        var selects = document.querySelectorAll('select.assigned-to-search');
        selects.forEach(function (select) {
            if (select.dataset.searchableInit) return;
            select.dataset.searchableInit = '1';
            var wrapper = document.createElement('div');
            wrapper.style.position = 'relative';
            wrapper.style.width = '100%';
            select.parentNode.insertBefore(wrapper, select);
            wrapper.appendChild(select);

            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'assigned-to-search-input';
            input.placeholder = 'Search user...';
            input.autocomplete = 'off';
            input.style.width = '100%';
            input.style.boxSizing = 'border-box';
            wrapper.insertBefore(input, select);
            select.style.display = 'none';

            var options = Array.prototype.map.call(select.options, function (opt) {
                return { value: opt.value, text: opt.textContent, selected: opt.selected };
            });

            function renderDropdown(filter) {
                var existing = wrapper.querySelector('.assigned-to-dropdown');
                if (existing) existing.remove();
                var list = document.createElement('div');
                list.className = 'assigned-to-dropdown';
                list.style.position = 'absolute';
                list.style.zIndex = '1000';
                list.style.background = '#fff';
                list.style.border = '1px solid #ccc';
                list.style.maxHeight = '200px';
                list.style.overflowY = 'auto';
                list.style.width = '100%';
                list.style.boxShadow = '0 2px 8px rgba(0,0,0,0.1)';
                var f = (filter || '').toLowerCase();
                options.forEach(function (opt) {
                    if (opt.value === '') {
                        // always show "All"
                        if (f && opt.text.toLowerCase().indexOf(f) === -1 && f !== '') return;
                    } else {
                        if (f && opt.text.toLowerCase().indexOf(f) === -1) return;
                    }
                    var item = document.createElement('div');
                    item.textContent = opt.text;
                    item.style.padding = '6px 8px';
                    item.style.cursor = 'pointer';
                    if (opt.selected && select.value === opt.value) item.style.background = '#f0f0f0';
                    item.addEventListener('mousedown', function (e) {
                        e.preventDefault();
                        select.value = opt.value;
                        input.value = opt.value === '' ? '' : opt.text;
                        options.forEach(function (o) { o.selected = (o.value === opt.value); });
                        if (select.onchange) {
                            // trigger change
                            var evt = document.createEvent('HTMLEvents');
                            evt.initEvent('change', true, false);
                            select.dispatchEvent(evt);
                        } else {
                            select.form && select.form.requestSubmit ? select.form.requestSubmit() : (select.form && select.form.submit());
                        }
                        list.remove();
                    });
                    list.appendChild(item);
                });
                wrapper.appendChild(list);
            }

            // set initial value
            var current = select.options[select.selectedIndex];
            if (current) {
                input.value = current.value === '' ? '' : current.textContent;
            }

            input.addEventListener('focus', function () {
                renderDropdown(input.value);
            });
            input.addEventListener('input', function () {
                renderDropdown(input.value);
            });
            document.addEventListener('click', function (e) {
                if (!wrapper.contains(e.target)) {
                    var existing = wrapper.querySelector('.assigned-to-dropdown');
                    if (existing) existing.remove();
                    // reset input to current selection
                    var cur = select.options[select.selectedIndex];
                    if (cur) input.value = cur.value === '' ? '' : cur.textContent;
                }
            });
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSearchableSelect);
    } else {
        initSearchableSelect();
    }
})();
