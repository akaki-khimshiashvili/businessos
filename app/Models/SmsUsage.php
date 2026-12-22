<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * How many text messages (and segments) a shop has spent in a calendar month, on its own clock ("2026-12"). Only
 * counters: no numbers, no texts, no names, so it outlives the messages themselves (sms_messages is pruned after
 * config businessos.legal.retention.sms_days) and the monthly limits stay right.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $month
 * @property int $segments
 * @property int $messages
 */
class SmsUsage extends Model
{
    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['segments' => 'integer', 'messages' => 'integer'];
    }

    /**
     * The month key of a moment on the shop's clock.
     */
    public static function monthOf(Shop $shop, CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone($shop->timezone())->format('Y-m');
    }

    /**
     * Adds to (or, with negative numbers, takes from) a shop's counters for a month, in one statement.
     */
    public static function adjust(int $shopId, string $month, int $segments, int $messages): void
    {
        DB::statement(
            'insert into sms_usages (shop_id, month, segments, messages, created_at, updated_at) values (?, ?, ?, ?, now(), now()) '
            .'on conflict (shop_id, month) do update set segments = sms_usages.segments + excluded.segments, messages = sms_usages.messages + excluded.messages, updated_at = now()',
            [$shopId, $month, $segments, $messages],
        );
    }

    public static function segmentsFor(int $shopId, string $month): int
    {
        return (int) static::query()->where('shop_id', $shopId)->where('month', $month)->sum('segments');
    }

    public static function messagesIn(string $month): int
    {
        return (int) static::query()->where('month', $month)->sum('messages');
    }
}
