const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = (condition, message) => { if (!condition) throw new Error(message); };
const root = 'http://localhost:8888';
const control = root + '/wp-admin/site-health.php?tab=wp-app-runtime';
const report = root + '/?rest_route=/runtime-test/v1/report';
const wp = args => execFileSync('wp', ['--path=/tmp/wordpress', '--skip-plugins', ...args], { encoding: 'utf8' });
const option = value => wp(['option', 'update', 'wp_app_runtime_break_newer', value]);
const mu = '/tmp/wordpress/wp-content/mu-plugins/wp-app-recovery.php';
const bootstrap = '/tmp/wordpress/wp-content/plugins/runtime-early/vendor/akirk/wp-app/src/bootstrap.php';
(async () => {
    const browser = await chromium.launch({ headless: true });
    const admin = await browser.newContext();
    const visitor = await browser.newContext();
    const originalBootstrap = fs.readFileSync(bootstrap);
    let page;
    try {
        page = await admin.newPage();
        await page.goto(root + '/wp-login.php');
        await page.locator('#user_login').fill('admin');
        await page.locator('#user_pass').fill('isolated-test-password');
        await Promise.all([page.waitForURL('**/wp-admin/**'), page.locator('#wp-submit').click()]);
        // Site Health keeps diagnostics and links to the existing settings editor.
        fs.renameSync(mu, mu + '.disabled');
        const initial = await (await visitor.request.get(report)).json();
        const repair = await page.evaluate(html => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            return doc.querySelector('a').href;
        }, initial.health_action);
        assert(repair.endsWith('options-general.php?page=wp-apps&tab=general#wp-app-provider'), 'Site Health must reuse the existing provider editor');
        await page.goto(root + '/wp-admin/site-health.php?tab=debug');
        await page.getByRole('button', { name: /WP Apps runtime/ }).click();
        assert(await page.getByText('Runtime version', { exact: true }).isVisible(), 'Site Health must expose runtime diagnostics');
        await page.goto(repair);
        const normalProvider = page.locator('#wp-app-provider');
        const normalSave = page.locator('[data-wp-app-settings-form] input[type=submit]');
        await Promise.all([
            page.waitForResponse(response => response.url().endsWith('/wp-admin/options.php') && response.request().method() === 'POST'),
            normalProvider.selectOption('runtime-early/runtime-early.php').then(() => normalSave.click()),
        ]);
        assert((await (await visitor.request.get(report)).json()).version === '2.0.0', 'The existing editor must persist a provider for visitors');
        await Promise.all([
            page.waitForResponse(response => response.url().endsWith('/wp-admin/options.php') && response.request().method() === 'POST'),
            normalProvider.selectOption('runtime-newer/runtime-newer.php').then(() => normalSave.click()),
        ]);
        const originalOptions = JSON.parse(wp(['option', 'get', 'wp_app_masterbar_settings', '--format=json']));
        delete originalOptions.provider;
        fs.renameSync(mu + '.disabled', mu);
        fs.copyFileSync(path.join(__dirname, '../fixtures/legacy-provider-bootstrap.php'), bootstrap);
        // A configuration pin must work before even the historical bootstrap runs.
        wp(['config', 'set', 'WP_APP_RUNTIME_PROVIDER', 'first']);
        const configText = fs.readFileSync('/tmp/wordpress/wp-config.php', 'utf8');
        assert(configText.indexOf('WP_APP_RUNTIME_PROVIDER') >= 0 && configText.indexOf('WP_APP_RUNTIME_PROVIDER') < configText.indexOf('wp-settings.php'), 'The fixture override must be defined before WordPress bootstraps');
        const firstPin = await (await visitor.request.get(report)).json();
        assert(firstPin.opcache_enabled === false, 'The fixture server must reload changing PHP files immediately');
        assert(firstPin.version === '2.0.0', 'The companion must honor a first-copy pin before a legacy bootstrap: ' + JSON.stringify(firstPin));
        wp(['config', 'delete', 'WP_APP_RUNTIME_PROVIDER']);
        assert((await (await visitor.request.get(report)).json()).version === '2.9.0', 'The companion must load the saved provider before a legacy bootstrap');
        // Only the independent companion needs its own emergency editor.
        await page.goto(control);
        const provider = page.locator('select[name=provider]');
        const save = page.getByRole('button', { name: 'Save provider for this site' });
        const nonce = await page.locator('input[name=_wpnonce]').inputValue();
        const badNonce = await admin.request.post(root + '/wp-admin/admin-post.php', { form: { action: 'wp_app_runtime_provider', provider: '', _wpnonce: 'invalid' } });
        assert(badNonce.status() === 403, 'Invalid nonces must not change providers');
        const unavailable = await admin.request.post(root + '/wp-admin/admin-post.php', { form: { action: 'wp_app_runtime_provider', provider: '../missing.php', _wpnonce: nonce } });
        assert(unavailable.status() === 400, 'Unavailable or traversal providers must be rejected');
        await provider.selectOption('runtime-early/runtime-early.php');
        await Promise.all([page.waitForNavigation(), save.click()]);
        assert((await (await visitor.request.get(report)).json()).version === '2.0.0', 'The normal companion controls must persist the same site-wide option');
        await provider.selectOption('runtime-newer/runtime-newer.php');
        await Promise.all([page.waitForNavigation(), save.click()]);
        const subscriber = await browser.newContext();
        const subscriberPage = await subscriber.newPage();
        await subscriberPage.goto(root + '/wp-login.php');
        await subscriberPage.locator('#user_login').fill('runtime-subscriber');
        await subscriberPage.locator('#user_pass').fill('isolated-test-password');
        await Promise.all([subscriberPage.waitForURL('**/wp-admin/**'), subscriberPage.locator('#wp-submit').click()]);
        const forbidden = await subscriber.request.post(root + '/wp-admin/admin-post.php', { form: { action: 'wp_app_runtime_provider', provider: '', _wpnonce: nonce } });
        assert(forbidden.status() === 403, 'Authenticated non-administrators must not change providers');
        await subscriber.close();
        option('1');
        assert((await visitor.request.get(report)).status() === 500, 'The fixture must cause a real fatal error');
        wp(['config', 'set', 'WP_APP_RUNTIME_RECOVERY', 'true', '--raw']);
        await page.goto(root + '/wp-admin/site-health.php');
        await Promise.all([page.waitForNavigation(), page.getByRole('navigation', { name: 'Secondary menu' }).getByRole('link', { name: 'WP Apps', exact: true }).click()]);
        assert(await page.getByText('Regular plugins are skipped on this Site Health request', { exact: false }).isVisible(), 'Site Health must stay accessible independently of the broken runtime');
        await provider.selectOption('runtime-early/runtime-early.php');
        await Promise.all([page.waitForNavigation(), save.click()]);
        assert((await (await visitor.request.get(report)).json()).version === '2.0.0', 'A Site Health provider change must restore the site for visitors');
        const saved = JSON.parse(wp(['option', 'get', 'wp_app_masterbar_settings', '--format=json']));
        assert(saved.provider === 'runtime-early/runtime-early.php', 'The provider choice must persist site-wide');
        delete saved.provider;
        assert(JSON.stringify(saved) === JSON.stringify(originalOptions), 'Saving the provider must preserve unrelated settings exactly');
        wp(['config', 'delete', 'WP_APP_RUNTIME_RECOVERY']);
        option('0');
        await page.goto(control);
        await page.screenshot({ path: '/tmp/runtime-recovery-desktop.png', fullPage: true });
        await page.setViewportSize({ width: 390, height: 844 });
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'Site Health controls must fit mobile screens');
        await page.screenshot({ path: '/tmp/runtime-recovery-mobile.png', fullPage: true });
        console.log('Site Health recovery passed: existing provider editor, Info diagnostics, legacy pinning, independent fatal recovery, capability and nonce checks, site-wide persistence.');
    } catch (error) {
        if (page) await page.screenshot({ path: '/tmp/runtime-recovery-failure.png', fullPage: true });
        throw error;
    } finally {
        if (fs.existsSync(mu + '.disabled')) fs.renameSync(mu + '.disabled', mu);
        fs.writeFileSync(bootstrap, originalBootstrap);
        option('0');
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
