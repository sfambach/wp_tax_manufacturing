/* Fertigung: printing the pick list without an inline handler (architecture 16.11., G3). Bound on the document, so what the
   live update puts in place (D-1408) works without setting up again. */
(function () {
    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('[data-taxmod-mf-print]')) {
            window.print();
        }
    });
})();

/* D-1412: the tick in the head of a grid with ticks selects every row. ListPage::grid escapes its heads, so the box is put in
   here; bound on the document like the print, so a live update keeps it working. */
(function () {
    function heads() {
        document.querySelectorAll('table.taxmod-mf-ticks').forEach(function (table) {
            var head = table.querySelector('thead th');

            if (!head || head.querySelector('input')) {
                return;
            }

            var all = document.createElement('input'); // G20: «all» tick of the head, no field value, Fertigung
            all.type = 'checkbox';
            all.className = 'taxmod-mf-all';
            all.setAttribute('aria-label', head.textContent || 'Alle');
            head.textContent = '';
            head.appendChild(all);
        });
    }

    document.addEventListener('change', function (event) {
        var all = event.target;

        if (!all.classList || !all.classList.contains('taxmod-mf-all')) {
            return;
        }

        // Only the row ticks: a row's other boxes open dialogs (Live-Check 21.11.: 15 dialogs, «Etikett drucken» among them).
        // Each box announces its change, so the bulk bar counts at the first click.
        all.closest('table').querySelectorAll('tbody input[type="checkbox"]:is([name="selected[]"], [name="pick_deal[]"], [name="scrap_deal[]"], [name="pick[]"], [name="refill_deal[]"])').forEach(function (box) {
            if (box.disabled || box.checked === all.checked) {
                return;
            }

            box.checked = all.checked;
            box.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', heads);
    } else {
        heads();
    }

    document.addEventListener('taxmod:replaced', heads);
})();

/* D-1475: the stopwatch's time runs on while the page is open. Only shown — the server counts at «Zeit anhalten». */
(function () {
    var loaded = Date.now();

    function tick() {
        document.querySelectorAll('[data-taxmod-mf-timer]').forEach(function (shown) {
            var base = shown.getAttribute('data-taxmod-mf-timer');

            if (base === '') {
                return;
            }

            var minutes = Math.floor((Number(base) + (Date.now() - loaded) / 1000) / 60);
            shown.textContent = Math.floor(minutes / 60) + ':' + String(minutes % 60).padStart(2, '0') + ' h';
        });
    }

    setInterval(tick, 15000);
    document.addEventListener('taxmod:replaced', function () {
        loaded = Date.now();
    });
})();

// F54 (Stefan 19.12. «die oberste … entfernt, das Feld sollte auch weg sein»): a build plan dropped with its trash leaves the
// list; only the one empty chooser at the end stays to add a plan. The row stays in the form (hidden) and sends nothing.
(function () {
    'use strict';

    // e2e 19.12.: an order keeps at least one plan — the server refuses none («Kein Bauplan gewählt.»), so the last plan shows no trash.
    function lastPlanKeepsItsTrashHidden(list) {
        var rows = Array.prototype.filter.call(list.children, function (row) {
            return row.classList.contains('taxmod-mf-plan') && ! row.hidden && row !== list.lastElementChild;
        });

        rows.forEach(function (row) {
            Array.prototype.forEach.call(row.querySelectorAll('.taxmod-record-clear'), function (trash) {
                trash.hidden = rows.length <= 1;
            });
        });
    }

    function allPlanLists() {
        var lists = [];

        Array.prototype.forEach.call(document.querySelectorAll('.taxmod-mf-plan'), function (row) {
            if (row.parentNode && lists.indexOf(row.parentNode) === -1) {
                lists.push(row.parentNode);
            }
        });

        lists.forEach(lastPlanKeepsItsTrashHidden);
    }

    document.addEventListener('taxmod-record-picked', function (event) {
        var row = event.target instanceof Element ? event.target.closest('.taxmod-mf-plan') : null;

        if (row && event.detail && event.detail.cleared && row.parentNode && row.parentNode.lastElementChild !== row) {
            row.hidden = true;
        }

        if (row && row.parentNode) {
            lastPlanKeepsItsTrashHidden(row.parentNode);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', allPlanLists);
    } else {
        allPlanLists();
    }
})();

/* Stefan 19.12. «drei schöne Tabs»: the order's lists as the modeller's record tabs (Bestückung, Lager-Umbuchungen, Buchungen …).
   Every panel is on the page — the fitting's fields belong to the head's 💾 — so a click only shows another; the address and the
   forms' `ansicht` follow, so a reload or an act comes back to the same tab. */
(function () {
    'use strict';

    function slugOf(link) {
        try {
            return new URL(link.href, window.location.href).searchParams.get('ansicht') || '';
        } catch (e) {
            return '';
        }
    }

    function show(link, box) {
        var slug = slugOf(link);

        if (slug === '' || !box.querySelector('[data-taxmod-mf-panel="' + slug + '"]')) {
            return false;
        }

        box.querySelectorAll('.taxmod-record-view').forEach(function (tab) {
            var on = tab === link;

            tab.classList.toggle('is-active', on);

            if (on) {
                tab.setAttribute('aria-current', 'page');
            } else {
                tab.removeAttribute('aria-current');
            }
        });

        box.querySelectorAll('[data-taxmod-mf-panel]').forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-taxmod-mf-panel') !== slug;
        });

        document.querySelectorAll('input[type="hidden"][name="ansicht"]').forEach(function (field) {
            field.value = slug;
        });

        if (window.history && window.history.replaceState) {
            window.history.replaceState(window.history.state, '', link.href);
        }

        return true;
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('.taxmod-record-view') : null;
        var box  = link ? link.closest('[data-taxmod-mf-tabs]') : null;

        if (!box || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
            return;
        }

        if (show(link, box)) {
            event.preventDefault();
        }
    });
})();

/* Stefan 22.12. «oben schalter andere projekte erlauben»: the switch loads the order with or without other projects' boxes.
   Stefan 01.01.2027: the switch «Nur neueste Revision» above the revision lists reloads the same way.
   requestSubmit goes through the modeller's live forms (D-1408). */
(function () {
    document.addEventListener('change', function (event) {
        var form = event.target.closest && event.target.closest('form.taxmod-mf-foreign, form.taxmod-mf-latest');

        if (!form) {
            return;
        }

        if (form.requestSubmit) {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });
})();

/* Stefan 28.12.2026 (Auftrag 147524, «ich kann gar nicht speichern»): the planning ticks «wird gebaut» stand in the check column,
   which the modeller's save state reads as a bulk selection (F60) — unticking woke no 💾, and the choice was lost on the next step.
   Per board one hidden field outside that column holds the positions left out; it is written here after every tick (also the
   head's «alle», which WordPress sets without an event) and announces its change, so the 💾 wakes and leaving the page asks. */
(function () {
    'use strict';

    function ticksOf(mirror) {
        var name = 'build[' + mirror.getAttribute('data-taxmod-mf-left-out') + '][]';

        return Array.prototype.filter.call(mirror.form ? mirror.form.elements : [], function (field) {
            return field.name === name && field.type === 'checkbox';
        });
    }

    function follow() {
        document.querySelectorAll('input[data-taxmod-mf-left-out]').forEach(function (mirror) {
            var left = ticksOf(mirror).filter(function (tick) {
                return !tick.checked;
            }).map(function (tick) {
                return tick.value;
            }).join(',');

            if (left !== mirror.value) {
                mirror.value = left;
                mirror.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    }

    function later(event) {
        var target = event.target;

        if (target && target.type === 'checkbox' && document.querySelector('input[data-taxmod-mf-left-out]')) {
            setTimeout(follow, 0);
        }
    }

    document.addEventListener('change', later);
    document.addEventListener('click', later);
})();
