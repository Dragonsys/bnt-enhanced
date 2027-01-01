/* Click-to-sort tables (issue #283). Add class="sortable" (or data-sortable) to a table and each header becomes a button:
   click to sort by that column, click again to reverse. The active header carries aria-sort, and an arrow beside it shows
   the direction (drawn by the stylesheet from that attribute). Without JavaScript the table is simply left as it is.

   What a cell sorts by: its data-sort-value when it has one (use it where the text is formatted, such as dates or
   "14m ago"); otherwise its text. A column is read as numbers, ages ("just now", "14m ago", "3h ago", "2d ago"), dates
   or plain text, whichever fits every filled cell; data-sort-type="number|age|date|text" on the header overrides that,
   and data-sort="none" on a header leaves the column out. Empty cells ("-", "Never", "?") always sink to the bottom,
   whichever way the column runs. The sort is stable, and only the body rows move. */
(function () {
    'use strict';

    var AGE_SECONDS = {s: 1, m: 60, h: 3600, d: 86400, w: 604800, mo: 2592000, y: 31536000};
    var BLANK = /^(|-|–|—|\?|n\/a|never|none|nobody)$/i;
    var NUMBER = /^([+-]?)\s*[$€£¥]?\s*(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?\s*(?:%|cr|credits?)?$/i;
    var AGE = /^(\d+)\s*(mo|s|m|h|d|w|y)\s*ago$/i;
    var DATE = /^\d{4}-\d{2}-\d{2}(?:[ T]\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s*(?:Z|[+-]\d{2}:?\d{2})?)?$|^[A-Za-z]{3,9}\.? \d{1,2},? \d{4}(?:,? .*)?$/;

    /** Numbers as players write them: "1,234", "$5", "12%", "-3", "450 cr". Null when the text is not a number. */
    function parseNumber(text) {
        var m = NUMBER.exec(String(text).trim().replace(/−/g, '-'));
        if (!m) return null;
        var n = parseFloat(m[2].replace(/,/g, '') + (m[3] || ''));
        return m[1] === '-' ? -n : n;
    }

    /** Ages in seconds: "just now" is 0, "14m ago" is 840. Null when the text is not an age. */
    function parseAge(text) {
        var t = String(text).trim();
        if (/^(just )?now$/i.test(t)) return 0;
        var m = AGE.exec(t);
        return m ? parseInt(m[1], 10) * AGE_SECONDS[m[2].toLowerCase()] : null;
    }

    /** Dates as a timestamp: ISO-style "2027-01-05 14:30" and "Jan 5, 2027 2:30 PM". Null when the text is not a date. */
    function parseDate(text) {
        var t = String(text).trim();
        if (!DATE.test(t)) return null;
        var ms = Date.parse(t.replace(/^(\d{4}-\d{2}-\d{2}) /, '$1T'));
        return Number.isNaN(ms) ? null : ms;
    }

    var PARSERS = {number: parseNumber, age: parseAge, date: parseDate};

    function isBlank(text) {
        return BLANK.test(String(text).trim());
    }

    /** The first kind of value that every filled cell of a column fits; text when none does. */
    function detectType(values) {
        var filled = values.filter(function (v) { return !isBlank(v); });
        if (filled.length === 0) return 'text';
        var kinds = ['number', 'age', 'date'];
        for (var i = 0; i < kinds.length; i++) {
            var parse = PARSERS[kinds[i]];
            if (filled.every(function (v) { return parse(v) !== null; })) return kinds[i];
        }
        return 'text';
    }

    /** What to compare for one raw value: a number for the typed columns, the text itself otherwise; null when empty. */
    function sortKey(raw, type) {
        var text = String(raw).trim();
        if (type === 'text') return text === '' ? null : text;
        return PARSERS[type](text);
    }

    function compareKeys(a, b, type) {
        if (type === 'text') return a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'});
        return a - b;
    }

    /**
     * Put rows in order. Each item is {row, raw}; returns the rows sorted by raw value, direction 1 or -1. Empty values
     * go last in either direction and equal values keep their old order.
     */
    function orderRows(items, type, direction) {
        var keyed = items.map(function (item, index) {
            return {row: item.row, index: index, key: sortKey(item.raw, type)};
        });
        keyed.sort(function (a, b) {
            if (a.key === null || b.key === null) {
                if (a.key === b.key) return a.index - b.index;
                return a.key === null ? 1 : -1;
            }
            return direction * compareKeys(a.key, b.key, type) || a.index - b.index;
        });
        return keyed.map(function (k) { return k.row; });
    }

    /* ---- the page ---- */

    function rawValue(row, column) {
        var cell = row.cells[column];
        if (!cell) return '';
        if (cell.hasAttribute('data-sort-value')) return cell.getAttribute('data-sort-value') || '';
        return (cell.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function columnType(th, rows, column) {
        var forced = th.getAttribute('data-sort-type');
        if (forced && (forced === 'text' || PARSERS[forced])) return forced;
        return detectType(rows.map(function (row) { return rawValue(row, column); }));
    }

    var status = null;
    function announce(message) {
        if (!status) {
            status = document.createElement('div');
            status.className = 'sort-status';
            status.setAttribute('role', 'status');
            document.body.appendChild(status);
        }
        status.textContent = message;
    }

    function storageKey(table, position) {
        return 'bnt-sort:' + window.location.pathname + ':' + (table.id || position);
    }

    function remember(key, column, descending) {
        try { window.sessionStorage.setItem(key, JSON.stringify({c: column, d: descending})); } catch (e) { /* storage off */ }
    }

    function recall(key) {
        try {
            var saved = JSON.parse(window.sessionStorage.getItem(key) || 'null');
            return saved && Number.isInteger(saved.c) ? saved : null;
        } catch (e) {
            return null;
        }
    }

    /** Each header cell with its column number, counting columns a colspan covers. */
    function headers(table) {
        var head = table.tHead;
        if (!head || head.rows.length === 0) return [];
        var found = [];
        var column = 0;
        Array.prototype.forEach.call(head.rows[head.rows.length - 1].cells, function (th) {
            if (th.getAttribute('data-sort') !== 'none' && (th.textContent || '').trim() !== '') {
                found.push({th: th, column: column});
            }
            column += th.colSpan || 1;
        });
        return found;
    }

    function enhance(table, position) {
        var cols = headers(table);
        if (cols.length === 0) return;
        var key = storageKey(table, position);

        function sortBy(col, descending, announceIt) {
            cols.forEach(function (other) { other.th.removeAttribute('aria-sort'); });
            col.th.setAttribute('aria-sort', descending ? 'descending' : 'ascending');
            Array.prototype.forEach.call(table.tBodies, function (body) {
                var rows = Array.prototype.slice.call(body.rows);
                var type = columnType(col.th, rows, col.column);
                var items = rows.map(function (row) { return {row: row, raw: rawValue(row, col.column)}; });
                orderRows(items, type, descending ? -1 : 1).forEach(function (row) { body.appendChild(row); });
            });
            remember(key, col.column, descending);
            if (announceIt) {
                announce('Sorted by ' + col.th.textContent.trim() + ', ' + (descending ? 'descending' : 'ascending'));
            }
        }

        cols.forEach(function (col) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'sort-btn';
            while (col.th.firstChild) button.appendChild(col.th.firstChild);
            col.th.appendChild(button);
            button.addEventListener('click', function () {
                sortBy(col, col.th.getAttribute('aria-sort') === 'ascending', true);
            });
        });

        // Keep the choice while the player moves around: a reload or Back brings the table back in the same order.
        var saved = recall(key);
        var again = saved && cols.filter(function (col) { return col.column === saved.c; })[0];
        if (again) sortBy(again, saved.d === true, false);
    }

    function init() {
        Array.prototype.forEach.call(document.querySelectorAll('table.sortable, table[data-sortable]'), enhance);
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
        else init();
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {parseNumber: parseNumber, parseAge: parseAge, parseDate: parseDate, detectType: detectType, orderRows: orderRows};
    }
}());
