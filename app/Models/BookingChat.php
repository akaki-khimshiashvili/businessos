<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use Database\Factories\BookingChatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The conversation a visit was booked in, kept with the visit so the team can write to the patient if something changes.
 * It is only the words (no photos or voice), and it is deleted a few days after the visit.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $appointment_id
 * @property int|null $chat_conversation_id
 * @property string $channel instagram | facebook | whatsapp | other
 * @property string|null $contact_name
 * @property list<array{fromShop: bool, text: string, at: string|null, byAssistant: bool}> $messages
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'appointment_id', 'chat_conversation_id', 'channel', 'contact_name', 'messages'])]
class BookingChat extends Model
{
    /** @use HasFactory<BookingChatFactory> */
    use BelongsToShop, HasFactory, Prunable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['messages' => 'array'];
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /**
     * @return BelongsTo<ChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /**
     * Chats whose visit ended more than the grace period ago (config businessos.booking.chat_kept_days_after_visit). Runs without a shop context.
     *
     * @return Builder<BookingChat>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScope(ShopScope::class)->whereIn(
            'appointment_id',
            Appointment::withoutGlobalScopes()->select('id')->where('ends_at', '<', now()->subDays((int) config('businessos.booking.chat_kept_days_after_visit'))),
        );
    }
}
