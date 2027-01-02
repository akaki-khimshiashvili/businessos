import type { Page } from '@playwright/test';
import { chat } from './support/chat';
import { db, expect, gotoLive, seed, test } from './support/fixtures';

/** "Live": well under the 15 s fallback poll of an open chat. */
const LIVE = { timeout: 5_000 };
const shop = () => seed().shop;

const row = (page: Page, id: number) => page.locator(`a[href$="/inbox/${id}"]`).first();

/** What the browser reports when the person looks at another tab. */
const setHidden = (page: Page, hidden: boolean): Promise<void> =>
    page.evaluate((value) => {
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => value });
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (value ? 'hidden' : 'visible') });
        document.dispatchEvent(new Event('visibilitychange'));
    }, hidden);

test('an open chat shows the buyer’s message and the AI’s answer as they are written', async ({ openAs }) => {
    const id = db.createChat('shop', { withItem: true });
    const page = await openAs(shop().owner.email);
    await chat.open(page, id);

    db.assistantWrites(id, 'AI answer one');
    await expect(chat.thread(page)).toContainText('AI answer one', LIVE);
    db.buyerWrites(id, 'Buyer asks again');
    await expect(chat.thread(page)).toContainText('Buyer asks again', LIVE);
    db.assistantWrites(id, 'AI answer two');
    await expect(chat.thread(page)).toContainText('AI answer two', LIVE);
});

test('a chat reached by clicking through the app is live too', async ({ openAs }) => {
    const id = db.createChat('shop', { withItem: true });
    const page = await openAs(shop().owner.email);
    await page.goto('/orders');
    await page.locator('a[href$="/inbox"]').first().click();
    await row(page, id).click();
    await expect(chat.box(page)).toBeVisible();
    await page.waitForTimeout(1_000);

    db.assistantWrites(id, 'AI answer after clicking');
    await expect(chat.thread(page)).toContainText('AI answer after clicking', LIVE);
});

test('an answer written while the pointer rests on the chat in the list is there when it opens', async ({ openAs }) => {
    const id = db.createChat('shop', { withItem: true });
    const page = await openAs(shop().owner.email);
    await gotoLive(page, '/inbox');

    const prefetched = page.waitForResponse((response) => response.url().endsWith(`/inbox/${id}`));
    await row(page, id).hover();
    await prefetched;
    db.assistantWrites(id, 'AI answer before opening');
    await page.waitForTimeout(1_500);
    await row(page, id).click();
    await expect(chat.thread(page)).toContainText('AI answer before opening', LIVE);
});

test('a chat opened from a page that does not follow chats starts up to date', async ({ openAs }) => {
    const id = db.createChat('shop', { withItem: true });
    const page = await openAs(shop().owner.email);
    await page.goto('/');

    const prefetched = page.waitForResponse((response) => response.url().endsWith(`/inbox/${id}`));
    await row(page, id).hover();
    await prefetched;
    db.assistantWrites(id, 'AI answer meanwhile');
    await row(page, id).click();
    await expect(chat.thread(page)).toContainText('AI answer meanwhile', LIVE);
});

test('a chat keeps up while another tab is in front', async ({ openAs }) => {
    const id = db.createChat('shop', { withItem: true });
    const page = await openAs(shop().owner.email);
    await chat.open(page, id);
    await setHidden(page, true);

    db.assistantWrites(id, 'AI answer in the background');
    await expect(chat.thread(page)).toContainText('AI answer in the background', LIVE);
});
