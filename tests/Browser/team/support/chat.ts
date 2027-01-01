import type { Locator, Page } from '@playwright/test';
import { gotoLive } from './fixtures';

/** The parts of an open chat, by the words the team sees (Georgian). */
export const chat = {
    open: (page: Page, id: number): Promise<void> => gotoLive(page, `/inbox/${id}`),
    thread: (page: Page): Locator => page.locator('section').filter({ has: page.locator('#chat-reply') }),
    /** The bar on top of the thread that says who is answering. */
    bar: (page: Page): Locator => chat.thread(page).getByRole('status').first(),
    box: (page: Page): Locator => page.locator('#chat-reply'),
    take: (page: Page): Locator => page.getByRole('button', { name: 'მე ვუპასუხებ', exact: true }),
    takeInstead: (page: Page): Locator => chat.thread(page).getByRole('button', { name: 'მე ვუპასუხებ მის ნაცვლად', exact: true }),
    release: (page: Page): Locator => page.getByRole('button', { name: 'კოლეგას დავუთმობ', exact: true }),
    send: (page: Page): Locator => page.getByRole('button', { name: 'გაგზავნა (დემო)', exact: true }),
    finish: (page: Page): Locator => page.getByRole('button', { name: 'დასრულდა', exact: true }),
    refused: (page: Page): Locator => chat.thread(page).getByRole('alert'),
    youAnswer: 'ამ ჩატს თქვენ პასუხობთ',
    answeredBy: (name: string): string => `ამ ჩატს პასუხობს ${name}`,
    nobody: /ამ ჩატს ჯერ არავინ პასუხობს|ოპერატორის საჭიროება/,
};
