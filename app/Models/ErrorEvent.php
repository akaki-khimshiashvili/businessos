<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * A group of identical errors (same exception class at the same file and line), for the admin health page.
 * A resolved error that happens again is reopened.
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $exception
 * @property string $message
 * @property string|null $file
 * @property int|null $line
 * @property string|null $url
 * @property string|null $method
 * @property int|null $user_id
 * @property int|null $shop_id
 * @property string|null $trace
 * @property int $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $resolved_at
 * @property string|null $request_id
 */
#[Fillable(['fingerprint', 'exception', 'message', 'file', 'line', 'url', 'method', 'user_id', 'shop_id', 'trace', 'occurrences', 'first_seen_at', 'last_seen_at', 'resolved_at', 'request_id'])]
class ErrorEvent extends Model
{
    use Prunable;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * Errors not seen for 30 days are forgotten.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::query()->where('last_seen_at', '<', now()->subDays(30));
    }
}
