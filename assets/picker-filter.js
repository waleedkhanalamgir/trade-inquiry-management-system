/**
 * Generic filtered picker: a text box that narrows a scrollable list of
 * checkboxes, plus "select all shown" / "clear selection", plus an optional
 * relevance filter (e.g. "suppliers likely to matter for the selected item")
 * that a page can turn on/off per row from its own script.
 *
 * Markup contract (see rfqs/create.php for the supplier picker):
 *   <input data-picker-filter="listId">
 *   <span data-picker-count="listId">
 *   <button data-picker-select-shown="listId">
 *   <button data-picker-clear="listId">
 *   <input type="checkbox" data-picker-show-all="listId">   (optional)
 *   <div class="picker-list" id="listId">
 *       <label class="picker-row" data-name="lowercase haystack"> <input type="checkbox"> </label>
 *   </div>
 *   <p data-picker-empty="listId" hidden
 *      data-empty-text-filter="No X matches your filter."
 *      data-empty-text-relevance="No X matched - check 'show all' to see everyone.">
 *
 * Works without the server sending anything: the row's own text is the
 * haystack when data-name is absent, so plain lists need no extra markup,
 * and the relevance filter stays off until a page calls
 * window.PickerFilter.setRelevant(listId, [...relevant checkbox values]).
 */
(function () {
    'use strict';

    function rowsOf(list) {
        return Array.prototype.filter.call(
            list.querySelectorAll('.picker-row'),
            function (row) { return row.querySelector('input[type="checkbox"]') !== null; }
        );
    }

    function haystackOf(row) {
        var attr = row.getAttribute('data-name');
        if (attr !== null) return attr.toLowerCase();
        return (row.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    var registry = {};

    function init(listId) {
        var list = document.getElementById(listId);
        if (!list) return;

        var input = document.querySelector('[data-picker-filter="' + listId + '"]');
        var counter = document.querySelector('[data-picker-count="' + listId + '"]');
        var empty = document.querySelector('[data-picker-empty="' + listId + '"]');
        var selectShown = document.querySelector('[data-picker-select-shown="' + listId + '"]');
        var clearBtn = document.querySelector('[data-picker-clear="' + listId + '"]');
        var showAllEl = document.querySelector('[data-picker-show-all="' + listId + '"]');
        var rows = rowsOf(list);
        if (!rows.length) return;

        function plural(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }

        function relevanceActive() {
            return list.getAttribute('data-relevance-active') === '1' && !(showAllEl && showAllEl.checked);
        }

        function apply() {
            var q = ((input && input.value) || '').replace(/\s+/g, ' ').trim().toLowerCase();
            var terms = q ? q.split(' ') : [];
            var relActive = relevanceActive();
            var shown = 0;

            rows.forEach(function (row) {
                var text = haystackOf(row);
                var textMatch = terms.every(function (t) { return text.indexOf(t) !== -1; });
                var isRelevant = !relActive || row.getAttribute('data-relevant') !== '0';
                var visible = textMatch && isRelevant;
                row.hidden = !visible;
                if (visible) shown++;
            });

            if (counter) {
                counter.textContent = q
                    ? shown + ' of ' + rows.length
                    : plural(rows.length, 'supplier');
            }
            if (empty) {
                empty.hidden = shown !== 0;
                if (shown === 0) {
                    var key = (relActive && !q) ? 'data-empty-text-relevance' : 'data-empty-text-filter';
                    var text = empty.getAttribute(key);
                    if (text) empty.textContent = text;
                }
            }
        }

        if (input) {
            input.addEventListener('input', apply);
            input.addEventListener('keydown', function (e) {
                if (e.key !== 'Escape') return;
                if (input.value === '') return;
                input.value = '';
                apply();
                e.preventDefault();
            });
        }

        if (selectShown) {
            selectShown.addEventListener('click', function () {
                rows.forEach(function (row) {
                    if (!row.hidden) row.querySelector('input[type="checkbox"]').checked = true;
                });
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                rows.forEach(function (row) { row.querySelector('input[type="checkbox"]').checked = false; });
            });
        }

        if (showAllEl) {
            showAllEl.addEventListener('change', apply);
        }

        registry[listId] = { list: list, rows: rows, apply: apply };
        apply();
    }

    function initAll() {
        document.querySelectorAll('[data-picker-filter]').forEach(function (el) {
            init(el.getAttribute('data-picker-filter'));
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }

    window.PickerFilter = {
        /**
         * Mark which checkbox values ("relevant" rows) should show by
         * default for this list. Pass an empty array to turn the relevance
         * filter off entirely (every row counts as relevant).
         */
        setRelevant: function (listId, relevantValues) {
            var entry = registry[listId];
            if (!entry) return;
            var idSet = {};
            (relevantValues || []).forEach(function (v) { idSet[String(v)] = true; });
            entry.list.setAttribute('data-relevance-active', (relevantValues && relevantValues.length) ? '1' : '0');
            entry.rows.forEach(function (row) {
                var cb = row.querySelector('input[type="checkbox"]');
                row.setAttribute('data-relevant', idSet[cb.value] ? '1' : '0');
            });
            entry.apply();
        }
    };
})();
