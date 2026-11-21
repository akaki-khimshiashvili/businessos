# BusinessOS

Order manager for small Georgian shops that sell on Instagram, Facebook, WhatsApp and Viber.
Mobile-first installable web app (PWA). Georgian by default, English available. Light and dark mode.

**Status:** Milestones 1 (foundation and custom auth) and 2 (products, Excel/CSV import, customers) are done. The Money screen (profit, revenue chart, cash on delivery, turnover limit) and Expenses (one-off and recurring costs with next payment dates) are built ahead of milestone 6. Order screens come in milestones 3–4; the demo shop already has seeded orders.

## Stack

- PHP 8.3+ (developed on 8.5), Laravel 13
- PostgreSQL 17, Redis 7 (production queues/cache), Mailpit (dev email)
- Inertia.js v3 + React 19 + TypeScript + Tailwind CSS 4
- Pest 4, Larastan (level 6), Laravel Pint, Playwright (browser test)

## Requirements

- Docker Desktop (runs Postgres, Redis and Mailpit, or the whole stack)
- For running PHP on the host: PHP 8.3+ with `pdo_pgsql`, `intl`, `zip`, `sodium`, `curl`; Composer 2; Node 22

## Setup

### Option A: everything in Docker (one command)

```bash
cp .env.example .env
docker compose --profile app build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose --profile app up -d          # app migrates on start
docker compose exec app php artisan db:seed
```

App: http://localhost:8000 · Mailpit (all outgoing email): http://localhost:8025

### Option B: services in Docker, PHP and Node on the host (faster on Windows)

```bash
cp .env.example .env
docker compose up -d                 # postgres (port 5433), redis, mailpit
composer install
npm install
php artisan key:generate
php artisan migrate --seed
composer run dev                      # server, queue worker, logs and Vite together
```

Postgres is published on **5433**, not 5432, so it does not clash with a locally installed Postgres.

### Demo accounts (from the seeder)

The seeder also fills the demo shop with 20 products (sizes, colors, stock), 50 customers (a few often refuse deliveries), about 6 months of orders, and expenses with 8 recurring costs.

| Role  | Email          | Password        |
|-------|----------------|-----------------|
| Owner | owner@demo.ge  | Demo-Shop-2026  |
| Staff | staff@demo.ge  | Demo-Staff-2026 |

Logging in from a new device asks for a 6-digit code sent by email. Open Mailpit to read it.

## Environment keys

| Key | Purpose |
|-----|---------|
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` | `ka` default UI language, `en` fallback |
| `APP_TIMEZONE` | `Asia/Tbilisi` |
| `HASH_DRIVER` | `argon2id` for password hashing |
| `DB_*` | PostgreSQL connection |
| `SESSION_DRIVER=database` | Required for "sign out of all devices" |
| `SESSION_SECURE_COOKIE` | Set `true` in production (HTTPS) |
| `QUEUE_CONNECTION` | `database` locally, `redis` in production |
| `MAIL_*` | SMTP. Mailpit in dev, real provider in production |
| `AUTH_LOGIN_CODE` | `true`: ask for an emailed code on devices that are not trusted yet |
| `AUTH_TRUSTED_DEVICE_DAYS` | How long a device skips the code (default 30) |
| `FILESYSTEM_DISK`, `AWS_*` | Private file storage (local in dev, S3-compatible in production) |
| `GEMINI_API_KEY`, `GEMINI_MODEL` | AI order extraction (milestone 3) |

## Running

- **Queue worker:** `php artisan queue:work` (emails and product imports are queued; codes won't arrive and imports won't finish without it)
- **Scheduler:** `php artisan schedule:work` locally, or cron `* * * * * php artisan schedule:run` in production

## Tests and checks

```bash
vendor/bin/pest                 # feature + unit tests (uses the businessos_testing database)
vendor/bin/phpstan analyse      # Larastan level 6
vendor/bin/pint                 # code style
npm run typecheck               # TypeScript
npx playwright test             # browser happy path; needs the app, queue worker and Mailpit running
```

## How auth works

- **Register** creates the owner, the shop and the owner membership in one transaction, then confirms the email with a 6-digit code.
- **Log in** with email or phone (any common Georgian format) plus password. On a device that isn't trusted yet, a 6-digit code is emailed. No SMS is used anywhere in auth.
- **Codes** are stored as HMAC hashes. They expire after 5 minutes and die after 5 wrong tries. Resending has a 60 s cooldown, with at most 5 codes per hour.
- **Lockout** after 10 wrong passwords (15 min). Rate limits apply per identifier+IP and per IP.
- **Password reset** uses a one-time link (token hashed in the DB, 60 min). A reset signs out every session and trusted device.
- **Staff invites** go by email (the link is mailed) or by phone (the owner shares the link on WhatsApp or Viber).
- **Audit:** every login, failure, lockout, code, reset and invite is written to `auth_events`.

## Multi-tenancy

Every shop-owned model uses `App\Models\Concerns\BelongsToShop`:

- Queries are limited to the current shop. They **throw** if no shop is set; they never fall back to unscoped.
- New rows get the current shop id. Writing into another shop is refused.
- The current shop comes from the session, validated against the user's memberships. It is resolved before route-model binding.
- Owner-only areas (money, team, shop settings) are enforced by policies, and the UI also hides them.
