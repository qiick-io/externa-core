import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const browser = await chromium.launch();

try {
    for (const colorScheme of ['light', 'dark']) {
        const page = await browser.newPage({ colorScheme });
        page.setDefaultTimeout(15_000);
        const pageErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                console.error(message.text());
            }
        });
        page.on('requestfailed', (request) =>
            console.error(request.url(), request.failure()?.errorText),
        );

        try {
            const login = await page.goto(`${process.env.APP_URL}/login`);
            assert.equal(login?.status(), 200);
            await page
                .locator('input[name="email"]')
                .fill('gate-admin@example.test');
            await page
                .locator('input[name="password"]')
                .fill('Upgrade smoke fixture 785!');
            await page.locator('form button[type="submit"]').click();
            await page.waitForURL((url) => url.pathname !== '/login');
            const dashboard = await page.goto(
                `${process.env.APP_URL}/dashboard`,
            );
            assert.equal(dashboard?.status(), 200);
            await page.locator('#app main').waitFor();
            const collections = await page.goto(
                `${process.env.APP_URL}/collections`,
            );
            assert.equal(collections?.status(), 200);
            await page.getByText('Newsroom', { exact: true }).first().waitFor();
            assert.deepEqual(pageErrors, []);
            console.log(
                `Login, dashboard and seeded collections passed in ${colorScheme} mode.`,
            );
        } catch (error) {
            console.error(page.url(), pageErrors);
            await page.screenshot({
                path: `${process.env.UPGRADE_GATE_BROWSER_EVIDENCE}/browser-${colorScheme}.png`,
            });
            throw error;
        } finally {
            await page.close();
        }
    }
} finally {
    await browser.close();
}
