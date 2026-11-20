import { defineConfig, devices } from '@playwright/test';

/**
 * Browser happy-path tests. They need the app, the queue worker and Mailpit running:
 *   docker compose up -d && php artisan serve & php artisan queue:work &
 * then: npx playwright test
 */
export default defineConfig({
    testDir: 'tests/Browser',
    timeout: 60_000,
    fullyParallel: false,
    retries: 0,
    reporter: 'list',
    use: {
        baseURL: process.env.APP_URL ?? 'http://127.0.0.1:8000',
        trace: 'retain-on-failure',
    },
    projects: [
        {
            name: 'mobile',
            use: { ...devices['Pixel 7'], viewport: { width: 375, height: 812 }, browserName: 'chromium' },
        },
    ],
});
