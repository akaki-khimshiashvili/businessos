import http from 'node:http';
import type { AddressInfo } from 'node:net';
import type { Page } from '@playwright/test';
import { serveBuildFromDisk } from './support/assets';
import { type BusinessKey, DESKTOP, expect, PHONE, seed, step, test } from './support/fixtures';
import { runPhp } from './support/php';

const NOTICE = 'ვიზიტის შემდეგ კლინიკა თქვენს ისტორიაში ინახავს სერვისს, თარიღსა და ექიმს. მათი წაშლა კლინიკას ნებისმიერ დროს შეგიძლიათ სთხოვოთ.';
const open = (business: BusinessKey) => runPhp<{ slug: string; html: string }>('booking.php', 'open', JSON.stringify({ shopId: seed()[business].shopId }));

/** From the service list of the app's booking page to the "Your details" form. */
async function toDetails(page: Page, slug: string): Promise<void> {
    await page.goto(`/book/${slug}?lang=ka`);
    await page.getByRole('region', { name: 'სერვისები' }).locator('li button[aria-expanded]').first().click();
    await page.getByRole('button', { name: /^\d{1,2}:\d{2}/ }).first().click();
    await page.getByRole('button', { name: 'გაგრძელება' }).click();
    await expect(page.locator('form input[type=tel]')).toBeVisible();
}

for (const [device, viewport] of [['phone', PHONE], ['computer', DESKTOP]] as const) {
    test(`a clinic's booking page says what stays in the history (${device})`, async ({ browser }, testInfo) => {
        const { slug } = open('clinic');
        const context = await browser.newContext({ viewport });
        await serveBuildFromDisk(context);
        const page = await context.newPage();
        await toDetails(page, slug);
        await page.getByText(NOTICE).scrollIntoViewIfNeeded();
        await expect(page.getByText(NOTICE)).toBeInViewport();
        await step(page, testInfo, `booking page ${device}`);
        await context.close();
    });

    test(`a clinic's own website says it in its booking form (${device})`, async ({ browser }, testInfo) => {
        const { html } = open('clinic');
        const context = await browser.newContext({ viewport });
        const page = await context.newPage();
        // Another address than the app's, like the real website; a real local server, as browsers stop a made-up one from calling this computer.
        const site = http.createServer((_, response) => response.setHeader('Content-Type', 'text/html; charset=utf-8').end(html));
        await new Promise<void>((ready) => site.listen(0, '127.0.0.1', ready));
        await page.goto(`http://127.0.0.1:${(site.address() as AddressInfo).port}/`);
        await page.locator('a[data-book]:visible').first().click();
        await page.locator('[data-act=svc]').first().click();
        // A service with one doctor goes straight to the times.
        const [doctor, time] = [page.locator('[data-act=doc]').first(), page.locator('[data-act=slot]').first()];
        await expect(doctor.or(time).first()).toBeVisible();
        if (await doctor.isVisible()) {
            await doctor.click();
        }
        await time.click();
        await page.getByText(NOTICE).scrollIntoViewIfNeeded();
        await expect(page.getByText(NOTICE)).toBeInViewport();
        await step(page, testInfo, `clinic website ${device}`);
        await context.close();
        site.close();
    });
}

test('a business that is not a clinic keeps no history and says nothing about it', async ({ browser }, testInfo) => {
    const { slug } = open('appointments');
    const context = await browser.newContext({ viewport: PHONE });
    await serveBuildFromDisk(context);
    const page = await context.newPage();
    await toDetails(page, slug);
    await expect(page.getByText(NOTICE)).toHaveCount(0);
    await step(page, testInfo, 'appointments booking page');
    await context.close();
});
