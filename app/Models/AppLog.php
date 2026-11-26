<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * One log line, written by App\Logging\DatabaseLogHandler. Read-only for the app; shown on the admin Logs page.
 *
 * @property int $id
 * @property int $level
 * @property string $level_name
 * @property string $channel
 * @property string $message
 * @property array<string, mixed>|null $context
 * @property string|null $request_id
 * @property int|null $user_id
 * @property int|null $shop_id
 * @property string|null $method
 * @property string|null $url
 * @property Carbon $created_at
 */
class AppLog extends Model
{
    use Prunable;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Log lines are kept as long as config('businessos.health.log_days') says.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays((int) config('businessos.health.log_days')));
    }
}
