import { expect, test, type APIRequestContext } from '@playwright/test';

const MAILPIT = process.env.MAILPIT_URL ?? 'http://127.0.0.1:8025';

/** Polls Mailpit for the newest email to `to` and returns the 6-digit code in it. */
async function codeFromMailpit(request: APIRequestContext, to: string): Promise<string> {
    for (let attempt = 0; attempt < 90; attempt++) {
        const search = await request.get(`${MAILPIT}/api/v1/search`, { params: { query: `to:${to}` } });
        const { messages } = (await search.json()) as { messages: { ID: string }[] };

        if (messages.length > 0) {
            const message = await (await request.get(`${MAILPIT}/api/v1/message/${messages[0].ID}`)).json();
            const match = String(message.Text).match(/\b(\d{6})\b/);

            if (match) {
                return match[1];
            }
        }

        await new Promise((resolve) => setTimeout(resolve, 500));
    }

    throw new Error(`No code email arrived for ${to}`);
}

test('a shop owner signs up, confirms the email code and lands in the app', async ({ page, request }) => {
    const email = `owner-${Date.now()}@example.com`;
    const phone = `5${String(Date.now()).slice(-8)}`;

    await page.goto('/register');
    await expect(page.locator('html')).toHaveAttribute('lang', 'ka');

    // Switch to English so the test reads naturally.
    await page.getByRole('radio', { name: 'Eng' }).click();
    await expect(page.getByRole('heading', { name: 'Create your shop' })).toBeVisible();

    await page.getByLabel('Shop name').fill('Nino Boutique');
    await page.getByLabel('Your name').fill('Nino Beridze');
    await page.getByLabel('Email').fill(email);
    await page.getByLabel('Mobile phone').fill(phone);
    await page.getByLabel('Password', { exact: true }).fill('Tbilisi-Shop-2026');
    await page.getByLabel('Repeat password').fill('Tbilisi-Shop-2026');
    await page.getByRole('button', { name: 'Create shop' }).click();

    await expect(page.getByRole('heading', { name: 'Confirm your email' })).toBeVisible();
    const code = await codeFromMailpit(request, email);
    await page.getByRole('textbox', { name: 'Code' }).fill(code);

    // Submits automatically on the 6th digit.
    await expect(page).toHaveURL(/\/orders$/);
    await expect(page.getByRole('heading', { name: 'Orders', level: 1 })).toBeVisible();
    await expect(page.getByRole('navigation', { name: 'Main' }).getByRole('link', { name: 'Money' })).toBeVisible();

    // Owner sees team management, and can log out.
    await page.getByRole('navigation', { name: 'Main' }).getByRole('link', { name: 'More' }).click();
    await expect(page.getByRole('link', { name: /Team/ })).toBeVisible();
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login$/);
});
