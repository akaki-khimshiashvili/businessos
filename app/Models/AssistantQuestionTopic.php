<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\AssistantQuestionTopicFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something customers ask that the AI assistant of a clinic or AI responder could not answer: the questions about one
 * subject, however each customer worded them. It is gone once the owner teaches the AI the answer or dismisses it.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $title What is being asked, in a few words
 * @property Carbon $created_at
 * @property Carbon $updated_at When it was last asked
 */
#[Fillable(['shop_id', 'title'])]
class AssistantQuestionTopic extends Model
{
    /** @use HasFactory<AssistantQuestionTopicFactory> */
    use BelongsToShop, HasFactory, MassPrunable;

    public const MAX_TITLE_CHARS = 120;

    /** Most open topics per business: the ones not asked for longest make room for new ones. */
    public const MAX_PER_SHOP = 100;

    /**
     * @return HasMany<AssistantQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(AssistantQuestion::class);
    }

    /**
     * Kept as long as the questions in it are. Runs without a shop context, so the shop scope is lifted.
     *
     * @return Builder<AssistantQuestionTopic>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('updated_at', '<', now()->subMonths((int) config('businessos.legal.retention.chat_months')));
    }
}
