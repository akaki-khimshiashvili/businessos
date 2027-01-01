import type { BrowserContext } from '@playwright/test';
import path from 'node:path';
import { ROOT } from './env';

/**
 * Hands the built front end to the browser straight from disk. The PHP server answers one request at a time, so serving
 * scripts and fonts to every new window through it makes each page take seconds.
 */
export async function serveBuildFromDisk(context: BrowserContext): Promise<void> {
    await context.route(/\/build\/assets\//, (route) => route.fulfill({ path: path.join(ROOT, 'public', new URL(route.request().url()).pathname) }));
}
