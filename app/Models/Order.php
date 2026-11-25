<?php

namespace App\Models;

use App\Enums\Courier;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property int $number Sequential per shop
 * @property int|null $customer_id
 * @property OrderChannel $channel
 * @property OrderStatus $status
 * @property PaymentType $payment_type
 * @property PaymentStatus $payment_status
 * @property int $subtotal Tetri, sum of the items
 * @property int $delivery_fee Tetri, charged to the buyer
 * @property int $discount Tetri
 * @property int $total Tetri, what the buyer pays
 * @property Courier|null $courier
 * @property string|null $tracking_number
 * @property string|null $courier_status
 * @property string|null $delivery_address
 * @property string|null $city
 * @property string|null $note
 * @property string|null $source_message_id
 * @property int|null $chat_conversation_id The pasted chat the order was made from
 * @property int|null $created_by
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Customer|null $customer
 */
#[Fillable(['shop_id', 'number', 'customer_id', 'channel', 'status', 'payment_type', 'payment_status', 'subtotal', 'delivery_fee', 'discount', 'total', 'courier', 'tracking_number', 'courier_status', 'delivery_address', 'city', 'note', 'source_message_id', 'chat_conversation_id', 'created_by', 'delivered_at'])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => OrderChannel::class,
            'status' => OrderStatus::class,
            'payment_type' => PaymentType::class,
            'payment_status' => PaymentStatus::class,
            'courier' => Courier::class,
            'subtotal' => 'integer',
            'delivery_fee' => 'integer',
            'discount' => 'integer',
            'total' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<OrderEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * @return BelongsTo<ChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Matches the order number ("#128", "128"), or the buyer's name, phone or Instagram handle.
     * Phone search ignores spaces and the +995 prefix, like the customer search.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $number = ltrim($term, '#№ ');

        // "#128" is only an order number; a bare short number may also be part of a phone; a long run of digits is a phone.
        if (ctype_digit($number) && $number !== ltrim($term) && strlen($number) <= 6) {
            $query->where('number', (int) $number);

            return;
        }

        if (ctype_digit($number) && strlen($number) <= 6) {
            $query->where(fn (Builder $query) => $query
                ->where('number', (int) $number)
                ->orWhereHas('customer', fn (Builder $customer) => $customer->search($number)));

            return;
        }

        $query->where(fn (Builder $query) => $query
            ->whereHas('customer', fn (Builder $customer) => $customer->search($term))
            ->orWhereRaw('lower(tracking_number) = ?', [mb_strtolower($term)]));
    }
}
