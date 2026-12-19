'use strict';

const { chromium } = require('playwright-core');
const { createInterface } = require('node:readline');
const { once } = require('node:events');

async function confirm() {
    // The parent owns the deployment. EOF closes this isolated browser.
    const input = createInterface({ input: process.stdin });
    const stopped = once(input, 'close');
    const [line] = await once(input, 'line');
    const { origin, page, name, nonce } = JSON.parse(line);
    if (!(origin === 'https://4ro.infinityfreeapp.com' || /^http:\/\/127\.0\.0\.1:\d+$/.test(origin))
        || !/^unpack-[a-f0-9]{40}\.php$/.test(page) || !/^[a-f0-9]{48}$/.test(nonce)) {
        throw Error();
    }
    const url = origin + '/' + page;
    const browser = await chromium.launch({
        channel: process.env.PLAYWRIGHT_BROWSERS_PATH ? undefined : 'chrome',
        chromiumSandbox: true,
    });
    try {
        const context = await browser.newContext({ serviceWorkers: 'block', acceptDownloads: false });
        const tab = await context.newPage();
        // Allow the provider's normal same-origin browser check, never submit elsewhere.
        await context.route('**/*', route => {
            const request = route.request();
            const target = new URL(request.url());
            const samePage = target.origin + target.pathname === url;
            const allowed = target.origin === origin && (
                (request.method() === 'GET' && (!request.isNavigationRequest() || samePage))
                || (request.method() === 'POST' && samePage && request.postData() === 'confirm=' + nonce)
            );
            return allowed ? route.continue() : route.abort();
        });
        await tab.goto(url, { waitUntil: 'commit' });
        await tab.getByRole('heading', { level: 1, name: '4RO · ' + name, exact: true }).waitFor({ timeout: 30000 });
        const form = tab.locator('form[method="post"]:not([action])')
            .filter({ has: tab.locator('input[type="hidden"][name="confirm"][value="' + nonce + '"]') });
        await form.getByRole('button', { name: 'Rozbalit a ověřit vydání 4RO', exact: true })
            .press('Enter', { timeout: 5000 });
        // The existing PHP page drives all remaining requests, including health and cleanup.
        await Promise.race([stopped, once(tab, 'close'), once(tab, 'crash'), once(browser, 'disconnected')]);
    } finally {
        await browser.close();
    }
}

// Never echo browser diagnostics, URLs or form contents into the Actions log.
confirm().then(() => process.exit(0), () => process.exit(1));
