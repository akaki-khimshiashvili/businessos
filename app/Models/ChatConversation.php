<?php

namespace App\Models;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\ChatConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A buyer chat pasted from Instagram, Facebook or WhatsApp, with what the analyzer understood from it.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $customer_id
 * @property int|null $created_by
 * @property OrderChannel $channel
 * @property ChatStatus $status
 * @property ChatIntent $intent Main topic (the inbox tab)
 * @property list<string> $tags Other topics the chat also touches
 * @property int $confidence 0–100
 * @property string $analyzer Which analyzer produced this ("simulated" until a real AI is connected)
 * @property string|null $buyer_name
 * @property string $language Language the buyer writes in: ka or en
 * @property string $transcript The pasted text, as is
 * @property list<array{author: string|null, fromShop: bool, text: string, time: string|null}> $messages
 * @property array{phone: string|null, city: string|null, address: string|null, items: list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>} $extracted
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Customer|null $customer
 * @property-read Order|null $order
 */
#[Fillable(['shop_id', 'customer_id', 'created_by', 'channel', 'status', 'intent', 'tags', 'confidence', 'analyzer', 'buyer_name', 'language', 'transcript', 'messages', 'extracted'])]
class ChatConversation extends Model
{
    /** @use HasFactory<ChatConversationFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => OrderChannel::class,
            'status' => ChatStatus::class,
            'intent' => ChatIntent::class,
            'tags' => 'array',
            'confidence' => 'integer',
            'messages' => 'array',
            'extracted' => 'array',
        ];
    }

    /**
     * Matches the buyer's name or handle, words in the chat, or the phone found in it.
     * Phone search ignores spaces and the +995 prefix, like the customer search.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes(mb_strtolower(ltrim($term, '@')), '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        if (str_starts_with($digits, '995') && strlen($digits) > 3) {
            $digits = substr($digits, 3);
        }

        $query->where(function (Builder $query) use ($like, $digits): void {
            $query->whereRaw('lower(buyer_name) like ?', [$like])
                ->orWhereRaw('lower(transcript) like ?', [$like])
                ->orWhereHas('customer', fn (Builder $customer) => $customer->whereRaw('lower(name) like ?', [$like]));

            if (strlen($digits) >= 3) {
                $query->orWhere('extracted->phone', 'like', '%'.$digits.'%');
            }
        });
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The order made from this chat, if any.
     *
     * @return HasOne<Order, $this>
     */
    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }
}
