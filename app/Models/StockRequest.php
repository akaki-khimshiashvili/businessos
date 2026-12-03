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
 * A buyer asked for a size or color while it was sold out. When it is back in stock they are told (by the assistant
 * where Meta allows, otherwise by the team), and the owner keeps the list of who is waiting.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $product_id
 * @property int $product_variant_id
 * @property int $chat_conversation_id
 * @property int|null $customer_id
 * @property Carbon|null $offered_at When the assistant asked whether they want a reminder when it is back
 * @property bool|null $wants_reminder Their answer: null while not answered (or never asked)
 * @property Carbon|null $restocked_at When the size came back (the team was told); null while it is still sold out
 * @property Carbon|null $told_at When the buyer was messaged that it is back
 * @property int|null $told_by Who messaged them; null with told_at set: the AI assistant did, by itself
 * @property Carbon|null $checked_at When the "it is back" round ran for them (the assistant tried, the team was told)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'product_id', 'product_variant_id', 'chat_conversation_id', 'customer_id', 'offered_at', 'wants_reminder', 'restocked_at', 'checked_at', 'told_at', 'told_by'])]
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
        return [
            'offered_at' => 'datetime',
            'wants_reminder' => 'boolean',
            'restocked_at' => 'datetime',
            'checked_at' => 'datetime',
            'told_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function teller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'told_by');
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
