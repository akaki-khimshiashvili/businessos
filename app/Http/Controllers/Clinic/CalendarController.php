<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentStatus;
use App\Enums\BookingAudience;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Events\AppointmentUpdated;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Service;
use App\Models\Shop;
use App\Models\SlotHold;
use App\Models\TimeOff;
use App\Services\Account\SetupGuide;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\AppointmentPresenter;
use App\Services\Booking\AssistantBookingReport;
use App\Services\Booking\ClinicSchedule;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\Slot;
use App\Services\Booking\SlotFinder;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\LiveProp;
use Inertia\Response;

/**
 * A clinic's calendar (its home screen) and one service's free times across doctors.
 */
class CalendarController extends Controller
{
    private const PAGE_DAYS = 7;

    public function __construct(private CurrentShop $currentShop, private SlotFinder $slots, private AppointmentPresenter $presenter, private AssistantBookingReport $assistantReport) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Appointment::class);

        $shop = $this->currentShop->get();
        $isDoctor = $this->currentShop->role() === ShopRole::Doctor;
        $myDoctorId = Doctor::query()->where('user_id', $request->user()->id)->value('id');
        $canBookOwn = $isDoctor && $myDoctorId !== null && $this->currentShop->allows(StaffPermission::OwnVisits);
        $canHandover = $isDoctor && $myDoctorId !== null && $this->currentShop->allows(StaffPermission::Handover);
        $mine = $isDoctor || ($request->boolean('mine') && $myDoctorId !== null);
        // Without one in the address, what this browser last looked at: the first answer then already holds what the screen
        // shows, instead of one day now and the week a moment later.
        $view = ($request->query('view') ?? $request->cookie('calendar_view')) === 'week' ? 'week' : 'day';
        $open = $request->integer('appointment') ?: null;
        $open = $open !== null ? Appointment::query()->find($open) : null;
        $open = $open !== null && $request->user()->can('view', $open) ? $open : null;
        $date = $this->date($request->query('date')) ?? ($open !== null ? ClinicTime::date($shop, $open->starts_at) : ClinicTime::today($shop));

        $monday = CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
        $week = ClinicTime::dates($monday, ClinicTime::addDays($monday, 6));
        $shown = $view === 'week' ? $week : [$date];
        $schedule = ClinicSchedule::load($shop, $week[0], $week[6]);

        $appointments = Appointment::query()
            ->with('originalDoctor:id,name')
            ->where('status', '!=', AppointmentStatus::Cancelled)
            ->where('starts_at', '>=', ClinicTime::at($shop, $week[0]))
            ->where('starts_at', '<', ClinicTime::at($shop, ClinicTime::addDays($week[6], 1)))
            ->when($mine, fn ($query) => $query->where('doctor_id', (int) $myDoctorId))
            ->orderBy('starts_at')
            ->get();
        $visible = $appointments->filter(fn (Appointment $one): bool => in_array(ClinicTime::date($shop, $one->starts_at), $shown, true))->values();
        $withVisits = $visible->pluck('doctor_id')->unique();

        $doctors = $schedule->doctors()
            ->filter(fn (Doctor $doctor): bool => (! $mine || $doctor->id === $myDoctorId) && ($doctor->is_active || $withVisits->contains($doctor->id)))
            ->values();

        return Inertia::render('Calendar/Index', [
            // The page's subscription to visit changes; the page reloads its own props when one arrives (lib/liveVisits).
            'liveVersion' => $this->liveVisits($shop),
            'date' => $date,
            'today' => ClinicTime::today($shop),
            'closesAt' => $this->closesAt($shop),
            'view' => $view,
            'mine' => $mine,
            'myDoctorId' => $myDoctorId,
            'openAppointmentId' => $open?->id,
            // "New visit" on a patient's page: the form opens with who it is for.
            'prefillPatient' => $isDoctor ? null : $this->prefillPatient($request),
            'days' => $this->week($schedule, $doctors, $appointments, $week),
            'doctors' => $doctors->map(fn (Doctor $doctor): array => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialty' => $doctor->specialty,
                'color' => $doctor->color,
                'isActive' => $doctor->is_active,
                'isMe' => $doctor->id === $myDoctorId,
                'shifts' => collect($shown)->mapWithKeys(fn (string $day): array => [$day => array_map(
                    fn (array $shift): array => ['start' => ClinicTime::local($shop, $shift[0])->format('H:i'), 'end' => ClinicTime::local($shop, $shift[1])->format('H:i')],
                    $schedule->shifts($doctor, $day),
                )])->all(),
            ])->all(),
            'appointments' => $visible->map(fn (Appointment $one): array => $this->presenter->summary($one, $shop))->all(),
            'timeOff' => $this->timeOff($schedule, $doctors, $shown),
            'holds' => $this->holds($schedule, $doctors, $shown),
            'grid' => $this->grid($schedule, $doctors, $visible, $shown),
            'attention' => $isDoctor ? null : $this->attention($shop),
            'assistant' => $isDoctor ? null : $this->assistantReport->for($shop),
            'checklist' => $isDoctor ? null : $this->checklist($schedule),
            'setup' => fn (): ?array => $this->currentShop->isOwner() ? app(SetupGuide::class)->progress($shop) : null,
            'services' => $isDoctor && ! $canBookOwn && ! $canHandover ? [] : Service::query()->where('is_active', true)->with('doctors')
                // A doctor is offered the services they themselves give, and no prices.
                ->when($isDoctor, fn ($query) => $query->whereHas('doctors', fn ($doctors) => $doctors->whereKey($myDoctorId)))
                ->orderBy('name')->get()->map(fn (Service $service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'category' => $service->category,
                    'price' => $isDoctor ? null : $service->currentPrice(),
                    'duration' => $service->duration_minutes,
                    'doctors' => $service->doctors->where('is_active', true)->map(fn (Doctor $doctor): array => [
                        'id' => $doctor->id,
                        'duration' => (int) ($doctor->pivot->duration_minutes ?? $service->duration_minutes),
                    ])->values()->all(),
                ])->all(),
            // Everyone a visit can be booked with, also when only one's own column is shown.
            // A doctor is offered every colleague when they may hand visits over (a new visit is always their own: the
            // calendar page narrows the list), else only themselves.
            'bookable' => $isDoctor && ! $canBookOwn && ! $canHandover ? [] : $schedule->doctors()->where('is_active', true)
                ->when($isDoctor && ! $canHandover, fn ($doctors) => $doctors->where('id', $myDoctorId))
                ->values()
                ->map(fn (Doctor $doctor): array => ['id' => $doctor->id, 'name' => $doctor->name, 'color' => $doctor->color])->all(),
            'rules' => ['slotStep' => $schedule->rules->slotStep, 'buffer' => $schedule->rules->buffer],
            // Not "can": that name would overwrite the shared abilities the navigation reads.
            'abilities' => [
                'book' => $request->user()->can('create', Appointment::class) && (! $isDoctor || $canBookOwn),
                'handover' => $isDoctor && $canHandover,
                'manageDoctors' => $request->user()->can('viewAny', Doctor::class),
                'manageTimeOff' => ! $isDoctor || $myDoctorId !== null,
                'closeClinic' => $request->user()->can('create', [TimeOff::class, null]),
            ],
        ]);
    }

    public function service(Request $request, Service $service): Response
    {
        Gate::authorize('create', Appointment::class);

        $shop = $this->currentShop->get();
        $today = ClinicTime::today($shop);
        $rules = ClinicSchedule::load($shop, $today, $today)->rules;
        $last = ClinicTime::addDays($today, $rules->daysAhead);
        $pages = (int) ceil(($rules->daysAhead + 1) / self::PAGE_DAYS);
        $page = max(1, min($pages, $request->integer('page', 1)));
        $from = ClinicTime::addDays($today, ($page - 1) * self::PAGE_DAYS);
        $dates = ClinicTime::dates($from, min(ClinicTime::addDays($from, self::PAGE_DAYS - 1), $last));
        $schedule = ClinicSchedule::load($shop, $today, $last);
        $doctors = $schedule->doctors()->filter(fn (Doctor $doctor): bool => $doctor->is_active && $doctor->offers($service))->values();
        $selectedDoctor = $doctors->firstWhere('id', $request->integer('doctor'));
        $selectedDate = $this->date($request->query('date'));
        $time = fn (Slot $slot): string => ClinicTime::local($shop, $slot->start)->format('H:i');

        return Inertia::render('Services/Calendar', [
            'liveVersion' => $this->liveVisits($shop),
            'service' => [
                'id' => $service->id,
                'name' => $service->name,
                'price' => $service->currentPrice(),
                'wasPrice' => $service->isOnSale() ? $service->price : null,
                'priceFrom' => $service->price_from,
                'duration' => $service->duration_minutes,
            ],
            'today' => $today,
            'page' => $page,
            'pages' => $pages,
            'windowDays' => $rules->daysAhead + 1,
            'days' => array_map(fn (string $date): array => $this->day($date), $dates),
            'doctors' => $doctors->map(fn (Doctor $doctor): array => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'specialty' => $doctor->specialty,
                'color' => $doctor->color,
                'duration' => $doctor->durationFor($service),
                'cells' => array_map(function (string $date) use ($schedule, $service, $doctor): array {
                    $booked = $schedule->visits($doctor->id, $date);
                    $work = $this->workMinutes($schedule, $doctor, $date);

                    return [
                        'date' => $date,
                        'free' => count($this->slots->slots($schedule, $service, $doctor, $date, BookingAudience::Staff)),
                        'booked' => count($booked),
                        'load' => $work > 0 ? min(1, round($this->minutes($booked) / $work, 2)) : 0,
                        'working' => $work > 0,
                    ];
                }, $dates),
            ])->all(),
            'best' => array_map(fn (Slot $slot): array => [
                'doctorId' => $slot->doctorId,
                ...$this->day(ClinicTime::date($shop, $slot->start)),
                'time' => $time($slot),
            ], collect($this->slots->best($schedule, $service, $today, $last, BookingAudience::Staff))
                // The best ones were picked above; they are read as a timetable.
                ->sortBy(fn (Slot $slot): int => $slot->start->getTimestamp())->values()->all()),
            'selected' => $selectedDoctor !== null && $selectedDate !== null && $selectedDate >= $today && $selectedDate <= $last ? [
                'doctorId' => $selectedDoctor->id,
                ...$this->day($selectedDate),
                'slots' => array_map(
                    fn (Slot $slot): array => ['time' => $time($slot), 'touching' => $slot->touching],
                    $this->slots->slots($schedule, $service, $selectedDoctor, $selectedDate, BookingAudience::Staff),
                ),
            ] : null,
        ]);
    }

    /**
     * @return array{id: int, name: string, phone: string|null}|null
     */
    private function prefillPatient(Request $request): ?array
    {
        $id = $request->integer('customer');
        $customer = $id > 0 && $request->user()->can('create', Appointment::class) ? Customer::query()->find($id) : null;

        return $customer !== null ? ['id' => $customer->id, 'name' => $customer->name, 'phone' => PhoneNormalizer::format($customer->phone)] : null;
    }

    /**
     * When today's work ends: the clinic's own closing time, else (it is closed today or has no hours) the last doctor's.
     * Null when nobody works today.
     */
    private function closesAt(Shop $shop): ?string
    {
        $today = ClinicTime::today($shop);
        $schedule = ClinicSchedule::load($shop, $today, $today);
        $weekday = CarbonImmutable::parse($today, 'UTC')->dayOfWeekIso;
        $clinic = collect($schedule->rules->hours)->where('weekday', $weekday)->max('end');

        return $clinic ?? $schedule->doctors()->where('is_active', true)
            ->flatMap(fn (Doctor $doctor): array => array_map(fn (array $shift): string => ClinicTime::local($shop, $shift[1])->format('H:i'), $schedule->shifts($doctor, $today)))
            ->max();
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    /**
     * Named here: browsers' Intl often lacks Georgian month names.
     *
     * @return array{date: string, weekday: string, day: int, label: string}
     */
    private function day(string $date): array
    {
        $day = CarbonImmutable::parse($date)->locale(app()->getLocale());

        return ['date' => $date, 'weekday' => $day->translatedFormat('D'), 'day' => $day->day, 'label' => $day->translatedFormat('j F')];
    }

    /**
     * @param  array<int|string, array{start: CarbonImmutable, end: CarbonImmutable}>  $visits
     */
    private function minutes(array $visits): int
    {
        return (int) array_sum(array_map(fn (array $visit): float => $visit['start']->diffInMinutes($visit['end'], true), $visits));
    }

    /**
     * Working minutes of a doctor's day, time off taken out.
     */
    private function workMinutes(ClinicSchedule $schedule, Doctor $doctor, string $date): int
    {
        $total = 0;

        foreach ($schedule->shifts($doctor, $date) as [$opens, $closes]) {
            $minutes = $opens->diffInMinutes($closes, true);

            foreach ($schedule->timeOffBetween($opens, $closes) as $off) {
                if ($off->doctor_id === null || $off->doctor_id === $doctor->id) {
                    $minutes -= max($opens, CarbonImmutable::instance($off->starts_at))->diffInMinutes(min($closes, CarbonImmutable::instance($off->ends_at)), true);
                }
            }

            $total += max(0, (int) $minutes);
        }

        return $total;
    }

    /**
     * The week strip: how full each day is.
     *
     * @param  Collection<int, Doctor>  $doctors
     * @param  Collection<int, Appointment>  $appointments
     * @param  list<string>  $week
     * @return list<array<string, mixed>>
     */
    private function week(ClinicSchedule $schedule, Collection $doctors, Collection $appointments, array $week): array
    {
        return array_map(function (string $date) use ($schedule, $doctors, $appointments): array {
            $work = (int) $doctors->sum(fn (Doctor $doctor): int => $this->workMinutes($schedule, $doctor, $date));
            $day = $appointments->filter(fn (Appointment $one): bool => ClinicTime::date($schedule->shop, $one->starts_at) === $date && $one->status->takesTime());
            $booked = (int) $day->sum(fn (Appointment $one): int => $one->durationMinutes());

            return [
                ...$this->day($date),
                'count' => $day->count(),
                'load' => $work > 0 ? min(1, round($booked / $work, 2)) : 0,
                'closed' => $work === 0,
            ];
        }, $week);
    }

    /**
     * Times a person on the team is holding while they talk to a patient.
     *
     * @param  Collection<int, Doctor>  $doctors
     * @param  list<string>  $dates
     * @return list<array{id: int, doctorId: int, date: string, start: string, end: string, by: string, mine: bool, ref: string, reserved: bool, label: string|null, until: string, expiresAt: int, appointmentId: int|null}>
     */
    private function holds(ClinicSchedule $schedule, Collection $doctors, array $dates): array
    {
        $shop = $schedule->shop;

        return collect($schedule->holds())
            ->filter(fn (array $hold): bool => $doctors->contains('id', $hold['doctorId']) && in_array(ClinicTime::date($shop, $hold['start']), $dates, true))
            ->map(fn (array $hold): array => [
                'id' => $hold['id'],
                'doctorId' => $hold['doctorId'],
                'date' => ClinicTime::date($shop, $hold['start']),
                'start' => ClinicTime::local($shop, $hold['start'])->format('H:i'),
                'end' => ClinicTime::local($shop, $hold['end'])->format('H:i'),
                'by' => $hold['by'],
                'mine' => $hold['mine'],
                'ref' => $hold['ref'],
                'reserved' => str_starts_with($hold['ref'], SlotHold::RESERVED_PREFIX),
                'label' => $hold['label'],
                'until' => ClinicTime::local($shop, $hold['until'])->format('H:i'),
                'expiresAt' => $hold['until']->getTimestamp(),
                'appointmentId' => $hold['appointmentId'],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Doctor>  $doctors
     * @param  list<string>  $dates
     * @return list<array<string, mixed>>
     */
    private function timeOff(ClinicSchedule $schedule, Collection $doctors, array $dates): array
    {
        $shop = $schedule->shop;
        $blocks = [];

        foreach ($dates as $date) {
            $opens = ClinicTime::at($shop, $date);
            $closes = ClinicTime::at($shop, ClinicTime::addDays($date, 1));

            foreach ($schedule->timeOffBetween($opens, $closes) as $off) {
                if ($off->doctor_id !== null && ! $doctors->contains('id', $off->doctor_id)) {
                    continue;
                }

                $allDay = $off->starts_at->lte($opens) && $off->ends_at->gte($closes);

                $blocks[] = [
                    'id' => $off->id,
                    'doctorId' => $off->doctor_id,
                    'reason' => $off->reason->value,
                    'reasonLabel' => __($off->reason->label()),
                    'note' => $off->note,
                    'date' => $date,
                    'start' => $off->starts_at->lte($opens) ? '00:00' : ClinicTime::local($shop, $off->starts_at)->format('H:i'),
                    'end' => $off->ends_at->gte($closes) ? '24:00' : ClinicTime::local($shop, $off->ends_at)->format('H:i'),
                    'allDay' => $allDay,
                ];
            }
        }

        return $blocks;
    }

    /**
     * The hours the time grid should span.
     *
     * @param  Collection<int, Doctor>  $doctors
     * @param  Collection<int, Appointment>  $appointments
     * @param  list<string>  $dates
     * @return array{start: string, end: string}
     */
    private function grid(ClinicSchedule $schedule, Collection $doctors, Collection $appointments, array $dates): array
    {
        $starts = [];
        $ends = [];
        $shop = $schedule->shop;

        foreach ($dates as $date) {
            foreach ($doctors as $doctor) {
                foreach ($schedule->shifts($doctor, $date) as [$opens, $closes]) {
                    $starts[] = ClinicTime::local($shop, $opens)->format('H:i');
                    $ends[] = ClinicTime::local($shop, $closes)->format('H:i');
                }
            }
        }

        foreach ($appointments as $one) {
            $starts[] = ClinicTime::local($shop, $one->starts_at)->format('H:i');
            $ends[] = ClinicTime::local($shop, $one->ends_at)->format('H:i');
        }

        return ['start' => $starts === [] ? '09:00' : min($starts), 'end' => $ends === [] ? '18:00' : max($ends)];
    }

    /**
     * @return array{count: int, items: list<array<string, mixed>>}
     */
    private function attention(Shop $shop): array
    {
        $query = Appointment::query()
            ->whereNotNull('attention')
            ->whereIn('status', AppointmentStatus::upcoming())
            ->where('starts_at', '>=', now());

        return [
            'count' => (clone $query)->count(),
            'items' => $query->with('originalDoctor:id,name')->orderBy('starts_at')->limit(50)->get()
                ->map(fn (Appointment $one): array => $this->presenter->summary($one, $shop))->all(),
        ];
    }

    /**
     * What is still missing before the calendar is any use.
     *
     * @return array{hours: bool, doctors: bool, services: bool, hasServices: bool, unassigned: list<string>, done: bool}
     */
    private function checklist(ClinicSchedule $schedule): array
    {
        $unassigned = Service::query()
            ->where('is_active', true)
            ->whereDoesntHave('doctors', fn ($query) => $query->where('is_active', true))
            ->orderBy('name')
            ->pluck('name')
            ->all();
        $steps = [
            'hours' => $schedule->rules->hasHours(),
            'doctors' => $schedule->doctors()->contains('is_active', true),
            'services' => $unassigned === [] && Service::query()->where('is_active', true)->exists(),
        ];

        return [...$steps, 'hasServices' => Service::query()->where('is_active', true)->exists(), 'unassigned' => $unassigned, 'done' => ! in_array(false, $steps, true)];
    }

    private function liveVisits(Shop $shop): LiveProp
    {
        return Inertia::live(fn (): int => 0, on: AppointmentUpdated::BROADCAST_NAME, channel: new PrivateChannel(AppointmentUpdated::channelName($shop->id)));
    }
}
