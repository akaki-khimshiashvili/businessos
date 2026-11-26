<?php

namespace App\Services\Health;

use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps every reported error for the admin health page, grouped by exception class and place (file and line), with a
 * count. Logging still happens as before; this only adds the grouped view. It must never break error handling, so its
 * own failures (the database being the thing that is down, say) are swallowed.
 */
class ErrorRecorder
{
    private bool $recording = false;

    public function record(Throwable $exception): void
    {
        if ($this->recording || ! (bool) config('businessos.health.record_errors')) {
            return;
        }

        $this->recording = true;

        try {
            $request = app()->runningInConsole() ? null : request();
            $file = $this->relativePath($exception->getFile());
            $now = now();

            // The log connection: an error inside a transaction that rolls back is still kept.
            DB::connection(config('logging.channels.database.with.connection'))->table('error_events')->upsert([
                'fingerprint' => sha1($exception::class.'|'.$file.'|'.$exception->getLine()),
                'exception' => Str::limit($exception::class, 250, ''),
                'message' => Str::limit($exception->getMessage() !== '' ? $exception->getMessage() : '(no message)', 2000),
                'file' => Str::limit($file, 250, ''),
                'line' => $exception->getLine(),
                'url' => $request !== null ? Str::limit($request->fullUrl(), 2000, '') : 'console: '.implode(' ', array_slice((array) ($_SERVER['argv'] ?? []), 1, 3)),
                'method' => $request?->method(),
                'user_id' => $request?->user()?->getAuthIdentifier(),
                'shop_id' => app(CurrentShop::class)->id(),
                'trace' => Str::limit($exception->getTraceAsString(), 12000),
                'occurrences' => 1,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'resolved_at' => null,
                'request_id' => is_string(Context::get('request_id')) ? Context::get('request_id') : null,
            ], ['fingerprint'], [
                'message', 'url', 'method', 'user_id', 'shop_id', 'trace', 'last_seen_at', 'request_id',
                'occurrences' => DB::raw('error_events.occurrences + 1'),
                // Happening again means it was not fixed after all.
                'resolved_at' => null,
            ]);

            app(Alerter::class)->raise(
                'error.'.sha1($exception::class.'|'.$file.'|'.$exception->getLine()),
                'error',
                class_basename($exception).': '.Str::limit($exception->getMessage() !== '' ? $exception->getMessage() : '(no message)', 160),
                "At {$file}:{$exception->getLine()}".($request !== null ? "\nOn {$request->method()} {$request->fullUrl()}" : ''),
                ['place' => "{$file}:{$exception->getLine()}", 'request_id' => Context::get('request_id')],
                app(CurrentShop::class)->id(),
            );
        } catch (Throwable) {
            // The error is still logged by Laravel's own handler.
        } finally {
            $this->recording = false;
        }
    }

    private function relativePath(string $path): string
    {
        return ltrim(Str::after(str_replace('\\', '/', $path), str_replace('\\', '/', base_path())), '/');
    }
}
