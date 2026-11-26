<?php

namespace App\Models;

use Database\Factories\DataDeletionRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * A data deletion request from Meta (someone removed the app from their Facebook or Instagram account). Not tied to a
 * shop: Meta names the person, and their connections may belong to any shop.
 *
 * @property int $id
 * @property string $confirmation_code
 * @property string $meta_user_id
 * @property int $connections_deleted
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 */
#[Fillable(['confirmation_code', 'meta_user_id', 'connections_deleted', 'completed_at', 'created_at'])]
class DataDeletionRequest extends Model
{
    /** @use HasFactory<DataDeletionRequestFactory> */
    use HasFactory, Prunable;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Kept for the retention period in config('businessos.legal.retention.deletion_request_months').
     *
     * @return Builder<DataDeletionRequest>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonths((int) config('businessos.legal.retention.deletion_request_months')));
    }
}
