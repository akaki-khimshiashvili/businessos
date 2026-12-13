<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\DoctorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of a clinic's doctors. Never deleted once they have appointments: deactivated instead.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $user_id Their login, if they have one
 * @property string $name
 * @property string|null $specialty
 * @property string|null $phone
 * @property string $color One of COLORS
 * @property bool $is_active
 * @property bool $accepts_bookings Off: the team may still book, the AI assistant may not
 * @property int|null $daily_limit
 * @property int $position
 */
#[Fillable(['shop_id', 'user_id', 'name', 'specialty', 'phone', 'color', 'is_active', 'accepts_bookings', 'daily_limit', 'position'])]
class Doctor extends Model
{
    /** @use HasFactory<DoctorFactory> */
    use BelongsToShop, HasFactory;

    /** The calendar colours a doctor can have. */
    public const COLORS = ['blue', 'green', 'orange', 'purple', 'pink', 'teal', 'red', 'indigo', 'brown', 'yellow'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'color' => 'blue',
        'is_active' => true,
        'accepts_bookings' => true,
        'position' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'is_active' => 'boolean',
            'accepts_bookings' => 'boolean',
            'daily_limit' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<Service, $this>
     */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'doctor_service')->withPivot('duration_minutes');
    }

    /**
     * @return HasMany<DoctorHour, $this>
     */
    public function hours(): HasMany
    {
        return $this->hasMany(DoctorHour::class)->orderBy('weekday')->orderBy('starts_at');
    }

    /**
     * @return HasMany<DoctorDateHour, $this>
     */
    public function dateHours(): HasMany
    {
        return $this->hasMany(DoctorDateHour::class)->orderBy('date')->orderBy('starts_at');
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /**
     * @return HasMany<TimeOff, $this>
     */
    public function timeOff(): HasMany
    {
        return $this->hasMany(TimeOff::class);
    }

    /**
     * Whether the doctor does the service (needs the services relation).
     */
    public function offers(Service $service): bool
    {
        return $this->services->contains('id', $service->id);
    }

    /**
     * How long the service takes with this doctor: their own time, else the service's.
     */
    public function durationFor(Service $service): int
    {
        return (int) ($this->services->firstWhere('id', $service->id)?->pivot->duration_minutes ?? $service->duration_minutes);
    }
}
