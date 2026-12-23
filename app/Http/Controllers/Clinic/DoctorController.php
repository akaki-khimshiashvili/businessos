<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentStatus;
use App\Enums\AuthEventType;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Events\AppointmentUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\InviteDoctorRequest;
use App\Http\Requests\Clinic\InviteSpecialistRequest;
use App\Http\Requests\Clinic\SaveDoctorProfileRequest;
use App\Http\Requests\Clinic\SaveDoctorRequest;
use App\Http\Requests\Clinic\SaveHoursRequest;
use App\Models\Doctor;
use App\Models\Invite;
use App\Models\Service;
use App\Models\ShopMember;
use App\Models\TimeOff;
use App\Models\VisitTotal;
use App\Services\Auth\AuthEventLogger;
use App\Services\Auth\InviteService;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\DoctorPhotos;
use App\Services\Booking\DoctorScheduleSaver;
use App\Services\Booking\ScheduleReview;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DoctorController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ScheduleReview $review) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Doctor::class);

        $shop = $this->currentShop->get();
        $isOwner = $this->currentShop->isOwner();
        // The owner sets what each doctor with a login may do, from the doctor's own sheet.
        $members = $isOwner ? ShopMember::query()->where('shop_id', $shop->id)->where('role', ShopRole::Doctor)->get()->keyBy('user_id') : collect();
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
            'liveVersion' => Inertia::live(fn (): int => 0, on: AppointmentUpdated::BROADCAST_NAME, channel: new PrivateChannel(AppointmentUpdated::channelName($this->currentShop->id() ?? 0))),
            'doctors' => $doctors->map(fn (Doctor $doctor): array => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialty' => $doctor->specialty,
                'phone' => PhoneNormalizer::format($doctor->phone),
                'color' => $doctor->color,
                'isActive' => $doctor->is_active,
                'acceptsBookings' => $doctor->accepts_bookings,
                'dailyLimit' => $doctor->daily_limit,
                'profile' => $doctor->profileForPage(),
                'isMe' => $doctor->user_id === $request->user()->id,
                'services' => $doctor->services->map(fn (Service $service): array => ['id' => $service->id, 'duration' => $service->pivot->duration_minutes, 'price' => $service->pivot->price, 'note' => $service->pivot->note])->values()->all(),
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
                    ! $isOwner => ['status' => $doctor->user !== null ? 'linked' : 'none', 'contact' => null],
                    $doctor->user !== null => [
                        'status' => 'linked',
                        'contact' => $doctor->user->email ?? PhoneNormalizer::format($doctor->user->phone),
                        'memberId' => $members->get($doctor->user_id)?->id,
                        'permissions' => $members->get($doctor->user_id)?->permissionMap(),
                    ],
                    $invites->has($doctor->id) => ['status' => 'invited', 'contact' => $invites[$doctor->id]->email ?? PhoneNormalizer::format($invites[$doctor->id]->phone)],
                    default => ['status' => 'none', 'contact' => null],
                },
                'upcoming' => (int) $doctor->getAttribute('upcoming_count'),
                'needsAttention' => (int) $doctor->getAttribute('attention_count'),
                'canDelete' => (int) $doctor->getAttribute('appointments_count') === 0,
                // A joined specialist is still setting up while they offer no service, or work by hours they have not given.
                'needsSetup' => $doctor->user_id !== null && ($doctor->services->isEmpty() || ($doctor->hours->isEmpty() && ! $doctor->uses_clinic_hours)),
            ])->values(),
            // People invited as specialists who have not joined yet.
            'invitedSpecialists' => $isOwner ? Invite::query()->pending()->where('role', ShopRole::Doctor)->whereNull('doctor_id')->latest('id')->get()->map(fn (Invite $invite): array => [
                'id' => $invite->id,
                'contact' => $invite->email ?? PhoneNormalizer::format($invite->phone),
                'expiresOn' => $invite->expires_at->locale(app()->getLocale())->translatedFormat('j F'),
            ])->values() : [],
            'services' => Service::query()->orderBy('name')->get()->map(fn (Service $service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'category' => $service->category,
                'duration' => $service->duration_minutes,
                'price' => $service->price,
                'salePrice' => $service->isOnSale() ? $service->sale_price : null,
                'priceFrom' => $service->price_from,
                'isActive' => $service->is_active,
            ]),
            'colors' => Doctor::COLORS,
            'clinicHours' => BookingRules::for($shop)->hours,
            'seats' => ['limit' => $this->seatLimit(), 'active' => $doctors->where('is_active', true)->count(), 'invited' => $isOwner ? Invite::query()->pending()->where('role', ShopRole::Doctor)->whereNull('doctor_id')->count() : 0],
            'canAddSelf' => $isOwner && ! $doctors->contains('user_id', $request->user()->id),
            // Reception sees everything; changing it is the owner's, or reception's with "Doctors and services" on.
            'canChange' => $isOwner || $this->currentShop->allows(StaffPermission::ManageDoctors),
            'canManageDoctors' => $isOwner,
            'doctorPermissionList' => $isOwner ? StaffPermission::listFor($shop, doctors: true) : [],
        ]);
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
        Inertia::flash('success', Terms::current()->t('Doctor saved.'));

        return back();
    }

    /**
     * Deactivating keeps the history; coming appointments are flagged for the reassignment plan.
     */
    public function active(Request $request, Doctor $doctor): RedirectResponse
    {
        Gate::authorize('update', $doctor);

        $active = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];

        $this->currentShop->get()->underSeatLock(function () use ($doctor, $active): void {
            if ($active && ! $doctor->is_active) {
                $this->assertSeatFree();
            }

            $doctor->update(['is_active' => $active]);
        });
        $this->review->run($request->user());

        // Switching off the last doctor of an offered service leaves patients unable to book it.
        if (! $active) {
            $orphans = $doctor->services()->where('services.is_active', true)->whereDoesntHave('doctors', fn ($query) => $query->where('doctors.is_active', true))->pluck('name');

            if ($orphans->isNotEmpty()) {
                Inertia::flash('error', Terms::current()->t('No doctor does this now, so patients cannot book it: :services.', ['services' => $orphans->implode(', ')]));
            }
        }

        return back();
    }

    public function destroy(Doctor $doctor): RedirectResponse
    {
        Gate::authorize('delete', $doctor);

        // Also when only the numbers of their old visits are left: Money shows them under this name.
        if ($doctor->appointments()->exists() || VisitTotal::query()->where('doctor_id', $doctor->id)->exists()) {
            throw ValidationException::withMessages(['doctor' => Terms::current()->t('This doctor has appointments. Deactivate them instead.')]);
        }

        DB::transaction(function () use ($doctor): void {
            $this->removeLogin($doctor);
            $doctor->delete();
        });

        Inertia::flash('success', Terms::current()->t('Doctor deleted.'));

        return back();
    }

    /**
     * The doctor's whole week (empty: follow the clinic's hours). Visits that no longer fit need `confirm`.
     */
    public function hours(SaveHoursRequest $request, Doctor $doctor, DoctorScheduleSaver $saver): RedirectResponse
    {
        $hours = array_values((array) $request->validated('hours'));

        $saver->saveWeek($doctor, $hours === [], $hours, [], $request->user(), $request->boolean('confirm'));
        Inertia::flash('success', __('Working hours saved.'));

        return back();
    }

    public function storeDateHours(SaveHoursRequest $request, Doctor $doctor, DoctorScheduleSaver $saver): RedirectResponse
    {
        $saver->saveDate($doctor, $request->validated('date'), array_values((array) $request->validated('ranges')), $request->user(), $request->boolean('confirm'));
        Inertia::flash('success', __('Working hours saved.'));

        return back();
    }

    /**
     * What patients may be told about the doctor. The photo is replaced (the old file deleted) or removed.
     */
    public function profile(SaveDoctorProfileRequest $request, Doctor $doctor, DoctorPhotos $photos): RedirectResponse
    {
        $path = $doctor->photo_path;

        if ($request->hasFile('photo')) {
            try {
                $path = $photos->store((int) $doctor->shop_id, (string) $request->file('photo')?->get());
            } catch (RuntimeException) {
                throw ValidationException::withMessages(['photo' => __('This file is not a photo. Try a JPG or PNG.')]);
            }
        } elseif ($request->boolean('remove_photo')) {
            $path = null;
        }

        $old = $doctor->photo_path;
        $doctor->update([...$request->profileAttributes(), 'photo_path' => $path]);

        if ($old !== null && $old !== $path) {
            $photos->forget($old);
        }

        Inertia::flash('success', __('Profile saved.'));

        return back();
    }

    /**
     * The doctor's photo for the team's own pages.
     */
    public function photo(Doctor $doctor): StreamedResponse
    {
        Gate::authorize('viewPhoto', $doctor);
        abort_if($doctor->photo_path === null || ! Storage::disk(config('filesystems.default'))->exists($doctor->photo_path), 404);

        return Storage::disk(config('filesystems.default'))->response($doctor->photo_path, 'doctor.jpg', ['Cache-Control' => 'private, max-age=3600']);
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
            throw ValidationException::withMessages(['doctor_id' => Terms::current()->t('You are already on the list of doctors.')]);
        }

        if (isset($data['doctor_id'])) {
            Doctor::query()->whereKey($data['doctor_id'])->update(['user_id' => $user->id]);
        } else {
            $this->currentShop->get()->underSeatLock(function () use ($user): void {
                $this->assertSeatFree();
                Doctor::create([
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'color' => Doctor::COLORS[Doctor::query()->count() % count(Doctor::COLORS)],
                    'position' => $this->nextPosition(),
                ]);
            });
        }

        Inertia::flash('success', Terms::current()->t('Doctor saved.'));

        return back();
    }

    public function invite(InviteDoctorRequest $request, Doctor $doctor, InviteService $invites): RedirectResponse
    {
        // A double tap must not cancel the invite that was just sent.
        if (Invite::query()->pending()->where('doctor_id', $doctor->id)->where('created_at', '>=', now()->subSeconds(10))->exists()) {
            throw ValidationException::withMessages(['email' => __('This invite was just sent.')]);
        }

        Invite::query()->pending()->where('doctor_id', $doctor->id)->update(['revoked_at' => now()]);
        $email = $request->validated('email');

        ['url' => $url] = $invites->create(
            $this->currentShop->get(),
            $request->user(),
            $email,
            null,
            ShopRole::Doctor,
            permissions: $request->permissions(),
            doctorId: $doctor->id,
        );

        // The raw link exists only now; hand it to the owner once so they can share it.
        Inertia::flash('inviteUrl', $url);
        Inertia::flash('success', __('Invite sent to :email.', ['email' => $email]));

        return back();
    }

    /**
     * "Invite a specialist": the person gets their own login and calendar; the specialist record appears when they accept.
     */
    public function inviteSpecialist(InviteSpecialistRequest $request, InviteService $invites): RedirectResponse
    {
        $email = $request->validated('email');

        ['url' => $url] = $invites->create(
            $this->currentShop->get(),
            $request->user(),
            $email,
            null,
            ShopRole::Doctor,
            permissions: $request->permissions(),
        );

        // The raw link exists only now; hand it to the owner once so they can share it.
        Inertia::flash('inviteUrl', $url);
        Inertia::flash('success', __('Invite sent to :email.', ['email' => $email]));

        return back();
    }

    public function unlink(Request $request, Doctor $doctor, AuthEventLogger $events): RedirectResponse
    {
        Gate::authorize('manageLogin', $doctor);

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
            throw ValidationException::withMessages(['plan' => Terms::current()->t('Your plan allows :count doctors. Choose a bigger plan to add more.', ['count' => $limit])]);
        }
    }
}
