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
 * @property string|null $bio What patients and the AI assistant may be told
 * @property list<string>|null $languages Language codes (ka, en, ...)
 * @property int|null $experience_years
 * @property string|null $photo_path On the private disk
 * @property bool $show_on_booking_page
 * @property string|null $phone
 * @property string $color One of COLORS
 * @property bool $is_active
 * @property bool $accepts_bookings Off: the team may still book, the AI assistant may not
 * @property int|null $daily_limit
 * @property int|null $slot_step_minutes Their own booking interval; null: the clinic's
 * @property int|null $buffer_minutes Rest between visits; null: the clinic's
 * @property int|null $min_notice_minutes null: the clinic's
 * @property int|null $days_ahead How far ahead patients can book (never beyond the clinic's); null: the clinic's
 * @property bool $uses_clinic_hours True: follows the clinic's opening hours unless they have weekly rows of their own; false: their own hours only (none: closed)
 * @property int $position
 */
#[Fillable(['shop_id', 'user_id', 'name', 'specialty', 'bio', 'languages', 'experience_years', 'photo_path', 'show_on_booking_page', 'phone', 'color', 'is_active', 'accepts_bookings', 'daily_limit', 'slot_step_minutes', 'buffer_minutes', 'min_notice_minutes', 'days_ahead', 'uses_clinic_hours', 'position'])]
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
        'uses_clinic_hours' => true,
        'show_on_booking_page' => true,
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
            'slot_step_minutes' => 'integer',
            'buffer_minutes' => 'integer',
            'min_notice_minutes' => 'integer',
            'days_ahead' => 'integer',
            'uses_clinic_hours' => 'boolean',
            'languages' => 'array',
            'experience_years' => 'integer',
            'show_on_booking_page' => 'boolean',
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
        return $this->belongsToMany(Service::class, 'doctor_service')->withPivot('duration_minutes', 'price', 'note');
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
     * Whether patients can see and book the doctor on the clinic's booking page.
     */
    public function isPublic(): bool
    {
        return $this->is_active && $this->accepts_bookings && $this->show_on_booking_page;
    }

    /**
     * The profile as the team's pages show it.
     *
     * @return array{bio: string|null, languages: list<string>, experienceYears: int|null, showOnBookingPage: bool, photoUrl: string|null}
     */
    public function profileForPage(): array
    {
        return [
            'bio' => $this->bio,
            'languages' => array_values($this->languages ?? []),
            'experienceYears' => $this->experience_years,
            'showOnBookingPage' => $this->show_on_booking_page,
            'photoUrl' => $this->photo_path !== null ? route('doctors.photo', $this).'?v='.md5($this->photo_path) : null,
        ];
    }

    /**
     * What the service costs with this doctor today (null: on request). A sale holds for every doctor, so it beats a
     * higher price of their own.
     */
    public function priceFor(Service $service): ?int
    {
        $regular = $this->regularPriceFor($service);

        return $service->isOnSale() ? min($service->sale_price, $regular) : $regular;
    }

    /**
     * The price before any sale: the doctor's own if one is set, else the service's.
     */
    public function regularPriceFor(Service $service): ?int
    {
        $own = $this->services->firstWhere('id', $service->id)?->pivot->price;

        return $own !== null ? (int) $own : $service->price;
    }

    /**
     * The price struck through next to priceFor(); null when the service is not on sale.
     */
    public function wasPriceFor(Service $service): ?int
    {
        return $service->isOnSale() && $this->regularPriceFor($service) > $this->priceFor($service) ? $this->regularPriceFor($service) : null;
    }

    /**
     * The doctor's own note on the service ("includes X-ray"), if any.
     */
    public function noteFor(Service $service): ?string
    {
        $note = $this->services->firstWhere('id', $service->id)?->pivot->note;

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }

    /**
     * How long the service takes with this doctor: their own time, else the service's.
     */
    public function durationFor(Service $service): int
    {
        return (int) ($this->services->firstWhere('id', $service->id)?->pivot->duration_minutes ?? $service->duration_minutes);
    }
}
