'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const http = require('node:http');
const { once } = require('node:events');
const { chromium } = require('playwright-core');
const { check, emptyContact } = require('./check-live.cjs');

const fields = ['name', 'email', 'subject', 'message'];
const body = 'name=&email=&subject=&message=&_csrf=fixture&_token=fixture&g-recaptcha-response=fixture';
test('only an empty contact with all three tokens may be sent', () => {
    assert.ok(emptyContact(body));
    for (const unsafe of [body + '&message=filled', body + '&extra=', body.replace('email=', 'email=a'),
        body.replace('response=fixture', 'response='), body.replace('_csrf=', 'csrf=')]) {
        assert.equal(emptyContact(unsafe), false);
    }
});

test('loopback OAuth and contact checks with the actual form script', async t => {
    const script = readFileSync('resources/views/components/recaptcha.blade.php', 'utf8')
        .match(/<script data-form=[^>]+>([\s\S]*?)<\/script>/)[1];
    let origin, scenario, posts;
    const unexpected = [];
    const server = http.createServer(async (req, res) => {
        const redirect = location => res.writeHead(302, { location }).end();
        if (req.url === '/' && req.method === 'GET') {
            res.setHeader('content-type', 'text/html; charset=utf-8');
            res.setHeader('set-cookie', 'guest=1; Path=/; HttpOnly');
            return res.end(`<!doctype html><a href="/login/google">Google</a>
                <script>window.grecaptcha = {ready: fn=>fn(), execute: async ()=>'fixture'};
                    window.grecaptcha.enterprise = window.grecaptcha;</script>
                <script data-form="contact-form" data-mode="${scenario.mode}" data-site="test" data-action="submit">${script}</script>
                <div id="contact-message">
                ${posts && scenario.low ? '<div class="alert-danger">Zprávu se nepodařilo odeslat, zkuste to prosím později.</div>' :
                posts ? '<ul class="alert-danger">' + fields.map(key =>
                    '<li>Pole ' + key + ' je vyžadováno.</li>').join('') + '</ul>' : ''}
                <form id="contact-form" method="post" action="message">
                <input type="hidden" name="_token" value="test"><input type="hidden" name="_csrf" value="test">
                ${fields.map(key => '<input name="' + key + '">').join('')}
                <button type="submit">Odeslat</button></form></div>`);
        }
        if (req.headers.cookie !== 'guest=1') return res.writeHead(403).end();
        if (req.url === '/login/google') return redirect('/auth/google');
        if (req.url === '/auth/google') {
            const params = new URLSearchParams({
                client_id: 'test.apps.googleusercontent.com', response_type: 'code',
                state: 'x'.repeat(40), scope: 'openid profile email',
                redirect_uri: origin + (scenario.badCallback ? '/wrong' : '/auth/google/callback'),
            });
            return redirect('https://accounts.google.com/o/oauth2/auth?' + params);
        }
        if (req.url === '/message' && req.method === 'POST') {
            let data = '';
            for await (const chunk of req) data += chunk;
            if (!emptyContact(data)) unexpected.push('invalid POST');
            posts++;
            if (!scenario.skipped) res.setHeader('X-4RO-Recaptcha', scenario.low ? 'rejected-score' : 'verified');
            return redirect('/');
        }
        unexpected.push(req.url);
        res.writeHead(404).end();
    });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    t.after(() => server.close());
    origin = 'http://127.0.0.1:' + server.address().port;
    const browser = await chromium.launch({
        channel: process.env.PLAYWRIGHT_BROWSERS_PATH ? undefined : 'chrome', chromiumSandbox: true,
    });
    t.after(() => browser.close());
    for (scenario of [{ mode: 'v3' }, { mode: 'enterprise', badCallback: true }, { mode: 'v3', skipped: true },
        { mode: 'v3', rejected: true }, { mode: 'v3', low: true }, { mode: 'v3', low: true, skipped: true }]) {
        posts = 0;
        let visits = 0;
        const visit = target => {
            visits++;
            assert.equal(target.origin, 'https://accounts.google.com');
            if (scenario.low) return '<input type="text" name="identifier" autocomplete="username">';
            return scenario.rejected ? '<p>invalid_client</p>' : '<input type="email">';
        };
        assert.deepEqual(await check(browser, origin, visit), {
            'Google sign-in screen': !scenario.badCallback && !scenario.rejected,
            'reCAPTCHA contact': scenario.low && !scenario.skipped ? 'rejected-score' : !scenario.skipped,
        });
        assert.equal(visits, scenario.badCallback ? 0 : 1);
        assert.equal(posts, 1);
        assert.deepEqual(unexpected, []);
    }
});

test('only a confirmed low score requests a browser check', t => {
    const { reportLowScore } = require('./check-live.cjs');
    const fs = require('node:fs');
    const dir = fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(), '4ro-test-'));
    const output = dir + '/output';
    t.after(() => fs.rmSync(dir, { recursive: true }));
    for (const result of [true, false, undefined]) {
        reportLowScore({ 'reCAPTCHA contact': result }, output);
    }
    assert.equal(fs.existsSync(output), false);
    reportLowScore({ 'reCAPTCHA contact': 'rejected-score' }, output);
    assert.equal(readFileSync(output, 'utf8'), 'low_score=true\n');
});

test('browser fallback automatically posts only tokens to its isolated endpoint', async t => {
    const component = readFileSync('resources/views/components/recaptcha.blade.php', 'utf8')
        .match(/<script data-form=[^>]+>([\s\S]*?)<\/script>/)[1];
    const pageTemplate = readFileSync('resources/views/captcha-check.blade.php', 'utf8');
    const browser = await chromium.launch({
        channel: process.env.PLAYWRIGHT_BROWSERS_PATH ? undefined : 'chrome', chromiumSandbox: true,
    });
    t.after(() => browser.close());
    for (const mode of ['v3', 'enterprise']) {
        const page = await browser.newPage();
        const calls = [];
        const url = 'http://127.0.0.1/message/check/releaseabcdef0-123-1';
        const html = pageTemplate.replace('<x-recaptcha formId="contact-form"/>',
            '<script>window.grecaptcha = {ready: fn=>fn(), execute: async ()=>"fixture"};' +
            'window.grecaptcha.enterprise = window.grecaptcha;</script>' +
            '<script data-form="contact-form" data-mode="' + mode + '" data-site="test" data-action="submit">' +
            component + '</script>').replace(/ action="[^"]+"/, ' action="' + url + '"')
            .replace('@csrf', '<input type="hidden" name="_token" value="token">')
            .replace('{{ Utilities::getCsrfToken() }}', 'csrf');
        await page.route('**/*', route => {
            const req = route.request();
            calls.push([req.method(), req.url(), req.postData()]);
            return route.fulfill({ contentType: 'text/html', body: req.method() === 'GET' ? html : 'finished' });
        });
        await page.goto(url, { waitUntil: 'commit' });
        await page.getByText('finished').waitFor({ timeout: 5000 });
        assert.deepEqual(calls, [['GET', url, null], ['POST', url, '_token=token&_csrf=csrf&g-recaptcha-response=fixture']]);
        await page.close();
    }
});
