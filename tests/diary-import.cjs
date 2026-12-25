// Run against a local test instance with an open contest and the seeded categories.
const assert = require('node:assert/strict');
const { test } = require('node:test');
const { chromium } = require('playwright-core');

async function localBrowser(t) {
    const base = 'http://127.0.0.1:8413';
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM });
    t.after(() => browser.close());
    const page = await browser.newPage({ viewport: { width: 375, height: 812 } });
    page.setDefaultTimeout(5000);
    // CDN jQuery is blocked in this offline test, so dismiss the site's loading overlay.
    await page.addInitScript(() => document.addEventListener('DOMContentLoaded', () => {
        document.getElementById('loader-wrapper')?.remove();
    }));
    const requests = [];
    await page.route('**/*', route => {
        const req = route.request();
        if (new URL(req.url()).origin !== base) return route.abort();
        requests.push(req);
        return route.continue();
    });

    return { base, page, requests };
}

test('4RO import via link, clipboard, file and drop', async t => {
    const { base, page, requests } = await localBrowser(t);
    const record = {
        version: 1, category: 'Pěšák', callSign: 'Expedice Morava', qthName: 'Žďár + Černá & Háj',
        qthLocator: 'jn89he', qsoCount: 12, email: 'test@example.org', diaryUrl: 'https://example.org/a?b=1&x=3',
        _csrf: 'invalid', step: 1, diaryOptions: 'ignored'
    };
    const link = base + '/submission?step=2&import=1';
    await page.goto(link + '#4ro=' + encodeURIComponent(JSON.stringify(record)));
    assert.equal(page.url(), link + '#scroll');
    assert.equal(await page.inputValue('#qthName'), record.qthName);
    assert.equal(await page.inputValue('#qthLocator'), 'JN89HE');
    assert.equal(await page.inputValue('#category'), record.category);
    assert.equal(await page.inputValue('#diaryUrl'), record.diaryUrl);
    const token = await page.inputValue('#submission-form [name=_csrf]');
    assert.ok(token && token !== record._csrf);
    assert.equal(await page.inputValue('#submission-form [name=step]'), '2');
    assert.equal(await page.inputValue('#submission-form [name=diaryOptions]'), '');

    await page.goto(base + '/submission');
    await page.goto(link + '#4ro=%FF');
    assert.ok(await page.isVisible('#import-status.alert-danger'));
    await page.goto(base + '/submission');
    await page.click('a[href*="import=1"]');
    const paste = async value => {
        if (!await page.isVisible('#import-text')) await page.click('#diary-import summary');
        await page.fill('#import-text', value);
        await page.click('#import-apply');
    };
    await paste(JSON.stringify(record));
    assert.equal(await page.inputValue('#callSign'), record.callSign);
    for (const bad of ['{', { version: 2 }, { qsoCount: -1 }, { qthLocator: 'XX99YY' },
        { diaryUrl: 'javascript:alert(1)' }, { callSign: 'x'.repeat(17000) }]) {
        await paste(typeof bad === 'string' ? bad : JSON.stringify({ ...record, ...bad }));
        assert.ok(await page.isVisible('#import-status.alert-danger'));
        assert.equal(await page.inputValue('#callSign'), record.callSign);
    }

    const file = JSON.stringify({ ...record, callSign: 'Soubor', category: 'unknown', contest: 'closed', email: null });
    await page.setInputFiles('#import-file', { name: 'denik.4ro.json', mimeType: 'application/json', buffer: Buffer.from(file) });
    await page.waitForSelector('#import-status.alert-warning');
    assert.equal(await page.inputValue('#callSign'), 'Soubor');
    for (const id of ['contest', 'category', 'email']) assert.equal(await page.inputValue('#' + id), '');

    await page.click('#diary-import summary');
    await page.locator('#import-drop').evaluate((target, payload) => {
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(new File([payload], 'denik.json'));
        target.dispatchEvent(new DragEvent('drop', { dataTransfer }));
    }, JSON.stringify(record));
    await page.waitForSelector('#import-status.alert-success');
    assert.equal(await page.inputValue('#callSign'), record.callSign);
    assert.ok(requests.every(req => req.method() === 'GET' && !req.url().includes('4ro=')));
});

test('developer test receives the form without a production POST', async t => {
    const { base, page, requests } = await localBrowser(t);
    const sample = { ...require('../docs/denik.4ro.json'), contest: 'Zima 2026' };
    const url = base + '/submission/test';
    const payload = Buffer.from(JSON.stringify(sample)).toString('base64url');
    await page.goto(url + '?prefill=' + payload + '&i=1');
    assert.equal(page.url(), url + '#scroll');
    assert.equal(await page.inputValue('#contest'), 'TEST');
    assert.equal(await page.inputValue('#callSign'), sample.callSign);
    assert.ok(await page.isVisible('#import-status.alert-success'));
    assert.equal(await page.getAttribute('#submission-form', 'action'), url + '#scroll');
    await page.fill('#qsoCount', '0');
    await page.click('#submission-form button[type=submit]');
    await page.waitForSelector('.alert-danger');
    assert.equal(await page.inputValue('#callSign'), sample.callSign);
    await page.fill('#qsoCount', '12');
    await page.click('#submission-form button[type=submit]');
    await page.waitForSelector('.alert-success');
    assert.match(await page.innerText('.alert-success'), /Server přijal a ověřil hlášení/);
    await page.click('a:has-text("Vyzkoušet další hlášení")');
    await page.waitForSelector('#submission-form');
    assert.equal(await page.inputValue('#callSign'), '');
    assert.equal(await page.inputValue('#contest'), 'TEST');
    assert.deepEqual(requests.filter(req => req.method() === 'POST').map(req => req.url()), [url, url]);
});
