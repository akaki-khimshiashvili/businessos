<?php

namespace App\Models;

use App\Enums\ChannelProvider;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use App\Services\Health\Alerter;
use Database\Factories\ChannelConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Facebook Page, Instagram professional account or WhatsApp Business number connected to a shop: its new messages are imported
 * automatically and replies can be sent back through it.
 *
 * Demo connections (made by `php artisan channels:simulate`) have no token and never call Meta.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $connected_by
 * @property string|null $meta_user_id
 * @property ChannelProvider $provider
 * @property string $external_id Page id, Instagram user id or WhatsApp phone number id (what webhooks are addressed to)
 * @property string|null $business_account_id WhatsApp: the WhatsApp Business Account the number belongs to
 * @property string $name
 * @property string|null $username
 * @property string|null $access_token
 * @property string|null $registration_pin WhatsApp: the two-step verification PIN the number was registered with
 * @property Carbon|null $token_expires_at
 * @property string $status active | error
 * @property string|null $last_error
 * @property Carbon|null $messages_checked_at When Meta was last asked for new messages (see MetaInboxPoller)
 * @property bool $is_demo
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'connected_by', 'meta_user_id', 'provider', 'external_id', 'business_account_id', 'name', 'username', 'access_token', 'registration_pin', 'token_expires_at', 'status', 'last_error', 'is_demo'])]
#[Hidden(['access_token', 'registration_pin'])]
class ChannelConnection extends Model
{
    /** @use HasFactory<ChannelConnectionFactory> */
    use BelongsToShop, HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    /** Shown to the owner, in their language (see Channels.tsx). */
    public const DISCONNECTED_ON_PHONE = 'WhatsApp was disconnected on the phone, or the WhatsApp Business app was not opened for a long time. Connect it again.';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => ChannelProvider::class,
            'access_token' => 'encrypted',
            'registration_pin' => 'encrypted',
            'token_expires_at' => 'datetime',
            'messages_checked_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    /**
     * Another shop took the account over: the chats of the shop that had it stay there to read, as after disconnecting,
     * and the same people can write to the new shop (a person has one chat per account).
     */
    protected static function booted(): void
    {
        static::updated(function (ChannelConnection $connection): void {
            if ($connection->wasChanged('shop_id')) {
                ChatConversation::withoutGlobalScope(ShopScope::class)
                    ->where('channel_connection_id', $connection->id)
                    ->where('shop_id', '!=', $connection->shop_id)
                    ->update(['channel_connection_id' => null]);
            }
        });
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Meta says the login expired or was revoked: the account shows as broken on the Connected accounts page until the
     * owner reconnects it, and the operators are alerted once a day while it stays broken.
     */
    public function markLoginExpired(string $error): void
    {
        $this->update(['status' => self::STATUS_ERROR, 'last_error' => mb_strimwidth($error, 0, 250, '…')]);

        app(Alerter::class)->raise("channel.{$this->external_id}", 'warning', "A shop's {$this->provider->value} connection stopped working",
            "{$this->name}: the login expired or was revoked, so messages cannot be imported or answered. The owner has to reconnect it (Settings → Connected accounts).",
            ['error' => $error], $this->shop_id, remindAfterMinutes: 60 * 24);
    }

    /**
     * @return HasMany<ChatConversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(ChatConversation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }
}
