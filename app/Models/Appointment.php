<?php

namespace App\Models;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\AttentionReason;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 * @property Carbon $created_at
 */
#[Fillable([
    'shop_id', 'doctor_id', 'service_id', 'service_name', 'price', 'customer_id', 'patient_name', 'patient_phone', 'starts_at', 'ends_at',
    'status', 'source', 'chat_conversation_id', 'note', 'attention', 'is_forced', 'original_doctor_id', 'cancel_reason', 'created_by',
    'public_token_hash', 'idempotency_key', 'patient_email', 'patient_locale',
])]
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
        ];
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
