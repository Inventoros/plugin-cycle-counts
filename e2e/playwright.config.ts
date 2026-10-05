import { defineConfig, devices } from '@playwright/test';
import { fileURLToPath } from 'url';
import path from 'path';

/**
 * Browser tests of the counting screen. Run from the Inventoros root, with the
 * plugin installed at plugins/cycle-counts and activated, the E2E seeder run and
 * the app served:
 *
 *     php artisan db:seed --class=E2ETestSeeder --force
 *     php artisan plugin:activate cycle-counts
 *     php artisan serve --port=8000 &
 *     APP_URL=http://127.0.0.1:8000 npx playwright test -c plugins/cycle-counts/e2e/playwright.config.ts
 *
 * The specs reseed their own documents (e2e/seed.php) and never use the
 * mouse: the counting screen has to work from a scanner and the keyboard alone.
 */
const here = path.dirname(fileURLToPath(import.meta.url));

export default defineConfig({
    testDir: here,
    testMatch: /.*\.spec\.ts/,
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 1 : 0,
    reporter: [['list']],
    timeout: 60000,
    expect: { timeout: 10000 },
    outputDir: path.join(here, 'test-results'),
    use: {
        baseURL: process.env.APP_URL || 'http://127.0.0.1:8000',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'desktop',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 900 } },
        },
        {
            name: 'handheld',
            use: { ...devices['Desktop Chrome'], viewport: { width: 375, height: 812 }, hasTouch: true, isMobile: true },
            testMatch: /.*\.spec\.ts/,
        },
    ],
});
