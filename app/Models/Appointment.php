<?php

namespace App\Models;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\AttentionReason;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\VerifiedBookingScope;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A patient's visit. starts_at and ends_at are stored in the app's time zone, like every timestamp.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $doctor_id
 * @property int|null $service_id
 * @property string|null $service_name As it was when booked
 * @property int|null $price Minor units, as it was when booked
 * @property int|null $customer_id
 * @property string $patient_name
 * @property string|null $patient_phone
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property AppointmentStatus $status
 * @property AppointmentSource $source
 * @property int|null $chat_conversation_id
 * @property string|null $note
 * @property AttentionReason|null $attention
 * @property bool $is_forced
 * @property int|null $original_doctor_id Who it was booked with before it moved
 * @property string|null $cancel_reason
 * @property int|null $created_by
 * @property string|null $public_token_hash SHA-256 of the patient's link token
 * @property string|null $idempotency_key
 * @property string|null $patient_email
 * @property string|null $patient_locale
 * @property Carbon|null $phone_verified_at
 * @property string|null $verification_code_hash
 * @property Carbon|null $verification_expires_at Set only while a website booking waits for its code
 * @property int $verification_attempts
 * @property int $verification_resends
 * @property Carbon|null $verification_sent_at
 * @property Carbon $created_at
 */
#[Fillable([
    'shop_id', 'doctor_id', 'service_id', 'service_name', 'price', 'customer_id', 'patient_name', 'patient_phone', 'starts_at', 'ends_at',
    'status', 'source', 'chat_conversation_id', 'note', 'attention', 'is_forced', 'original_doctor_id', 'cancel_reason', 'created_by',
    'public_token_hash', 'idempotency_key', 'patient_email', 'patient_locale',
    'phone_verified_at', 'verification_code_hash', 'verification_expires_at', 'verification_attempts', 'verification_resends', 'verification_sent_at',
])]
#[ScopedBy(VerifiedBookingScope::class)]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use BelongsToShop, HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'confirmed',
        'source' => 'staff',
        'is_forced' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'doctor_id' => 'integer',
            'service_id' => 'integer',
            'price' => 'integer',
            'customer_id' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'status' => AppointmentStatus::class,
            'source' => AppointmentSource::class,
            'attention' => AttentionReason::class,
            'is_forced' => 'boolean',
            'phone_verified_at' => 'datetime',
            'verification_expires_at' => 'datetime',
            'verification_sent_at' => 'datetime',
            'verification_attempts' => 'integer',
            'verification_resends' => 'integer',
        ];
    }

    /**
     * A website booking whose phone number is not yet proven: the time is held, nobody is told, until the code is entered.
     */
    public function isAwaitingVerification(): bool
    {
        return $this->verification_expires_at !== null && $this->phone_verified_at === null && $this->status === AppointmentStatus::Pending;
    }

    /**
     * Awaiting verification and past its window: it no longer holds the time, whether or not the command has cancelled it yet.
     */
    public function verificationHasExpired(): bool
    {
        return $this->isAwaitingVerification() && $this->verification_expires_at->isPast();
    }

    /**
     * Visits that still hold their time, for availability and overlap checks: this includes a booking waiting for its code
     * (hidden from the venue everywhere else, see VerifiedBookingScope), but not one past its window.
     *
     * @param  Builder<Appointment>  $query
     */
    #[Scope]
    protected function holdingTime(Builder $query): void
    {
        $query->withoutGlobalScope(VerifiedBookingScope::class)->where(fn (Builder $inner) => $inner->whereNull('verification_expires_at')->orWhere('verification_expires_at', '>', now()));
    }

    public function durationMinutes(): int
    {
        return (int) round($this->starts_at->diffInMinutes($this->ends_at, true));
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * @return BelongsTo<Doctor, $this>
     */
    public function originalDoctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class, 'original_doctor_id');
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<ChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /**
     * @return HasMany<SmsMessage, $this>
     */
    public function smsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }
}
