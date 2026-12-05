import { defineConfig, devices } from '@playwright/test';

/**
 * E2E (docs/06 §1, §5): Chromium projects `phone` (360×800, touch) and `desktop` (1280×800), reduced
 * motion, axe. CI starts the app with synthetic data (DemoSeeder) before running these tests.
 * PW_CHROMIUM_PATH points at a preinstalled Chromium in Cloud sessions; CI installs its own.
 */
const executablePath = process.env.PW_CHROMIUM_PATH || undefined;

export default defineConfig({
    testDir: 'tests/e2e',
    outputDir: 'test-results',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    forbidOnly: !!process.env.CI,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]] : 'list',
    use: {
        baseURL: process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8000',
        locale: 'id-ID',
        timezoneId: 'Asia/Jakarta',
        reducedMotion: 'reduce',
        trace: 'off',
        screenshot: 'only-on-failure',
        launchOptions: { executablePath },
    },
    projects: [
        {
            name: 'phone',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 360, height: 800 },
                deviceScaleFactor: 2,
                isMobile: true,
                hasTouch: true,
                launchOptions: { executablePath },
            },
        },
        {
            name: 'desktop',
            use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 }, launchOptions: { executablePath } },
        },
    ],
});
