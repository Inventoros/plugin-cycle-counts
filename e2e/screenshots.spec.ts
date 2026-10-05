import { expect, test, type Page } from '@playwright/test';
import { execSync } from 'child_process';
import { fileURLToPath } from 'url';
import path from 'path';

/**
 * README screenshots. Only runs with SCREENSHOTS=1:
 *
 *     SCREENSHOTS=1 APP_URL=... npx playwright test -c plugins/cycle-counts/e2e/playwright.config.ts screenshots
 */
test.skip(!process.env.SCREENSHOTS, 'set SCREENSHOTS=1 to refresh the README screenshots');

const out = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'docs', 'screenshots');
let codes: Record<string, string | number>;

test.beforeAll(() => {
    const output = execSync('php plugins/cycle-counts/e2e/seed.php', { cwd: process.cwd(), encoding: 'utf8' });
    codes = JSON.parse(output.slice(output.indexOf('{')));
});

async function signIn(page: Page) {
    await page.goto('/login', { waitUntil: 'networkidle' });
    await page.locator('#email').fill('e2e-test@inventoros.test');
    await page.locator('#password').fill('E2ETestPassword123!');
    await page.keyboard.press('Enter');
    await page.waitForURL('**/dashboard');
}

const shot = (page: Page, name: string, project: string) =>
    page.screenshot({ path: path.join(out, `${name}${project === 'handheld' ? '-mobile' : ''}.png`), fullPage: true });

test('cycle count screenshots', async ({ page }, info) => {
    const project = info.project.name;
    await signIn(page);

    await page.goto('/p/cycle-counts', { waitUntil: 'networkidle' });
    await shot(page, 'my-counts', project);

    await page.goto(`/p/cycle-counts/counts/${codes.toCount}/count`, { waitUntil: 'networkidle' });
    await page.keyboard.type(String(codes.binC));
    await page.keyboard.press('Enter');
    await page.keyboard.type(String(codes.bolt));
    await page.keyboard.press('Enter');
    await page.keyboard.type(String(codes.bolt));
    await page.keyboard.press('Enter');
    await expect(page.getByText(/CC-BOLT-M10: 2/)).toBeVisible();
    await shot(page, 'count', project);

    if (project === 'handheld') {
        return;
    }

    await page.goto(`/p/cycle-counts/counts/${codes.inReview}`, { waitUntil: 'networkidle' });
    await shot(page, 'review', project);

    await page.goto(`/p/cycle-counts/counts/${codes.pending}`, { waitUntil: 'networkidle' });
    await shot(page, 'approval', project);

    await page.goto(`/p/cycle-counts/counts/${codes.toCount}/sheet`, { waitUntil: 'networkidle' });
    await shot(page, 'count-sheet', project);

    await page.goto(`/p/cycle-counts/history`, { waitUntil: 'networkidle' });
    await shot(page, 'history', project);

    await page.goto('/p/cycle-counts/new', { waitUntil: 'networkidle' });
    await shot(page, 'new-count', project);

    await page.goto('/p/cycle-counts/settings', { waitUntil: 'networkidle' });
    await shot(page, 'settings', project);
});
