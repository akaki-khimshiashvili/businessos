<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * A problem the operators were told about (see App\Services\Health\Alerter). Open until resolved, by a person in the
 * console or by itself (a health check that passes again).
 *
 * @property int $id
 * @property string $key
 * @property string $level warning | error | critical
 * @property string $title
 * @property string|null $body
 * @property array<string, mixed>|null $context
 * @property int|null $shop_id
 * @property int $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $notified_at
 * @property Carbon|null $resolved_at
 * @property string|null $resolved_by
 */
#[Fillable(['key', 'level', 'title', 'body', 'context', 'shop_id', 'occurrences', 'first_seen_at', 'last_seen_at', 'notified_at', 'resolved_at', 'resolved_by'])]
class OpsAlert extends Model
{
    use Prunable;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'context' => 'array',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'notified_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * Resolved alerts are forgotten after 90 days; open ones are kept until someone looks at them.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::query()->whereNotNull('resolved_at')->where('resolved_at', '<', now()->subDays(90));
    }
}
