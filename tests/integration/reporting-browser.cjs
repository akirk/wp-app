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
        const preview = form.locator('.wp-app-profile-card');
        if (!(await preview.isVisible()) || !(await preview.locator('.wp-app-profile-avatar').isVisible())) throw new Error('Show the profile and circular avatar before opting in');
        await form.getByLabel('Allow wpapps.kirk.at to show my profile').check();
        if (!(await preview.isVisible()) || !(await form.locator('[data-profile-no-site]').isVisible())) throw new Error('Public profile preview must show the exact name/avatar without a site link by default');
        await form.getByLabel('Link my profile to this site').check();
        if (!(await preview.locator('[data-profile-link]').isVisible()) || !(await preview.locator('[data-profile-site]').isVisible())) throw new Error('Optional site link must be visible in the preview when submitted');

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
