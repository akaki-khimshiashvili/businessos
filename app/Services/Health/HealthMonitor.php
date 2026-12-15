<?php

namespace App\Services\Health;

use App\Enums\Billing\SubscriptionStatus;
use App\Models\ErrorEvent;
use App\Models\Subscription;
use App\Services\Billing\FlittClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks the parts the app depends on (database, cache, queue worker, scheduler, realtime server, disk, payments,
 * outside services) and sums up web traffic, for the admin health page.
 *
 * Each check is {key, label, status: ok|warn|fail|info, detail, hint}: "hint" says what to do when it is not ok.
 */
class HealthMonitor
{
    public const SCHEDULER_HEARTBEAT = 'health:scheduler';

    public const QUEUE_HEARTBEAT = 'health:queue';

    public function __construct(private FlittClient $flitt) {}

    /**
     * @return list<array{key: string, label: string, status: string, detail: string, hint: string|null}>
     */
    public function checks(): array
    {
        return [
            $this->database(),
            $this->cache(),
            $this->queue(),
            $this->scheduler(),
            $this->realtime(),
            $this->disk(),
            $this->errors(),
            $this->payments(),
            $this->renewals(),
            $this->configuration(),
            $this->service('ai', 'AI assistant (Claude)', config('services.anthropic.api_key'), 'ANTHROPIC_API_KEY is empty: chats get rule-based replies.'),
            $this->service('meta', 'Instagram / Messenger', config('services.meta.app_secret'), 'META_APP_ID / META_APP_SECRET are empty: chats cannot be imported automatically.'),
        ];
    }

    /**
     * Web traffic per hour for the last $hours hours, oldest first, plus totals.
     *
     * @return array{series: list<array{hour: string, requests: int, errors: int, slow: int, avgMs: int, maxMs: int}>, totals: array{requests: int, errors: int, clientErrors: int, slow: int, avgMs: int, maxMs: int, errorRate: float}}
     */
    public function traffic(int $hours = 24): array
    {
        $from = now()->subHours($hours - 1)->startOfHour();

        $rows = DB::table('request_metrics')
            ->where('bucket', '>=', $from)
            ->selectRaw("date_trunc('hour', bucket) as hour, sum(requests) as requests, sum(server_errors) as errors, sum(client_errors) as client_errors, sum(slow) as slow, sum(total_ms) as total_ms, max(max_ms) as max_ms")
            ->groupBy('hour')
            ->get()
            ->keyBy(fn (object $row): string => Carbon::parse($row->hour)->format('Y-m-d H'));

        $series = [];

        for ($hour = $from->copy(); $hour->lessThanOrEqualTo(now()); $hour->addHour()) {
            $row = $rows->get($hour->format('Y-m-d H'));
            $requests = (int) ($row->requests ?? 0);

            $series[] = [
                'hour' => $hour->format('H:00'),
                'requests' => $requests,
                'errors' => (int) ($row->errors ?? 0),
                'slow' => (int) ($row->slow ?? 0),
                'avgMs' => $requests > 0 ? (int) round((int) $row->total_ms / $requests) : 0,
                'maxMs' => (int) ($row->max_ms ?? 0),
            ];
        }

        $requests = (int) $rows->sum('requests');
        $errors = (int) $rows->sum('errors');

        return [
            'series' => $series,
            'totals' => [
                'requests' => $requests,
                'errors' => $errors,
                'clientErrors' => (int) $rows->sum('client_errors'),
                'slow' => (int) $rows->sum('slow'),
                'avgMs' => $requests > 0 ? (int) round((int) $rows->sum('total_ms') / $requests) : 0,
                'maxMs' => (int) $rows->max('max_ms'),
                'errorRate' => $requests > 0 ? round($errors / $requests * 100, 2) : 0.0,
            ],
        ];
    }

    /**
     * The worst status among the checks: what the overview shows at a glance.
     *
     * @param  list<array{status: string}>  $checks
     */
    public static function overall(array $checks): string
    {
        $statuses = array_column($checks, 'status');

        return in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'warn' : 'ok');
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function database(): array
    {
        try {
            $started = microtime(true);
            DB::select('select 1');
            $ms = (int) round((microtime(true) - $started) * 1000);

            return $this->check('database', 'Database', $ms > 200 ? 'warn' : 'ok', "Answered in {$ms} ms", $ms > 200 ? 'The database is slow to answer: check the server load.' : null);
        } catch (Throwable $exception) {
            return $this->check('database', 'Database', 'fail', Str::limit($exception->getMessage(), 160), 'The app cannot reach the database: check that it runs and the DB_* settings.');
        }
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function cache(): array
    {
        try {
            $value = Str::random(8);
            Cache::put('health:probe', $value, 60);
            $ok = Cache::get('health:probe') === $value;

            return $this->check('cache', 'Cache', $ok ? 'ok' : 'fail', 'Store: '.config('cache.default'), $ok ? null : 'The cache does not keep values: check CACHE_STORE.');
        } catch (Throwable $exception) {
            return $this->check('cache', 'Cache', 'fail', Str::limit($exception->getMessage(), 160), 'The cache store cannot be reached.');
        }
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function queue(): array
    {
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count() : 0;
        $pending = config('queue.default') === 'database' ? DB::table('jobs')->count() : null;
        $oldest = config('queue.default') === 'database' ? DB::table('jobs')->min('created_at') : null;
        $waitingMinutes = $oldest !== null ? (int) floor((now()->getTimestamp() - (int) $oldest) / 60) : 0;
        $beat = $this->age(self::QUEUE_HEARTBEAT);

        $parts = [
            $beat === null ? 'No worker seen yet' : 'Worker seen '.$this->ago($beat),
            $pending !== null ? "{$pending} waiting" : null,
            "{$failed} failed in 24 h",
        ];

        [$status, $hint] = match (true) {
            config('queue.default') === 'sync' => ['ok', null],
            $beat === null || $beat > 15 * 60 || $waitingMinutes > 10 => ['fail', 'No queue worker is running: start `php artisan queue:work` (AI replies, imports and notifications wait for it).'],
            $failed > 0 => ['warn', 'Some jobs failed: see `php artisan queue:failed`, fix the cause, then `php artisan queue:retry all`.'],
            default => ['ok', null],
        };

        return $this->check('queue', 'Queue worker', $status, implode(' · ', array_filter($parts)), $hint);
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function scheduler(): array
    {
        $beat = $this->age(self::SCHEDULER_HEARTBEAT);
        $ok = $beat !== null && $beat <= 5 * 60;

        return $this->check('scheduler', 'Scheduler', $ok ? 'ok' : 'fail', $beat === null ? 'Never ran' : 'Last ran '.$this->ago($beat),
            $ok ? null : 'The scheduler is not running: add the `php artisan schedule:run` cron (or `schedule:work`). Renewals and reminders depend on it.');
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function realtime(): array
    {
        if (config('broadcasting.default') !== 'reverb') {
            return $this->check('realtime', 'Realtime (Reverb)', 'info', 'Broadcasting is '.config('broadcasting.default'), null);
        }

        $port = (int) config('reverb.servers.reverb.port');
        // Where Reverb runs: this machine, or its own container ("reverb") when the app runs in Docker.
        $connection = @fsockopen((string) config('businessos.health.reverb_host'), $port, $errorCode, $errorMessage, 1.0);

        if ($connection === false) {
            return $this->check('realtime', 'Realtime (Reverb)', 'fail', "Nothing listens on port {$port}", 'Start `php artisan reverb:start`: live notifications and chat updates are off.');
        }

        fclose($connection);

        return $this->check('realtime', 'Realtime (Reverb)', 'ok', "Listening on port {$port}", null);
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function disk(): array
    {
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        $writable = is_writable(storage_path('app'));

        if ($free === false || $total === false || $total <= 0) {
            return $this->check('disk', 'Disk', $writable ? 'info' : 'fail', 'Free space unknown', $writable ? null : 'storage/app is not writable.');
        }

        $freePercent = $free / $total * 100;
        $status = ! $writable || $freePercent < 5 ? 'fail' : ($freePercent < 15 ? 'warn' : 'ok');

        return $this->check('disk', 'Disk', $status, sprintf('%.1f GB free (%d%%)', $free / 1024 ** 3, $freePercent),
            $status === 'ok' ? null : ($writable ? 'Disk is filling up: clear old logs and uploads, or add space.' : 'storage/app is not writable.'));
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function errors(): array
    {
        $open = ErrorEvent::query()->whereNull('resolved_at')->where('last_seen_at', '>=', now()->subDay());
        $groups = (clone $open)->count();
        $occurrences = (int) (clone $open)->sum('occurrences');

        return $this->check('errors', 'App errors', $groups === 0 ? 'ok' : ($groups > 5 ? 'fail' : 'warn'),
            $groups === 0 ? 'No new errors in 24 h' : "{$groups} open error types in 24 h ({$occurrences} times)",
            $groups === 0 ? null : 'See the error list below; mark each resolved once fixed.');
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function payments(): array
    {
        if (! $this->flitt->isConfigured()) {
            return $this->check('payments', 'Payments (Flitt)', 'warn', 'Not configured', 'Set FLITT_MERCHANT_ID and FLITT_SECRET_KEY before shops can pay for a plan.');
        }

        if ($this->flitt->isTestMode()) {
            return $this->check('payments', 'Payments (Flitt)', app()->isProduction() ? 'fail' : 'info', 'Test merchant: no real money moves',
                app()->isProduction() ? 'A live server uses Flitt\'s test merchant: put the real merchant id and key in .env.' : null);
        }

        return $this->check('payments', 'Payments (Flitt)', 'ok', 'Live merchant '.config('services.flitt.merchant_id'), null);
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function renewals(): array
    {
        $pastDue = Subscription::query()->where('status', SubscriptionStatus::PastDue)->count();
        // Renewals run a day early: an active plan that reached its end without an attempt means the scheduler is not running.
        $overdue = Subscription::query()->where('status', SubscriptionStatus::Active)->where('current_period_ends_at', '<', now())->count();

        [$status, $hint] = match (true) {
            $overdue > 0 => ['fail', 'Paid periods ended without a renewal attempt (their AI is off): is the scheduler running `billing:renew`?'],
            $pastDue > 0 => ['warn', 'Cards were declined; they are retried daily, and the AI stops when the paid period ends. Consider contacting those shops.'],
            default => ['ok', null],
        };

        return $this->check('renewals', 'Renewals', $status, "{$pastDue} past due · {$overdue} not attempted", $hint);
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function configuration(): array
    {
        $problems = array_filter([
            app()->isProduction() && config('app.debug') ? 'APP_DEBUG is on in production (shows stack traces to visitors)' : null,
            ! str_starts_with((string) config('app.url'), 'https://') ? 'APP_URL is not https' : null,
            config('mail.default') === 'log' && app()->isProduction() ? 'Mail goes to the log, not to people' : null,
        ]);

        return $this->check('config', 'Configuration', $problems === [] ? 'ok' : 'warn',
            sprintf('%s · PHP %s · Laravel %s', app()->environment(), PHP_VERSION, app()->version()), $problems === [] ? null : implode('; ', $problems).'.');
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function service(string $key, string $label, mixed $credential, string $hint): array
    {
        $configured = is_string($credential) && $credential !== '';

        return $this->check($key, $label, $configured ? 'ok' : 'warn', $configured ? 'Configured' : 'Not configured', $configured ? null : $hint);
    }

    /**
     * Seconds since a heartbeat was recorded; null when never.
     */
    private function age(string $key): ?int
    {
        $at = Cache::get($key);

        // The Redis cache hands whole numbers back as strings.
        return is_numeric($at) ? max(0, now()->getTimestamp() - (int) $at) : null;
    }

    private function ago(int $seconds): string
    {
        return $seconds < 60 ? 'just now' : Carbon::now()->subSeconds($seconds)->diffForHumans();
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: string|null}
     */
    private function check(string $key, string $label, string $status, string $detail, ?string $hint): array
    {
        return compact('key', 'label', 'status', 'detail', 'hint');
    }
}
