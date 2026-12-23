<?php

namespace App\Models;

use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\SupportRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A shop's message to BusinessOS (help, a problem, an idea, billing). Tenant-scoped in the shop app; the admin
 * console reads all of them with withoutGlobalScope(ShopScope::class).
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $user_id
 * @property SupportCategory $category
 * @property string $subject
 * @property string $message
 * @property SupportStatus $status
 * @property string|null $page_url
 * @property string|null $user_agent
 * @property bool $awaiting_reply The shop wrote last.
 * @property Carbon|null $replied_at
 * @property string|null $replied_by
 * @property string|null $internal_note
 * @property array{texts: array<string, string>, decision: string|null, decided_at?: string, decided_by?: string|null}|null $proposal A clinic's new first message, by locale
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'user_id', 'category', 'subject', 'message', 'status', 'page_url', 'user_agent', 'awaiting_reply', 'replied_at', 'replied_by', 'internal_note', 'proposal'])]
class SupportRequest extends Model
{
    /** @use HasFactory<SupportRequestFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => SupportCategory::class,
            'status' => SupportStatus::class,
            'replied_at' => 'datetime',
            'awaiting_reply' => 'boolean',
            'proposal' => 'array',
        ];
    }

    /**
     * Whether a proposed first message still waits for a yes or no.
     */
    public function hasOpenProposal(): bool
    {
        return $this->proposal !== null && ($this->proposal['decision'] ?? null) === null && $this->status->isOpen();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * What was written after the first message, oldest first.
     *
     * @return HasMany<SupportMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->orderBy('id');
    }
}
