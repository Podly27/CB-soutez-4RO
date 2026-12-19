'use strict';

const { chromium } = require('playwright-core');
const ORIGIN = 'https://4ro.infinityfreeapp.com';
const fields = ['name', 'email', 'subject', 'message'];

function requireCheck(ok) {
    if (!ok) throw new Error('Check failed');
}

async function redirect(context, url) {
    // Share only the fresh guest session. Inspect each application redirect before proceeding.
    const response = await context.request.get(url, { maxRedirects: 0, timeout: 15000 });
    try {
        requireCheck(response.status() === 302 && response.headers().location);
        return new URL(response.headers().location, url);
    } finally {
        await response.dispose();
    }
}

// An isolated Google sign-in page can reveal a revoked client or an unregistered
// callback. Do not enter credentials, grant consent, or follow a callback to 4RO.
async function signInScreen(browser, target, fixture) {
    const context = await browser.newContext({ serviceWorkers: 'block', acceptDownloads: false });
    try {
        const tab = await context.newPage();
        await context.route('**/*', route => {
            if (fixture) return route.fulfill({ contentType: 'text/html', body: fixture });
            const req = route.request();
            const url = new URL(req.url());
            if (url.origin === 'https://accounts.google.com' && req.method() === 'GET') {
                return route.continue();
            }
            if (!req.isNavigationRequest() && req.method() === 'GET'
                && url.origin === 'https://www.gstatic.com') return route.continue();
            return route.abort();
        });
        await tab.goto(target.href, { waitUntil: 'domcontentloaded', timeout: 20000 });
        await tab.locator('input[type="email"], input[type="text"][name="identifier"][autocomplete="username"]').first().waitFor({ timeout: fixture ? 1000 : 10000 });
        requireCheck(new URL(tab.url()).origin === 'https://accounts.google.com');
    } finally {
        await context.close();
    }
}

async function google(page, origin, visit) {
    const path = origin + '/login/google';
    requireCheck(await page.locator('a[href]').evaluateAll((links, url) =>
        links.some(link => link.href === url), path));
    const first = await redirect(page.context(), path);
    requireCheck(first.href === origin + '/auth/google');
    const target = await redirect(page.context(), first.href);
    const params = target.searchParams;
    requireCheck(target.origin === 'https://accounts.google.com' && !target.username && !target.password
        && ['/o/oauth2/auth', '/o/oauth2/v2/auth'].includes(target.pathname)
        && !target.hash && !params.has('client_secret') && !params.has('error'));
    requireCheck(params.size === 5);
    for (const key of ['client_id', 'response_type', 'redirect_uri', 'scope', 'state']) {
        requireCheck(params.getAll(key).length === 1);
    }
    requireCheck(params.get('redirect_uri') === origin + '/auth/google/callback'
        && params.get('response_type') === 'code'
        && /^[\w-]+\.apps\.googleusercontent\.com$/.test(params.get('client_id'))
        && params.get('state').length >= 32
        && ['openid', 'email', 'profile'].every(s => params.get('scope').split(/\s+/).includes(s)));
    await visit(target);
}

// No populated field, duplicate parameter, unexpected input or second POST may reach 4RO.
function emptyContact(body) {
    const data = new URLSearchParams(body);
    const tokens = ['_token', '_csrf', 'g-recaptcha-response'];
    return data.size === fields.length + tokens.length
        && fields.every(key => data.get(key) === '')
        && tokens.every(key => data.get(key)?.trim());
}

async function captcha(page, origin, submitted) {
    const form = page.locator('#contact-form');
    requireCheck(await form.evaluate((el, url) => el.method === 'post' && el.action === url,
        origin + '/message'));
    const script = page.locator('script[data-form="contact-form"]');
    requireCheck(await script.evaluate(el => Boolean(el.dataset.site && el.dataset.action)
        && ['v3', 'enterprise'].includes(el.dataset.mode)));
    const [response] = await Promise.all([
        page.waitForResponse(r => r.url() === origin + '/message' && r.request().method() === 'POST',
            { timeout: 22000 }),
        form.locator('button[type="submit"]').press('Enter', { timeout: 5000 }),
    ]);
    requireCheck(submitted() && response.status() === 302);
    const verdict = await response.headerValue('x-4ro-recaptcha');
    if (verdict === 'rejected-score') {
        const alert = page.locator('#contact-message .alert-danger');
        requireCheck((await alert.innerText()).trim() === 'Zprávu se nepodařilo odeslat, zkuste to prosím později.');
        return 'rejected-score';
    }
    requireCheck(verdict === 'verified');
    const errors = page.locator('#contact-message .alert-danger li');
    await errors.first().waitFor({ state: 'attached', timeout: 15000 });
    const text = await errors.allTextContents();
    requireCheck(text.length === fields.length
        && fields.every(field => text.some(line => line.trim() === 'Pole ' + field + ' je vyžadováno.')));
}

async function check(browser, origin = ORIGIN, fixtureVisit) {
    const local = /^http:\/\/127\.0\.0\.1:\d+$/.test(origin);
    requireCheck(local ? typeof fixtureVisit === 'function' : origin === ORIGIN);
    const visit = target => {
        if (!local) return signInScreen(browser, target);
        const html = fixtureVisit(target);
        requireCheck(typeof html === 'string' && html.length);
        return signInScreen(browser, target, html);
    };
    const context = await browser.newContext({
        locale: 'cs-CZ', serviceWorkers: 'block', acceptDownloads: false,
    });
    let sent = false;
    try {
        const page = await context.newPage();
        page.setDefaultTimeout(10000);
        await context.route('**/*', route => {
            const req = route.request();
            const url = new URL(req.url());
            if (url.origin === origin) {
                if (req.method() === 'GET' && (url.pathname === '/' || url.pathname === '/aes.js'
                    || url.pathname.startsWith('/static/'))) return route.continue();
                if (!sent && req.method() === 'POST' && url.href === origin + '/message'
                    && req.headers()['content-type']?.startsWith('application/x-www-form-urlencoded')
                    && emptyContact(req.postData())) {
                    sent = true;
                    return route.continue();
                }
            } else if (!local && ['https://www.google.com', 'https://www.gstatic.com',
                'https://recaptcha.google.com'].includes(url.origin) && url.pathname.startsWith('/recaptcha/')) {
                return route.continue();
            }
            return route.abort();
        });
        await page.goto(origin + '/', { waitUntil: 'commit', timeout: 20000 });
        // Wait for the hosting provider's JavaScript check to finish.
        await page.locator('a[href$="/login/google"], #contact-form').first()
            .waitFor({ state: 'attached', timeout: 30000 });
        await page.waitForLoadState('domcontentloaded');
        const results = {};
        for (const [label, run] of [
            ['Google sign-in screen', () => google(page, origin, visit)],
            ['reCAPTCHA contact', () => captcha(page, origin, () => sent)],
        ]) {
            try {
                results[label] = (await run()) ?? true;
            } catch {
                results[label] = false;
            }
        }
        return results;
    } finally {
        await context.close();
    }
}

function reportLowScore(results, output) {
    if (results['reCAPTCHA contact'] === 'rejected-score' && output) {
        require('node:fs').appendFileSync(output, 'low_score=true\n');
    }
}

async function main() {
    const browser = await chromium.launch({ channel: 'chrome', chromiumSandbox: true });
    try {
        const results = await check(browser);
        reportLowScore(results, process.env.GITHUB_OUTPUT);
        for (const [label, passed] of Object.entries(results)) {
            if (passed === 'rejected-score') {
                console.log('::warning::reCAPTCHA recognized the token but rejected the automated guest for low score. Waiting for the separate regular browser check.');
            } else if (passed === true) console.log(label + ' OK');
            else {
                console.error('::error::' + label + ' not confirmed. Release remains live. Check manually.');
                process.exitCode = 1;
            }
        }
    } finally {
        await browser.close();
    }
}

if (require.main === module) main().catch(() => {
    // Playwright errors can include URLs, OAuth state and form tokens.
    console.error('::error::Live browser checks incomplete. Release remains live. Check manually.');
    process.exitCode = 1;
});
module.exports = { check, emptyContact, reportLowScore };
