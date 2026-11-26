<?php

namespace App\Services\Health;

use App\Mail\OpsAlertMail;
use App\Models\OpsAlert;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the operators when something goes wrong, so they can fix it: an email to every admin (plus ALERT_EMAILS) and,
 * when configured, a Telegram message. Every alert is also a log line and a row in the console's Alerts list.
 *
 * - One problem, one alert: the same key happening again counts up; a reminder goes out only after
 *   $remindAfterMinutes while it keeps happening.
 * - Resolving (a person in the console, or a health check passing again) closes it and says so.
 * - Sent right away, not queued: the queue may be the thing that is broken.
 * - It never throws: alerting must not turn one problem into two. A safety cap stops floods.
 */
class Alerter
{
    public const LEVELS = ['warning', 'error', 'critical'];

    /**
     * @param  'warning'|'error'|'critical'  $level
     * @param  array<string, mixed>  $context
     */
    public function raise(string $key, string $level, string $title, ?string $body = null, array $context = [], ?int $shopId = null, int $remindAfterMinutes = 60): void
    {
        try {
            Log::log($level, $title, [...$context, 'alert' => $key, ...($shopId !== null ? ['shop_id' => $shopId] : [])]);

            $connection = DB::connection(config('logging.channels.database.with.connection'));
            $now = now();

            $alert = $connection->transaction(function () use ($key, $level, $title, $body, $context, $shopId, $now): array {
                $open = OpsAlert::on($this->connectionName())->where('key', $key)->whereNull('resolved_at')->lockForUpdate()->first();

                if ($open === null) {
                    $created = OpsAlert::on($this->connectionName())->create([
                        'key' => Str::limit($key, 120, ''),
                        'level' => $level,
                        'title' => Str::limit($title, 250),
                        'body' => $body !== null ? Str::limit($body, 4000) : null,
                        'context' => $context === [] ? null : $context,
                        'shop_id' => $shopId,
                        'first_seen_at' => $now,
                        'last_seen_at' => $now,
                    ]);

                    return [$created, true];
                }

                $open->update([
                    'occurrences' => $open->occurrences + 1,
                    'last_seen_at' => $now,
                    // A problem can get worse (a warning becoming critical), never quieter.
                    'level' => array_search($level, self::LEVELS, true) > array_search($open->level, self::LEVELS, true) ? $level : $open->level,
                    'body' => $body !== null ? Str::limit($body, 4000) : $open->body,
                    'context' => $context === [] ? $open->context : $context,
                ]);

                return [$open, false];
            });

            /** @var OpsAlert $record */
            [$record, $isNew] = $alert;

            if ($isNew || $record->notified_at === null || $record->notified_at->lessThan($now->copy()->subMinutes($remindAfterMinutes))) {
                $this->notify($record, $isNew ? null : 'Still happening');
            }
        } catch (Throwable $exception) {
            Log::warning('Could not raise an alert.', ['alert' => $key, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Closes the open alert for this key, if any, and tells the operators it is fixed (when they had been told about it).
     */
    public function resolve(string $key, string $by = 'automatically'): void
    {
        try {
            $open = OpsAlert::on($this->connectionName())->where('key', $key)->whereNull('resolved_at')->first();

            if ($open === null) {
                return;
            }

            $open->update(['resolved_at' => now(), 'resolved_by' => $by]);
            Log::info("Resolved: {$open->title}", ['alert' => $key, 'by' => $by]);

            if ($open->notified_at !== null && $by === 'automatically') {
                $this->notify($open, 'Resolved');
            }
        } catch (Throwable $exception) {
            Log::warning('Could not resolve an alert.', ['alert' => $key, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Tells the operators about something that is not a problem but wants an answer (a shop's request), through the
     * same channels as alerts, without opening an alert. Counts toward the hourly cap.
     *
     * @return list<string>
     */
    public function announce(string $title, string $body, string $link): array
    {
        try {
            if (Cache::increment('alerts:sent:'.now()->format('YmdH')) > (int) config('businessos.alerts.max_per_hour')) {
                return [];
            }

            return $this->deliver(new OpsAlert([
                'key' => 'announcement', 'level' => 'info', 'title' => Str::limit($title, 250), 'body' => Str::limit($body, 3000),
                'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]), null, $link);
        } catch (Throwable $exception) {
            Log::warning('Could not send an announcement.', ['title' => $title, 'error' => $exception->getMessage()]);

            return [];
        }
    }

    /**
     * Sends a test message through every configured channel. Returns the channels that took it.
     *
     * @return list<string>
     */
    public function test(): array
    {
        $alert = new OpsAlert([
            'key' => 'test',
            'level' => 'warning',
            'title' => 'Test alert from the BusinessOS console',
            'body' => 'If you can read this, alerts reach you here. Nothing is wrong.',
            'occurrences' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        return $this->deliver($alert, null);
    }

    /**
     * Who gets alert emails: every admin, plus the addresses in ALERT_EMAILS.
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        $admins = User::query()->where('is_admin', true)->pluck('email')->all();

        return array_values(array_unique([...$admins, ...(array) config('businessos.alerts.emails')]));
    }

    public function telegramConfigured(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.alert_chat_id'));
    }

    private function notify(OpsAlert $alert, ?string $prefix): void
    {
        // A storm of problems must not become a storm of messages: past the cap, one note and then silence for the hour.
        $sentThisHour = Cache::increment('alerts:sent:'.now()->format('YmdH'));
        $cap = (int) config('businessos.alerts.max_per_hour');

        if ($sentThisHour > $cap) {
            if ($sentThisHour === $cap + 1) {
                $this->deliver(new OpsAlert([
                    'key' => 'flood', 'level' => 'critical', 'title' => "More than {$cap} alerts this hour",
                    'body' => 'Further alerts this hour are only listed in the console (Alerts). Something big may be wrong.',
                    'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(),
                ]), null);
            }

            return;
        }

        if ($alert->exists) {
            $alert->forceFill(['notified_at' => now()])->save();
        }

        $this->deliver($alert, $prefix);
    }

    /**
     * @return list<string>
     */
    private function deliver(OpsAlert $alert, ?string $prefix, ?string $link = null): array
    {
        $delivered = [];
        $link ??= rtrim((string) config('app.url'), '/').route('admin.alerts', [], false);

        foreach ($this->recipients() as $email) {
            try {
                Mail::to($email)->send(new OpsAlertMail($alert, $prefix, $link));
                $delivered['email'] = 'email';
            } catch (Throwable $exception) {
                Log::warning('Alert email could not be sent.', ['to' => $email, 'error' => $exception->getMessage()]);
            }
        }

        if ($this->telegramConfigured()) {
            try {
                $tag = $alert->level === 'info' ? 'NEW' : strtoupper($alert->level);
                $text = trim(sprintf("%s%s %s\n\n%s\n\n%s", $prefix !== null ? "{$prefix}: " : '', $tag, $alert->title, (string) $alert->body, $link));
                Http::timeout(5)->asJson()->post('https://api.telegram.org/bot'.config('services.telegram.bot_token').'/sendMessage', [
                    'chat_id' => config('services.telegram.alert_chat_id'),
                    'text' => Str::limit($text, 3900),
                    'disable_web_page_preview' => true,
                ])->throw();
                $delivered['telegram'] = 'telegram';
            } catch (Throwable $exception) {
                Log::warning('Alert Telegram message could not be sent.', ['error' => $exception->getMessage()]);
            }
        }

        return array_values($delivered);
    }

    private function connectionName(): ?string
    {
        $name = config('logging.channels.database.with.connection');

        return is_string($name) ? $name : null;
    }
}
