<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentStatus;
use App\Enums\AuthEventType;
use App\Enums\ShopRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\InviteDoctorRequest;
use App\Http\Requests\Clinic\SaveDoctorRequest;
use App\Http\Requests\Clinic\SaveHoursRequest;
use App\Models\Doctor;
use App\Models\Invite;
use App\Models\Service;
use App\Models\ShopMember;
use App\Models\TimeOff;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\InviteService;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\ScheduleReview;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DoctorController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ScheduleReview $review) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Doctor::class);

        $shop = $this->currentShop->get();
        $invites = Invite::query()->pending()->whereNotNull('doctor_id')->latest('id')->get()->unique('doctor_id')->keyBy('doctor_id');
        $doctors = Doctor::query()
            ->with([
                'user:id,name,email,phone',
                'services',
                'hours',
                'dateHours' => fn ($query) => $query->where('date', '>=', ClinicTime::today($shop)),
                'timeOff' => fn ($query) => $query->where('ends_at', '>', now())->orderBy('starts_at'),
            ])
            ->withCount([
                'appointments',
                'appointments as upcoming_count' => fn ($query) => $query->whereIn('status', AppointmentStatus::upcoming())->where('starts_at', '>=', now()),
                'appointments as attention_count' => fn ($query) => $query->whereNotNull('attention')->whereIn('status', AppointmentStatus::upcoming())->where('starts_at', '>=', now()),
            ])
            ->orderByDesc('is_active')->orderBy('position')->orderBy('id')
            ->get();

        return Inertia::render('Doctors/Index', [
            'doctors' => $doctors->map(fn (Doctor $doctor): array => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialty' => $doctor->specialty,
                'phone' => PhoneNormalizer::format($doctor->phone),
                'color' => $doctor->color,
                'isActive' => $doctor->is_active,
                'acceptsBookings' => $doctor->accepts_bookings,
                'dailyLimit' => $doctor->daily_limit,
                'isMe' => $doctor->user_id === $request->user()->id,
                'services' => $doctor->services->map(fn (Service $service): array => ['id' => $service->id, 'duration' => $service->pivot->duration_minutes])->values()->all(),
                'hours' => $doctor->hours->map(fn ($row): array => ['weekday' => $row->weekday, 'start' => $row->starts_at, 'end' => $row->ends_at])->values()->all(),
                'dateHours' => $doctor->dateHours->groupBy(fn ($row): string => $row->date->toDateString())->map(fn ($rows, string $date): array => [
                    'date' => $date,
                    'label' => $rows->first()->date->locale(app()->getLocale())->translatedFormat('j F'),
                    'ranges' => $rows->map(fn ($row): array => ['start' => $row->starts_at, 'end' => $row->ends_at])->values()->all(),
                ])->values()->all(),
                'timeOff' => $doctor->timeOff->map(function (TimeOff $off) use ($shop): array {
                    $from = ClinicTime::local($shop, $off->starts_at)->locale(app()->getLocale());
                    // The end is exclusive: whole days end at the next midnight.
                    $to = ClinicTime::local($shop, $off->ends_at->copy()->subSecond())->locale(app()->getLocale());

                    return [
                        'id' => $off->id,
                        'label' => $from->isSameDay($to) ? $from->translatedFormat('j F') : $from->translatedFormat('j F').' – '.$to->translatedFormat('j F'),
                        'reason' => $off->reason->value,
                        'reasonLabel' => __($off->reason->label()),
                        'note' => $off->note,
                    ];
                })->values()->all(),
                'login' => match (true) {
                    $doctor->user !== null => ['status' => 'linked', 'contact' => $doctor->user->email ?? PhoneNormalizer::format($doctor->user->phone)],
                    $invites->has($doctor->id) => ['status' => 'invited', 'contact' => $invites[$doctor->id]->email ?? PhoneNormalizer::format($invites[$doctor->id]->phone)],
                    default => ['status' => 'none', 'contact' => null],
                },
                'upcoming' => (int) $doctor->getAttribute('upcoming_count'),
                'needsAttention' => (int) $doctor->getAttribute('attention_count'),
                'canDelete' => (int) $doctor->getAttribute('appointments_count') === 0,
            ])->values(),
            'services' => Service::query()->orderBy('name')->get()->map(fn (Service $service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'category' => $service->category,
                'duration' => $service->duration_minutes,
                'isActive' => $service->is_active,
            ]),
            'colors' => Doctor::COLORS,
            'clinicHours' => BookingRules::for($shop)->hours,
            'seats' => ['limit' => $this->seatLimit(), 'active' => $doctors->where('is_active', true)->count()],
            'canAddSelf' => ! $doctors->contains('user_id', $request->user()->id),
        ]);
    }

    public function store(SaveDoctorRequest $request): RedirectResponse
    {
        $this->assertSeatFree();

        DB::transaction(function () use ($request): void {
            $doctor = Doctor::create([...$request->doctorAttributes(), 'position' => $this->nextPosition()]);
            $doctor->services()->sync($request->services());
        });

        Inertia::flash('success', __('Doctor saved.'));

        return back();
    }

    public function update(SaveDoctorRequest $request, Doctor $doctor): RedirectResponse
    {
        DB::transaction(function () use ($request, $doctor): void {
            $doctor->update($request->doctorAttributes());

            if ($request->has('services')) {
                $doctor->services()->sync($request->services());
            }
        });

        $this->review->run($request->user());
        Inertia::flash('success', __('Doctor saved.'));

        return back();
    }

    /**
     * Deactivating keeps the history; coming appointments are flagged for the reassignment plan.
     */
    public function active(Request $request, Doctor $doctor): RedirectResponse
    {
        Gate::authorize('update', $doctor);

        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];

        if ($active && ! $doctor->is_active) {
            $this->assertSeatFree();
        }

        $doctor->update(['is_active' => $active]);
        $this->review->run($request->user());

        return back();
    }

    public function destroy(Doctor $doctor): RedirectResponse
    {
        Gate::authorize('delete', $doctor);

        if ($doctor->appointments()->exists()) {
            throw ValidationException::withMessages(['doctor' => __('This doctor has appointments. Deactivate them instead.')]);
        }

        DB::transaction(function () use ($doctor): void {
            $this->removeLogin($doctor);
            $doctor->delete();
        });

        Inertia::flash('success', __('Doctor deleted.'));

        return back();
    }

    public function hours(SaveHoursRequest $request, Doctor $doctor): RedirectResponse
    {
        DB::transaction(function () use ($request, $doctor): void {
            $doctor->hours()->delete();
            $doctor->hours()->createMany(array_map(
                fn (array $row): array => ['weekday' => (int) $row['weekday'], 'starts_at' => $row['start'], 'ends_at' => $row['end']],
                $request->validated('hours'),
            ));
        });

        $this->review->run($request->user());
        Inertia::flash('success', __('Working hours saved.'));

        return back();
    }

    public function storeDateHours(SaveHoursRequest $request, Doctor $doctor): RedirectResponse
    {
        $date = $request->validated('date');

        DB::transaction(function () use ($request, $doctor, $date): void {
            $doctor->dateHours()->where('date', $date)->delete();
            $doctor->dateHours()->createMany(array_map(
                fn (array $row): array => ['date' => $date, 'starts_at' => $row['start'], 'ends_at' => $row['end']],
                $request->validated('ranges'),
            ));
        });

        $this->review->run($request->user());
        Inertia::flash('success', __('Working hours saved.'));

        return back();
    }

    /**
     * "I am a doctor too": the owner gets a doctor of their own, new or one already on the list.
     */
    public function me(Request $request): RedirectResponse
    {
        Gate::authorize('create', Doctor::class);

        $data = $request->validate(['doctor_id' => ['nullable', 'integer', Rule::exists('doctors', 'id')->where('shop_id', $this->currentShop->id())->whereNull('user_id')]]);
        $user = $request->user();

        if (Doctor::query()->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['doctor_id' => __('You are already on the list of doctors.')]);
        }

        if (isset($data['doctor_id'])) {
            Doctor::query()->whereKey($data['doctor_id'])->update(['user_id' => $user->id]);
        } else {
            $this->assertSeatFree();
            Doctor::create([
                'user_id' => $user->id,
                'name' => $user->name,
                'color' => Doctor::COLORS[Doctor::query()->count() % count(Doctor::COLORS)],
                'position' => $this->nextPosition(),
            ]);
        }

        Inertia::flash('success', __('Doctor saved.'));

        return back();
    }

    public function invite(InviteDoctorRequest $request, Doctor $doctor, InviteService $invites): RedirectResponse
    {
        Invite::query()->pending()->where('doctor_id', $doctor->id)->update(['revoked_at' => now()]);
        $email = $request->validated('channel') === 'email' ? $request->validated('email') : null;

        ['url' => $url] = $invites->create(
            $this->currentShop->get(),
            $request->user(),
            $email,
            $email === null ? $request->validated('phone') : null,
            ShopRole::Doctor,
            doctorId: $doctor->id,
        );

        // The raw link exists only now; hand it to the owner once so they can share it.
        Inertia::flash('inviteUrl', $url);
        Inertia::flash('success', $email !== null ? __('Invite sent to :email.', ['email' => $email]) : __('Invite link created. Share it on WhatsApp or Viber.'));

        return back();
    }

    public function unlink(Request $request, Doctor $doctor, AuthEventLogger $events): RedirectResponse
    {
        Gate::authorize('update', $doctor);

        $userId = $doctor->user_id;
        DB::transaction(fn () => $this->removeLogin($doctor));

        if ($userId !== null) {
            $events->log(AuthEventType::MemberRemoved, $request->user(), null, ['user_id' => $userId]);
        }

        Inertia::flash('success', __('Login removed.'));

        return back();
    }

    /**
     * Unlinks the doctor's user, ends a doctor-only membership and cancels open invites.
     */
    private function removeLogin(Doctor $doctor): void
    {
        Invite::query()->pending()->where('doctor_id', $doctor->id)->update(['revoked_at' => now()]);

        if ($doctor->user_id === null) {
            return;
        }

        ShopMember::query()->where('shop_id', $doctor->shop_id)->where('user_id', $doctor->user_id)->where('role', ShopRole::Doctor)->delete();
        $doctor->update(['user_id' => null]);
    }

    private function nextPosition(): int
    {
        return (int) Doctor::query()->max('position') + 1;
    }

    /**
     * The plan's limit on bookable doctors (null: none).
     */
    private function seatLimit(): ?int
    {
        return $this->currentShop->get()->doctorSeats();
    }

    private function assertSeatFree(): void
    {
        $limit = $this->seatLimit();

        if ($limit !== null && Doctor::query()->where('is_active', true)->count() >= $limit) {
            throw ValidationException::withMessages(['plan' => __('Your plan allows :count doctors. Choose a bigger plan to add more.', ['count' => $limit])]);
        }
    }
}
