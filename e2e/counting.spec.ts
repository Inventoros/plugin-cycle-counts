import { expect, test, type Page } from '@playwright/test';
import { execSync } from 'child_process';

/**
 * Counts a bin with the keyboard only, the way a keyboard-wedge scanner
 * does: type the code, press Enter. No test here clicks.
 */

type Codes = { toCount: number; inReview: number; pending: number; binC: string; bolt: string; bracket: string };

let codes: Codes;

test.beforeEach(() => {
    const output = execSync('php plugins/cycle-counts/e2e/seed.php', { cwd: process.cwd(), encoding: 'utf8' });
    codes = JSON.parse(output.slice(output.indexOf('{')));
});

async function signIn(page: Page) {
    await page.goto('/login', { waitUntil: 'networkidle' });
    await page.locator('#email').focus();
    await page.keyboard.type('e2e-test@inventoros.test');
    await page.locator('#password').focus();
    await page.keyboard.type('E2ETestPassword123!');
    await page.keyboard.press('Enter');
    await page.waitForURL('**/dashboard');
}

async function scan(page: Page, code: string) {
    await page.keyboard.type(code, { delay: 5 });
    await page.keyboard.press('Enter');
}

test('a bin is counted by scanning, with no expected quantities on screen', async ({ page }) => {
    await signIn(page);
    await page.goto(`/cycle-counting/counts/${codes.toCount}/count`, { waitUntil: 'networkidle' });

    await expect(page.locator('#cc-scan')).toBeFocused();
    // Blind: no Expected column, and none of the bin quantities (60, 48).
    await expect(page.getByRole('columnheader', { name: 'Expected' })).toHaveCount(0);

    await scan(page, codes.binC);
    await expect(page.getByText('Counting bin')).toBeVisible();

    await scan(page, codes.bolt);
    await scan(page, 'x59');
    await scan(page, '');
    await expect(page.getByText(/Saved CC-BOLT-M10: 59/)).toBeVisible();

    await scan(page, codes.bracket);
    await scan(page, 'x48');
    await scan(page, '');
    await expect(page.getByText(/Saved CC-BRK-90: 48/)).toBeVisible();

    await expect(page.getByText('Nothing left for you to count here.')).toBeVisible();
    const body = await page.locator('main').innerText();
    expect(body).not.toMatch(/\b60\b/);
});

test('an unknown code is refused without saving anything', async ({ page }) => {
    await signIn(page);
    await page.goto(`/cycle-counting/counts/${codes.toCount}/count`, { waitUntil: 'networkidle' });

    await scan(page, 'NOT-A-CODE');
    await expect(page.getByText('NOT-A-CODE is not on this count.')).toBeVisible();
    await expect(page.getByText(/Lines left for you: 2/)).toBeVisible();
});
