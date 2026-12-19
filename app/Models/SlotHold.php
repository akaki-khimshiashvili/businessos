<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\SlotHoldFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A time a person on the team is working out with a patient (picked in the booking form, or offered as a new place for a visit).
 * While it lasts only they can book it; everyone else, the website and the chat assistant included, sees it as taken.
 * It is renewed while the form stays open, released when it closes, and lapses by itself a few minutes after the last sign of life.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $doctor_id
 * @property int $user_id
 * @property string $ref
 * @property int|null $appointment_id The visit being edited or moved, if any
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property Carbon $expires_at
 * @property string|null $label Who the time is reserved for (a reservation), as the person typed it
 */
#[Fillable(['shop_id', 'doctor_id', 'user_id', 'ref', 'appointment_id', 'starts_at', 'ends_at', 'expires_at', 'label'])]
class SlotHold extends Model
{
    /** @use HasFactory<SlotHoldFactory> */
    use BelongsToShop, HasFactory, Prunable;

    /** How long a hold lasts without a sign of life from the open form. */
    public const MINUTES = 5;

    /** How long a reservation lasts: a time kept for a patient with the form closed (a call back, a decision to make). */
    public const RESERVED_MINUTES = 10;

    /** Refs of reservations start with this; a form's own holds ("new", "edit:12", "move:12") do not. */
    public const RESERVED_PREFIX = 'reserve:';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /**
     * @param  Builder<SlotHold>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Long-lapsed holds. Runs without a shop context.
     *
     * @return Builder<SlotHold>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('expires_at', '<', now()->subHour());
    }
}
