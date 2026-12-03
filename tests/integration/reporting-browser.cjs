const { chromium } = require('playwright');
(async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage({ viewport: { width: 1100, height: 1000 } });
        const errors = [];
        const writes = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('request', request => { if (request.method() === 'POST') writes.push(request.url()); });
        await page.goto('http://localhost:8888/reporting-preview.html');
        await page.getByText('Help show that people use WP Apps', { exact: true }).click();
        const form = page.locator('[data-wp-app-reporting-form]');
        await form.getByLabel('Include this installation in community counts').check();
        await form.getByLabel('Contribute public examples').check();
        await form.getByText('Preview public links offered by this app').click();
        await page.waitForTimeout(1200);
        if (!(await form.getByLabel('Include this installation in community counts').isChecked()) || !(await form.getByLabel('Contribute public examples').isChecked())) throw new Error('Reporting choices did not remain selected');
        if (writes.length) throw new Error('Reporting choices triggered an automatic form save: ' + writes);
        if (errors.length) throw new Error(errors.join('\n'));
        await form.locator('..').screenshot({ path: '/tmp/reporting-settings-desktop.png' });
        await page.setViewportSize({ width: 390, height: 844 });
        if (await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)) throw new Error('Settings overflow the mobile viewport');
        await form.locator('..').screenshot({ path: '/tmp/reporting-settings-mobile.png' });
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
