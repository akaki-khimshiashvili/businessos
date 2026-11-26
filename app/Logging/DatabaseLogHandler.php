<?php

namespace App\Logging;

use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonSerializable;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;
use UnitEnum;

/**
 * Writes log lines to the app_logs table (the "database" log channel), with the request id, user, shop and page, so
 * the admin Logs page can search and filter them.
 *
 * - Its own connection (config logging.channels.database.connection), so a line logged inside a transaction that
 *   rolls back is still kept.
 * - Secrets in the context (passwords, tokens, card data) are masked; big values are cut short.
 * - It never throws and never logs its own failures (that would loop): the log file still has every line.
 */
class DatabaseLogHandler extends AbstractProcessingHandler
{
    /** Context keys whose values are never stored. */
    private const SECRET_KEYS = '/pass|secret|token|authorization|cookie|cvv|card_number|pan\b|api_?key|code_hash|signature/i';

    private const MAX_CONTEXT_BYTES = 16_000;

    private static bool $writing = false;

    public function __construct(private ?string $connection = null, int|string|Level $level = Level::Info, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        if (self::$writing) {
            return;
        }

        self::$writing = true;

        try {
            $request = app()->bound('request') && ! app()->runningInConsole() ? request() : null;
            // The request id has its own column; Laravel's Context also adds it to "extra".
            $context = $this->clean(array_diff_key([...$record->context, ...$record->extra], ['request_id' => true]));
            $json = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null;

            if ($json !== null && strlen($json) > self::MAX_CONTEXT_BYTES) {
                $json = json_encode(['truncated' => true, 'preview' => Str::limit($json, self::MAX_CONTEXT_BYTES - 200)]) ?: null;
            }

            DB::connection($this->connection)->table('app_logs')->insert([
                'level' => $record->level->value,
                'level_name' => strtolower($record->level->getName()),
                'channel' => Str::limit($record->channel, 32, ''),
                'message' => Str::limit($record->message, 4000),
                'context' => $context === [] ? null : $json,
                'request_id' => $this->stringOrNull(Context::get('request_id')),
                'user_id' => $this->userId(),
                'shop_id' => app()->bound(CurrentShop::class) ? app(CurrentShop::class)->id() : null,
                'method' => $request?->method(),
                'url' => $request !== null ? Str::limit($request->fullUrl(), 2000, '') : $this->consoleCommand(),
                'created_at' => $record->datetime->format('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
            // The table may not exist yet (fresh install) or the database may be the thing that is down.
        } finally {
            self::$writing = false;
        }
    }

    /**
     * Context made safe to store: secrets masked, exceptions summarized, objects named, long text cut.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function clean(array $values, int $depth = 0): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEYS, $key) === 1) {
                $clean[$key] = '[hidden]';

                continue;
            }

            $clean[$key] = $this->cleanValue($value, $depth);
        }

        return $clean;
    }

    private function cleanValue(mixed $value, int $depth): mixed
    {
        return match (true) {
            $value instanceof Throwable => [
                'exception' => $value::class,
                'message' => Str::limit($value->getMessage(), 1000),
                'at' => Str::after(str_replace('\\', '/', $value->getFile()), str_replace('\\', '/', base_path()).'/').':'.$value->getLine(),
            ],
            is_array($value) => $depth >= 4 ? '[nested]' : $this->clean(array_slice($value, 0, 50, true), $depth + 1),
            is_string($value) => Str::limit($value, 2000),
            $value instanceof UnitEnum => $value instanceof \BackedEnum ? $value->value : $value->name,
            $value instanceof JsonSerializable => $depth >= 4 ? $value::class : $this->cleanValue($value->jsonSerialize(), $depth + 1),
            is_object($value) => method_exists($value, 'getKey') ? $value::class.'#'.$value->getKey() : $value::class,
            default => $value,
        };
    }

    /**
     * The signed-in user, without loading anyone: logging must not run queries of its own.
     */
    private function userId(): ?int
    {
        try {
            $guard = auth()->guard();

            return $guard->hasUser() ? (int) $guard->id() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function consoleCommand(): ?string
    {
        $argv = array_slice((array) ($_SERVER['argv'] ?? []), 1, 3);

        return $argv === [] ? null : 'console: '.implode(' ', $argv);
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Str::limit($value, 36, '') : null;
    }
}
