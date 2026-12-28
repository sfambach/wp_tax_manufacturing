/* Stefan 28.12.2026 (Auftrag 147524, «Ich kann gar nicht speichern … der Speichern-Button ist aber nicht verfügbar»): in «Planung»
   unticking a position wakes the head's 💾 (the modeller's save state), the 💾 then sends the remaining ticks, a link away asks
   first, and the head's «alle» (set by WordPress without an event) is followed too.

       node scripts/dev/planning-ticks-save-check.js        (needs Playwright and the modeller beside this repo; no WordPress)
       TAXMOD_ROOT=/path/to/wp-taxonomy-modeler node scripts/dev/planning-ticks-save-check.js */
const { chromium } = require('playwright');
const path = require('path');

const modeller = process.env.TAXMOD_ROOT || path.join(__dirname, '../../../wp-taxonomy-modeler');

(async () => {
    const browser = await chromium.launch();
    const page    = await browser.newPage();
    let bad       = 0;
    const check   = (ok, what) => { console.log((ok ? '  ok   ' : '  FAIL ') + what); bad += ok ? 0 : 1; };

    // As OrdersPage draws it: the head form with its 💾, the positions below it joined by `form=`, ticks in the check column,
    // position 34711 already left out; the head tick as WordPress's common.js handles it (sets `checked`, fires nothing).
    await page.setContent(`<form id="head" method="post" action="about:blank"><button type="submit" class="button taxmod-save" name="do" value="save">💾</button>
        <input name="count" value="1"></form>
        <div id="taxmod-mf-positions-1" form="head"><table class="wp-list-table"><thead><tr><td class="check-column"><input type="checkbox" id="all"></td><th>Position</th></tr></thead><tbody>
        <tr><th class="check-column"><input type="checkbox" name="build[7][]" value="34708" form="head" checked><input type="hidden" name="optional[7][]" form="head" value="34708"></th><td>Buchsenleiste</td></tr>
        <tr><th class="check-column"><input type="checkbox" name="build[7][]" value="34709" form="head" checked><input type="hidden" name="optional[7][]" form="head" value="34709"></th><td>D1 mini</td></tr>
        <tr><th class="check-column"><input type="checkbox" name="build[7][]" value="34711" form="head"><input type="hidden" name="optional[7][]" form="head" value="34711"></th><td>Sockel</td></tr>
        </tbody></table><input type="hidden" name="left_out[7]" form="head" value="34711" data-taxmod-mf-left-out="7"></div>
        <a id="away" href="https://example.invalid/other">Aufträge</a>`);
    await page.evaluate(() => {
        window.asked = 0;
        window.taxmodChoose = () => { window.asked++; };
        // Last in line: the page stays (no real navigation in the check); a link the save state let through counts as gone.
        window.gone = 0;
        window.addEventListener('click', (e) => { if (e.target.id === 'away') { if (!e.defaultPrevented) { window.gone++; } e.preventDefault(); } });
        document.getElementById('all').addEventListener('click', (e) => {
            document.querySelectorAll('tbody .check-column input[type="checkbox"]').forEach((b) => { b.checked = e.target.checked; });
        });
    });
    await page.addScriptTag({ path: path.join(modeller, 'assets/save-state.js') });
    await page.addScriptTag({ path: path.join(__dirname, '../../assets/manufacturing.js') });

    const idle = () => page.evaluate(() => document.querySelector('.taxmod-save').classList.contains('taxmod-save-idle'));
    const left = () => page.evaluate(() => document.querySelector('[data-taxmod-mf-left-out]').value);
    const sent = () => page.evaluate(() => new FormData(document.getElementById('head')).getAll('build[7][]').join(','));

    check(await idle(), 'the 💾 is grey while nothing changed');
    await page.click('#away');
    check(await page.evaluate(() => window.asked === 0 && window.gone === 1), 'leaving without a change asks nothing');

    await page.uncheck('[name="build[7][]"][value="34708"]');
    await page.uncheck('[name="build[7][]"][value="34709"]');
    await page.waitForTimeout(50);
    check(!(await idle()), 'unticking Buchsenleiste and D1 mini wakes the 💾');
    check(await left() === '34708,34709,34711', 'the left-out field names the unticked positions: ' + await left());
    check(await sent() === '', 'the 💾 sends only the ticked positions (none left)');

    await page.click('#away');
    check(await page.evaluate(() => window.asked === 1 && window.gone === 1), 'a link away asks «Speichern / Verwerfen» first and stays');

    await page.click('#all');
    await page.waitForTimeout(50);
    check(await left() === '', 'the head\'s «alle» (no event of its own) is followed: ' + JSON.stringify(await left()));
    check(await sent() === '34708,34709,34711', 'after «alle» the 💾 sends every position');

    await browser.close();
    console.log(bad === 0 ? '\nall green' : `\n${bad} failed`);
    process.exit(bad === 0 ? 0 : 1);
})();
