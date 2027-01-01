import { chromium, type Browser } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { serveBuildFromDisk } from './assets';
import { APP_PORT, authFile, BASE_URL, DATABASE, DB_CONTAINER, MAILPIT, PASSWORD, phpEnv, REVERB_PORT, ROOT, SEED_FILE, STATE_DIR, STORAGE_DIR } from './env';
import { runPhp, type Business } from './php';

function psql(...statements: string[]): void {
    const commands = statements.map((statement) => `-c '${statement}'`).join(' ');
    execFileSync('docker', ['exec', DB_CONTAINER, 'sh', '-c', `psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres ${commands}`], { stdio: 'pipe' });
}

const dropDatabase = (): void => psql(`DROP DATABASE IF EXISTS ${DATABASE} WITH (FORCE)`);

function listening(port: number): Promise<boolean> {
    return new Promise((resolve) => {
        const socket = net.connect({ port, host: '127.0.0.1' });
        socket.once('connect', () => (socket.destroy(), resolve(true)));
        socket.once('error', () => resolve(false));
    });
}

async function waitForPort(port: number, up: boolean): Promise<void> {
    for (let attempt = 0; attempt < 150; attempt++) {
        if ((await listening(port)) === up) {
            return;
        }

        await new Promise((resolve) => setTimeout(resolve, 100));
    }

    throw new Error(`Port ${port} did not ${up ? 'open' : 'close'}; see ${STATE_DIR}`);
}

function startPhp(name: string, args: string[]): ChildProcess {
    const log = fs.openSync(path.join(STATE_DIR, `${name}.log`), 'w');

    return spawn('php', ['artisan', ...args], { cwd: ROOT, env: phpEnv(), stdio: ['ignore', log, log], detached: process.platform !== 'win32' });
}

/** Kills the process we started and every child of it (artisan serve runs the real server as a child). */
function kill(child: ChildProcess): void {
    if (child.pid === undefined || child.exitCode !== null) {
        return;
    }

    try {
        if (process.platform === 'win32') {
            execFileSync('taskkill', ['/PID', String(child.pid), '/T', '/F'], { stdio: 'pipe' });
        } else {
            process.kill(-child.pid, 'SIGKILL');
        }
    } catch {
        // Already gone.
    }
}

async function latestMail(email: string): Promise<{ ID: string } | undefined> {
    const response = await fetch(`${MAILPIT}/api/v1/search?query=${encodeURIComponent(`to:${email}`)}&limit=1`);

    return ((await response.json()) as { messages: { ID: string }[] }).messages[0];
}

/** Password, then the emailed code; the session is kept for the tests. */
async function logIn(browser: Browser, email: string): Promise<void> {
    const context = await browser.newContext({ baseURL: BASE_URL, locale: 'ka-GE' });
    await serveBuildFromDisk(context);
    const page = await context.newPage();
    const old = (await latestMail(email))?.ID;

    await page.goto('/login');
    await page.fill('input[name=identifier]', email);
    await page.fill('input[name=password]', PASSWORD);
    await page.click('button[type=submit]');
    await page.waitForURL(/code/, { timeout: 30_000 });

    let mail = await latestMail(email);

    for (let attempt = 0; attempt < 60 && (mail === undefined || mail.ID === old); attempt++) {
        await page.waitForTimeout(250);
        mail = await latestMail(email);
    }

    if (mail === undefined || mail.ID === old) {
        throw new Error(`No code email for ${email}`);
    }

    const message = (await (await fetch(`${MAILPIT}/api/v1/message/${mail.ID}`)).json()) as { Subject: string; Text: string };
    const code = `${message.Subject} ${message.Text}`.match(/\b\d{6}\b/)?.[0] ?? '';
    await page.locator('input').first().click();
    await page.keyboard.type(code);
    await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 30_000 });
    await context.storageState({ path: authFile(email) });
    await context.close();
}

export default async function globalSetup(): Promise<() => Promise<void>> {
    if (fs.existsSync(path.join(ROOT, 'bootstrap', 'cache', 'config.php'))) {
        throw new Error('The configuration is cached, so the test database would be ignored. Run "php artisan config:clear" first.');
    }

    if ((await listening(APP_PORT)) || (await listening(REVERB_PORT))) {
        throw new Error(`Port ${APP_PORT} or ${REVERB_PORT} is already in use.`);
    }

    fs.rmSync(STATE_DIR, { recursive: true, force: true });

    for (const directory of ['framework/views', 'framework/cache/data', 'framework/sessions', 'logs', 'app/public', 'app/private']) {
        fs.mkdirSync(path.join(STORAGE_DIR, directory), { recursive: true });
    }

    const processes: ChildProcess[] = [];
    const killAll = (): void => processes.forEach(kill);
    process.once('exit', killAll);

    const teardown = async (): Promise<void> => {
        killAll();
        await waitForPort(APP_PORT, false);
        await waitForPort(REVERB_PORT, false);
        dropDatabase();
    };

    try {
        dropDatabase();
        psql(`CREATE DATABASE ${DATABASE}`);
        execFileSync('php', ['artisan', 'migrate', '--force', '--no-interaction'], { cwd: ROOT, env: phpEnv(), stdio: 'pipe' });
        // The live server first: the demo data broadcasts while it is made.
        processes.push(startPhp('reverb', ['reverb:start', `--port=${REVERB_PORT}`]));
        await waitForPort(REVERB_PORT, true);
        const seeded = runPhp<Record<string, Business>>('seed.php', PASSWORD);
        fs.writeFileSync(SEED_FILE, JSON.stringify(seeded, null, 2));

        processes.push(startPhp('server', ['serve', '--no-reload', `--port=${APP_PORT}`]));
        await waitForPort(APP_PORT, true);

        // These accounts exist only in the throwaway database: logging in proves the server really uses it.
        const browser = await chromium.launch();

        try {
            const people = Object.values(seeded).flatMap((business) => [business.owner, business.staff, business.staff2, business.doctor]);
            // One after another: the PHP server answers one request at a time.
            for (const person of people) {
                if (person !== undefined) {
                    await logIn(browser, person.email);
                }
            }
        } finally {
            await browser.close();
        }
    } catch (error) {
        await teardown();
        throw error;
    }

    return teardown;
}
