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
 * @property string|null $reply
 * @property Carbon|null $replied_at
 * @property string|null $replied_by
 * @property string|null $internal_note
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'user_id', 'category', 'subject', 'message', 'status', 'page_url', 'user_agent', 'reply', 'replied_at', 'replied_by', 'internal_note'])]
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
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
