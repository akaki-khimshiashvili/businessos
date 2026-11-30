<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\StockRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A buyer asked for a size or color while it was sold out. When it is back in stock the team is told who to write to.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $product_id
 * @property int $product_variant_id
 * @property int $chat_conversation_id
 * @property int|null $customer_id
 * @property Carbon|null $restocked_at When the size came back (the team was told); null while it is still sold out
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'product_id', 'product_variant_id', 'chat_conversation_id', 'customer_id', 'restocked_at'])]
class StockRequest extends Model
{
    /** @use HasFactory<StockRequestFactory> */
    use BelongsToShop, HasFactory, MassPrunable;

    /** After this long, nobody waits for the item any more. */
    public const KEEP_DAYS = 30;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['restocked_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * @return BelongsTo<ChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Requests older than a month are dropped.
     *
     * @return Builder<StockRequest>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
