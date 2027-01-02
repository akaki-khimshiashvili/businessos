import type { Page } from '@playwright/test';
import { db, expect, gotoLive, seed, step, test } from './support/fixtures';

const LIVE = { timeout: 6_000 };

/** The bell and the page listen on two channels: both must be there before anything happens. */
const openLive = async (page: Page, url: string): Promise<void> => {
    await gotoLive(page, url);
    await page.waitForTimeout(1_000);
};

const openBell = (page: Page): Promise<void> => page.locator('button:has(svg.lucide-bell):visible').first().click();
const lines = (page: Page) => page.getByRole('dialog').locator('a[href*="/notifications/"]');

test('an order from Shopify shows up on the open Orders page with an alert, and several are one line in the bell', async ({ openAs }, info) => {
    const page = await openAs(seed().shop.owner.email);
    await openLive(page, '/orders');

    db.shopifyOrder('shop', '#E2E-1', 'Alert Buyer One');
    await expect(page.locator('main').getByText('Alert Buyer One').first()).toBeVisible(LIVE);
    await expect(page.getByRole('status').filter({ hasText: '#E2E-1' })).toBeVisible();
    await step(page, info, 'order arrived');

    db.shopifyOrder('shop', '#E2E-2', 'Alert Buyer Two');
    await expect(page.locator('main').getByText('Alert Buyer Two').first()).toBeVisible(LIVE);

    await openBell(page);
    const orders = lines(page).filter({ hasText: '#E2E-2' });
    await expect(orders).toHaveCount(1);
    await expect(orders).toContainText('#E2E-1');
    await step(page, info, 'orders in the bell');
});

test('an order from Shopify shows up on the open home page', async ({ openAs }) => {
    const page = await openAs(seed().shop.owner.email);
    await openLive(page, '/');

    db.shopifyOrder('shop', '#E2E-3', 'Home Buyer');
    await expect(page.locator('main').getByText('Home Buyer').first()).toBeVisible(LIVE);
});

test('comments under one post are one line that opens the post', async ({ openAs }, info) => {
    const post = db.createPost('shop', 'Alert post about a dress');
    const page = await openAs(seed().shop.owner.email);
    await openLive(page, '/orders');

    db.comment('shop', post, 'comment.ana', 'Is it in stock?');
    await expect(page.getByRole('status').filter({ hasText: 'comment.ana' })).toBeVisible(LIVE);
    db.comment('shop', post, 'comment.gio', 'Lovely');
    db.comment('shop', post, 'comment.nino', 'Very nice');
    await expect(page.getByRole('status').filter({ hasText: 'comment.nino' })).toBeVisible(LIVE);
    // The newer one took the earlier ones' place on screen.
    await expect(page.getByRole('status').filter({ hasText: 'comment.' })).toHaveCount(1);

    await openBell(page);
    const comments = lines(page).filter({ hasText: 'comment.nino' });
    await expect(comments).toHaveCount(1);
    await expect(comments).toContainText('3 ');
    await step(page, info, 'comments in the bell');

    await comments.click();
    await expect(page).toHaveURL(/\/posts\?account=\d+&post=/);
    await expect(page.getByRole('dialog').getByText('Alert post about a dress').first()).toBeVisible();
    await step(page, info, 'post opened from the bell');
});
