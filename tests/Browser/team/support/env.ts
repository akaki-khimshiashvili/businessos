import path from 'node:path';

/** Run from the project root (npm run test:browser). */
export const ROOT = process.cwd();
export const DATABASE = 'businessos_e2e';
export const DB_CONTAINER = 'businessos-pgsql-1';
export const APP_PORT = 8011;
export const REVERB_PORT = 8082;
export const BASE_URL = `http://team.localhost:${APP_PORT}`;
export const MAILPIT = process.env.MAILPIT_URL ?? 'http://127.0.0.1:8025';
export const PASSWORD = 'E2e-2027!pass';

export const STATE_DIR = path.join(ROOT, 'test-results', 'team-state');
export const STORAGE_DIR = path.join(STATE_DIR, 'storage');
export const SEED_FILE = path.join(STATE_DIR, 'seed.json');
export const authFile = (email: string): string => path.join(STATE_DIR, `${email}.json`);

/**
 * The environment every PHP process of these tests gets. Real environment variables win over .env, so nothing here can
 * reach the development database, Meta, the AI or SMS.
 */
export function phpEnv(): NodeJS.ProcessEnv {
    return {
        ...process.env,
        APP_ENV: 'local',
        APP_URL: BASE_URL,
        APP_DEBUG: 'false',
        DB_CONNECTION: 'pgsql',
        DB_DATABASE: DATABASE,
        DB_URL: '',
        QUEUE_CONNECTION: 'sync',
        CACHE_STORE: 'database',
        SESSION_DRIVER: 'database',
        BROADCAST_CONNECTION: 'reverb',
        REVERB_HOST: 'localhost',
        REVERB_PORT: String(REVERB_PORT),
        REVERB_SCHEME: 'http',
        REVERB_SERVER_PORT: String(REVERB_PORT),
        REVERB_ALLOWED_ORIGINS: 'team.localhost',
        SMS_ENABLED: 'false',
        ANTHROPIC_API_KEY: '',
        // A closed local port: whatever still tries to call the AI (even without a key) never leaves this computer.
        ANTHROPIC_BASE_URL: 'http://127.0.0.1:9',
        MAIL_MAILER: 'smtp',
        MAIL_HOST: '127.0.0.1',
        MAIL_PORT: '1025',
        LOG_CHANNEL: 'stderr',
        LARAVEL_STORAGE_PATH: STORAGE_DIR,
    };
}
