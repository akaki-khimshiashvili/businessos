import type { Page } from '@playwright/test';
import { db, expect, seed, test } from './support/fixtures';

const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
const photo = (name: string) => ({ name, mimeType: 'image/png', buffer: PIXEL });

const previews = (page: Page): Promise<string[]> => page.locator('img[src^="blob:"]').evaluateAll((images) => images.map((image) => (image as HTMLImageElement).src));

test('the chosen photos stay put while the post’s text is typed', async ({ openAs }) => {
    const page = await openAs(seed().shop.owner.email);
    await page.goto('/posts/new');
    await page.locator('input[type=file]').setInputFiles([photo('one.png'), photo('two.png')]);
    // Two in the grid, and the first again in the preview of the post.
    await expect.poll(async () => (await previews(page)).length).toBe(3);
    const before = await previews(page);

    await page.locator('textarea').first().pressSequentially('New dress');
    expect(await previews(page)).toEqual(before);

    // Taking the first one out keeps the second as it was.
    await page.locator('button:has(svg.lucide-x)').first().click();
    await expect.poll(async () => new Set(await previews(page)).size).toBe(1);
    expect(before).toContain((await previews(page))[0]);
});

test('a product’s photos stay put while its name is typed', async ({ openAs }) => {
    const page = await openAs(seed().shop.owner.email);
    await page.goto('/products/create');
    await page.locator('input[type=file]').first().setInputFiles(photo('main.png'));
    await page.locator('input[type=file][multiple]').setInputFiles([photo('side.png')]);
    await expect.poll(async () => (await previews(page)).length).toBe(2);
    const before = await previews(page);

    await page.locator('input[type=text], input:not([type])').first().pressSequentially('Dress');
    expect(await previews(page)).toEqual(before);
});

test('"See more" opens the post in its window and leaves the cards as they were', async ({ openAs }) => {
    const caption = Array.from({ length: 20 }, (_, line) => `Line ${line + 1} of a long post`).join('\n');
    db.createPost('shop', caption);
    const page = await openAs(seed().shop.owner.email);
    await page.goto('/posts');

    const card = page.locator('article').filter({ hasText: 'Line 1 of a long post' }).first();
    const more = card.getByRole('button', { name: 'მეტის ნახვა' });
    await expect(more).toBeVisible();
    const height = (await card.boundingBox())!.height;
    await more.click();

    await expect(page.getByRole('dialog')).toContainText('Line 20 of a long post');
    expect((await card.boundingBox())!.height).toBeCloseTo(height, 0);
});
