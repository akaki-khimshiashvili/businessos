import { expect, test as base, type Page, type Route, type TestInfo } from '@playwright/test';
import { serveBuildFromDisk } from './assets';
import { authFile } from './env';

export { expect };
export { db, seed, type Business, type BusinessKey, type Person } from './php';

export const DESKTOP = { width: 1366, height: 900 };
export const PHONE = { width: 390, height: 844 };

const subscriptions = new WeakMap<Page, number>();
const steps = new WeakMap<TestInfo, number>();

interface Fixtures {
    /** A window of its own, signed in as this person. Page errors and server errors fail the test. */
    openAs: (email: string, viewport?: { width: number; height: number }) => Promise<Page>;
}

export const test = base.extend<Fixtures>({
    openAs: async ({ browser }, use) => {
        const problems: string[] = [];
        const closers: (() => Promise<void>)[] = [];

        await use(async (email, viewport = DESKTOP) => {
            const context = await browser.newContext({ storageState: authFile(email), viewport });
            await serveBuildFromDisk(context);
            const page = await context.newPage();
            closers.push(() => context.close());

            page.on('pageerror', (error) => problems.push(`${email} page error: ${error.message}`));
            page.on('response', (response) => {
                if (response.status() >= 500) {
                    problems.push(`${email} ${response.status()} ${response.url()}`);
                }
            });
            page.on('websocket', (socket) =>
                socket.on('framereceived', ({ payload }) => {
                    if (String(payload).includes('subscription_succeeded')) {
                        subscriptions.set(page, (subscriptions.get(page) ?? 0) + 1);
                    }
                }),
            );

            return page;
        });

        for (const close of closers) {
            await close();
        }

        expect(problems, 'page errors and server errors').toEqual([]);
    },
});

/** A screenshot in the report under a plain name; also fails when the page scrolls sideways. */
export async function step(page: Page, testInfo: TestInfo, name: string): Promise<void> {
    const number = (steps.get(testInfo) ?? 0) + 1;
    steps.set(testInfo, number);
    await testInfo.attach(`${String(number).padStart(2, '0')} ${name}`, { body: await page.screenshot({ fullPage: true, animations: 'disabled' }), contentType: 'image/png' });
    expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `horizontal overflow: ${name}`).toBeLessThanOrEqual(0);
}

/** Opens a page and waits until it listens for live changes, so a change made right after is not missed. */
export async function gotoLive(page: Page, url: string): Promise<void> {
    const before = subscriptions.get(page) ?? 0;
    await page.goto(url);
    await expect.poll(() => subscriptions.get(page) ?? 0, { message: 'the page subscribed to live changes' }).toBeGreaterThan(before);
}

/** Keeps matching requests waiting, so that several people's actions can be let through at the same moment. */
export async function holdRequests(page: Page, url: RegExp): Promise<{ count: () => number; release: () => Promise<void> }> {
    const held: Route[] = [];
    const handler = (route: Route): void => void held.push(route);
    await page.route(url, handler);

    return {
        count: () => held.length,
        release: async () => {
            const waiting = held.splice(0);
            const continued = waiting.map((route) => route.continue());
            await page.unroute(url, handler);
            await Promise.all(continued);
        },
    };
}
