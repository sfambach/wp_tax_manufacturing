/* Stefan 28.12.2026 (Auftrag 147524: «hätte ich darauf hingewiesen werden müssen. Und dann noch speichern können»): in «Planung»
   unticking a position and pressing «In Bereitstellung →» asks «Speichern und weiter / Ohne Speichern weiter / Abbrechen»
   (the modeller's save-state.js, F62); «Speichern und weiter» sends the 💾 with the ticks, then the step. Untouched, the step
   asks nothing. The page as OrdersPage draws it; live.js of the modeller saves in place against a tiny local server.

       node scripts/dev/step-asks-check.js        (needs Playwright and the modeller beside this repo; no WordPress)
       TAXMOD_ROOT=/path/to/wp-taxonomy-modeler node scripts/dev/step-asks-check.js */
'use strict';

const http = require('http');
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const modeller = process.env.TAXMOD_ROOT || path.join(__dirname, '../../../wp-taxonomy-modeler');
const files = {
    '/live.js': path.join(modeller, 'assets/live.js'),
    '/confirm-dialog.js': path.join(modeller, 'assets/confirm-dialog.js'),
    '/save-state.js': path.join(modeller, 'assets/save-state.js'),
    '/manufacturing.js': path.join(__dirname, '../../assets/manufacturing.js'),
};
let posts = [];
let unused = [];

function page() {
    const tick = (v, n) => `<tr><th class="check-column"><input type="checkbox" name="build[7][]" value="${v}" form="head"${unused.includes(v) ? '' : ' checked'}>`
        + `<input type="hidden" name="optional[7][]" form="head" value="${v}"></th><td>${n}</td></tr>`;

    return '<!doctype html><html><head><title>Auftrag</title></head><body><div id="wpbody-content"><div class="wrap taxmod-page">'
        + '<h1>Auftrag 147524 · ' + (unused.join(',') || 'alle') + '</h1>'
        + '<form method="post" id="head" action="/wp-admin/admin-post.php"><input type="hidden" name="do" value="save"></form>'
        + '<button type="submit" class="button taxmod-save" form="head" name="save" value="1">Speichern</button>'
        + '<form method="post" id="step" action="/wp-admin/admin-post.php" data-taxmod-leaves><input type="hidden" name="order" value="147524"></form>'
        + '<button type="submit" id="go" form="step" name="do" value="staging">In Bereitstellung →</button>'
        + '<div id="taxmod-mf-positions-147524"><table class="wp-list-table"><thead><tr><td class="check-column"></td><th>Position</th></tr></thead><tbody>'
        + tick('34708', 'Buchsenleiste (U1)') + tick('34709', 'D1 mini ESP32 (U1)') + tick('34710', 'ESP32-WROOM (U2)')
        + `</tbody></table><input type="hidden" name="left_out[7]" form="head" value="${unused.join(',')}" data-taxmod-mf-left-out="7"></div>`
        + '</div></div>' + Object.keys(files).map((f) => `<script src="${f}"></script>`).join('') + '</body></html>';
}

const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://x');

    if (req.method === 'POST') {
        let body = '';
        req.on('data', (c) => { body += c; });
        req.on('end', () => {
            const form = new URLSearchParams(/multipart/.test(req.headers['content-type'] || '') ? '' : body);
            for (const m of body.matchAll(/name="([^"]+)"\r\n\r\n([^\r]*)\r\n/g)) {
                form.append(m[1], m[2]);
            }
            if (form.get('do') === 'save') {
                const built = form.getAll('build[7][]');
                unused = form.getAll('optional[7][]').filter((p) => !built.includes(p));
                posts.push('save:' + unused.join('+'));
            } else {
                posts.push('step:' + form.get('do'));
            }
            res.writeHead(303, { Location: '/wp-admin/admin.php?page=taxmod-lager-modul&auftrag=147524' });
            res.end();
        });
        return;
    }

    if (url.pathname === '/wp-admin/admin.php') {
        res.writeHead(200, { 'Content-Type': 'text/html' });
        res.end(page());
        return;
    }

    res.writeHead(files[url.pathname] ? 200 : 404, { 'Content-Type': 'application/javascript' });
    res.end(files[url.pathname] ? fs.readFileSync(files[url.pathname]) : '');
});

server.listen(0, '127.0.0.1', async () => {
    const base = 'http://127.0.0.1:' + server.address().port + '/wp-admin/admin.php?page=taxmod-lager-modul&auftrag=147524';
    const browser = await chromium.launch();
    const tab = await browser.newPage();
    let bad = 0;
    const check = (ok, what) => { console.log((ok ? '  ok   ' : '  FAIL ') + what); bad += ok ? 0 : 1; };
    const fresh = async () => { posts = []; unused = []; await tab.goto(base); };
    const choice = (text) => tab.locator('.taxmod-confirm .taxmod-dialog-foot button', { hasText: text });

    try {
        await fresh();
        await tab.click('#go');
        await tab.waitForTimeout(600);
        check(posts.join(',') === 'step:staging' && await tab.locator('.taxmod-confirm').count() === 0, 'nothing changed: «In Bereitstellung →» goes without a question');

        await fresh();
        await tab.uncheck('[value="34708"]');
        await tab.uncheck('[value="34709"]');
        await tab.click('#go');
        await tab.waitForSelector('.taxmod-confirm', { timeout: 3000 });
        const labels = (await tab.locator('.taxmod-confirm .taxmod-dialog-foot button').allTextContents()).join(' | ');
        check(/Save and go on/.test(labels) && /Go on without saving/.test(labels) && /Cancel/.test(labels), 'both U1 unticked: the step asks first: ' + labels);
        await choice('Cancel').first().click();
        await tab.waitForTimeout(300);
        check(posts.length === 0 && !(await tab.isChecked('[value="34708"]')), '«Abbrechen» sends nothing, the ticks stay as set');

        await tab.click('#go');
        await tab.waitForSelector('.taxmod-confirm', { timeout: 3000 });
        await choice('Save and go on').click();
        await tab.waitForFunction(() => /34708,34709/.test(document.querySelector('h1').textContent), null, { timeout: 5000 }).catch(() => null);
        await tab.waitForTimeout(800);
        check(posts.join(',') === 'save:34708+34709,step:staging', '«Speichern und weiter» saves the left-out positions, then the step: ' + posts.join(','));

        await fresh();
        await tab.uncheck('[value="34710"]');
        await tab.click('#go');
        await tab.waitForSelector('.taxmod-confirm', { timeout: 3000 });
        await choice('Go on without saving').click();
        await tab.waitForTimeout(800);
        check(posts.join(',') === 'step:staging', '«Ohne Speichern weiter» sends the step alone: ' + posts.join(','));
    } catch (error) {
        check(false, String(error));
    }

    await browser.close();
    server.close();
    console.log(bad === 0 ? '\nall green' : `\n${bad} failed`);
    process.exit(bad === 0 ? 0 : 1);
});
