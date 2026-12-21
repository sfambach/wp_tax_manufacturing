/* His word 2026-11-16 «habe zugewiesen übernimmt er aber nicht»: choosing in the stock's material search assigns at once;
   «Zuweisen» without «Übernehmen» first takes what is marked (D-1387). */
(function () {
    function send(form) {
        if (!form.querySelector('input[name=do][type=hidden]')) {
            var input = document.createElement('input'); // G20: hidden do=assign, no field value, Fertigung
            input.type = 'hidden';
            input.name = 'do';
            input.value = 'assign';
            form.appendChild(input);
        }
        // D-1408: requestSubmit goes through the modeller's live forms; submit() would reload the whole page.
        if (form.requestSubmit) {
            form.requestSubmit();
        } else {
            form.submit();
        }
    }

    document.addEventListener('taxmod-stock-material-picked', function (event) {
        var form = event.target.closest && event.target.closest('form.taxmod-mf-assign');
        if (form) {
            send(form);
        }
    });

    // D-1619: «Bestand hinzufügen …» confirms in the tree dialog with «Ins Gebinde umbuchen»; then its form goes.
    document.addEventListener('taxmod-browse-ok', function (event) {
        var form = event.target.closest && event.target.closest('form.taxmod-mf-addstock');
        var thing = form && form.querySelector('.taxmod-material-search-out[data-part=thing]');
        if (form && thing && thing.value !== '') {
            if (form.requestSubmit) {
                form.requestSubmit();
            } else {
                form.submit();
            }
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        // D-1615: «Bestand hinzufügen» in the fitting books, so it waits for its button — but takes what is marked the same way.
        if (!form.classList || !(form.classList.contains('taxmod-mf-assign') || form.classList.contains('taxmod-mf-addstock'))) {
            return;
        }
        var thing = form.querySelector('.taxmod-material-search-out[data-part=thing]');
        var take = form.querySelector('.taxmod-material-search-take');
        if (thing && thing.value === '' && take) {
            event.preventDefault();
            take.click();
        }
    }, true);
})();
