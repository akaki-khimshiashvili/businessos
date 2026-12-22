<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\SmsMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A text message to a client about a booking (or a test), with what became of it. The number is stored encrypted.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $appointment_id
 * @property string $kind confirmed | moved | cancelled | verification | test
 * @property string|null $phone
 * @property string|null $text Only until the message has gone out; not kept after that
 * @property int $length
 * @property int $segments
 * @property string $status queued | sending | sent | failed | skipped_cap | skipped_disabled | skipped_number | skipped_stale
 * @property string|null $provider_id
 * @property string|null $error
 * @property Carbon|null $sent_at
 * @property string|null $delivered_status The provider's own word, undocumented, stored as it came
 */
#[Fillable(['shop_id', 'appointment_id', 'kind', 'phone', 'text', 'length', 'segments', 'status', 'provider_id', 'error', 'sent_at', 'delivered_status'])]
class SmsMessage extends Model
{
    /** @use HasFactory<SmsMessageFactory> */
    use BelongsToShop, HasFactory, MassPrunable;

    public const KINDS = ['confirmed', 'moved', 'cancelled', 'verification', 'test'];

    /** Raw report words (lower case) that mean the phone got it. */
    public const DELIVERED_WORDS = ['delivered', 'delivrd', 'success', 'ok'];

    /** Raw report words (lower case) after which asking again is pointless. */
    public const FINAL_WORDS = ['delivered', 'delivrd', 'success', 'ok', 'undelivered', 'undeliv', 'failed', 'rejected', 'expired', 'error'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone' => 'encrypted',
            'length' => 'integer',
            'segments' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * Deleted businessos.legal.retention.sms_days days after they were made (the Privacy Policy states it). The monthly
     * counters live in sms_usages, so the limits do not depend on these rows.
     *
     * @return Builder<SmsMessage>
     */
    public function prunable(): Builder
    {
        return static::withoutGlobalScopes()->where('created_at', '<', now()->subDays((int) config('businessos.legal.retention.sms_days')));
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function isDelivered(): bool
    {
        return in_array(strtolower((string) $this->delivered_status), self::DELIVERED_WORDS, true);
    }

    public function hasFinalReport(): bool
    {
        return in_array(strtolower((string) $this->delivered_status), self::FINAL_WORDS, true);
    }
}
