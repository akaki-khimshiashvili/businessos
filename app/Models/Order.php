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
 * @property int|null $created_by
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'number', 'customer_id', 'channel', 'status', 'payment_type', 'payment_status', 'subtotal', 'delivery_fee', 'discount', 'total', 'courier', 'tracking_number', 'courier_status', 'delivery_address', 'city', 'note', 'source_message_id', 'created_by', 'delivered_at'])]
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
        return $this->hasMany(OrderEvent::class)->orderBy('created_at');
    }
}
