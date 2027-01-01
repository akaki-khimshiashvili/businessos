import { defineConfig } from '@playwright/test';
import { BASE_URL, REVERB_PORT } from './tests/Browser/team/support/env';

/**
 * Visual team-work tests against a throwaway database (businessos_e2e), their own app server and their own live server.
 * Needs Docker (Postgres, Mailpit) and a built front end (public/build):
 *   npm run test:browser
 */
export default defineConfig({
    testDir: 'tests/Browser/team',
    testMatch: '**/*.team.ts',
    outputDir: 'test-results/team',
    globalSetup: './tests/Browser/team/support/global-setup.ts',
    timeout: 60_000,
    expect: { timeout: 10_000 },
    // One PHP server thread, one database: one test at a time.
    workers: 1,
    fullyParallel: false,
    retries: 0,
    reporter: [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
    use: {
        baseURL: BASE_URL,
        locale: 'ka-GE',
        timezoneId: 'Asia/Tbilisi',
        colorScheme: 'light',
        actionTimeout: 10_000,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        // The built front end connects to the live server on localhost:8080; ours listens elsewhere.
        launchOptions: { args: [`--host-resolver-rules=MAP localhost:8080 127.0.0.1:${REVERB_PORT}`] },
    },
});
