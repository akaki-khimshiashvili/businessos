<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\HelpChatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One conversation of a team member with the in-app assistant. Tenant-scoped, and each person sees only their own.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $user_id
 * @property string $title The first question
 * @property list<array{role: string, text: string, support?: array{category: string, subject: string, message: string}|null, sent?: bool}> $messages
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'user_id', 'title', 'messages'])]
class HelpChat extends Model
{
    /** @use HasFactory<HelpChatFactory> */
    use BelongsToShop, HasFactory, MassPrunable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['messages' => 'array'];
    }

    /**
     * Kept as long as buyer chats are. Runs without a shop context, so the shop scope is lifted.
     *
     * @return Builder<HelpChat>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('updated_at', '<', now()->subMonths((int) config('businessos.legal.retention.chat_months')));
    }
}
