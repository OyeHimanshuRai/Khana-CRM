/*
 | Labels every cell of a listing with the heading of its column, so that on a
 | phone (see .is-stacked in responsive.css) each row can read as a card with
 | "Price  ₹120" lines instead of a table that scrolls sideways.
 |
 | Only a simple table is converted: one header row, no merged header cells,
 | and every body row has as many cells as there are headings. Anything else
 | (reports with grouped headers, totals) stays a scrolling table. Listings
 | are swapped in by ajax-list.js and modal.js, so the DOM is watched.
 */
(function () {
    'use strict';

    function text(th) {
        var clone = th.cloneNode(true);
        clone.querySelectorAll('.text-xs, .text-muted, svg, [hidden]').forEach(function (n) { n.remove(); });
        return (clone.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function prepare(table) {
        if (table.classList.contains('is-stacked') || table.dataset.stackChecked === '1') return;
        var head = table.tHead && table.tHead.rows.length === 1 ? table.tHead.rows[0] : null;
        if (!head) return;
        var ths = Array.prototype.slice.call(head.cells);
        if (ths.some(function (th) { return th.colSpan > 1 || th.rowSpan > 1; })) { table.dataset.stackChecked = '1'; return; }
        var labels = ths.map(text);
        var rows = Array.prototype.slice.call(table.tBodies[0] ? table.tBodies[0].rows : []);
        if (!rows.length) return; /* an empty/loading table: look again when rows arrive */
        var ok = rows.every(function (tr) {
            return tr.cells.length === ths.length || (tr.cells.length === 1 && tr.cells[0].colSpan > 1);
        });
        table.dataset.stackChecked = '1';
        if (!ok) return;
        rows.forEach(function (tr) {
            if (tr.cells.length !== ths.length) return;
            Array.prototype.forEach.call(tr.cells, function (td, i) {
                if (!td.hasAttribute('data-label')) td.setAttribute('data-label', labels[i]);
            });
            /* The first labelled cell that is not a checkbox/image is the title. */
            for (var i = 0; i < tr.cells.length; i++) {
                var c = tr.cells[i];
                if (c.classList.contains('col-check') || c.querySelector('img, .cat-thumb, .avatar') && !(c.textContent || '').trim()) continue;
                c.classList.add('is-title');
                break;
            }
        });
        table.classList.add('is-stacked');
    }

    function scan(root) {
        (root || document).querySelectorAll('table.table-list').forEach(prepare);
    }

    function start() {
        scan(document);
        var pending = false;
        new MutationObserver(function () {
            if (pending) return;
            pending = true;
            requestAnimationFrame(function () {
                pending = false;
                document.querySelectorAll('table.table-list:not(.is-stacked)').forEach(function (t) { t.dataset.stackChecked = ''; });
                scan(document);
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
