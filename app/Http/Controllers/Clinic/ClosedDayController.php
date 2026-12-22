<?php

namespace App\Http\Controllers\Clinic;

use App\Enums\AppointmentStatus;
use App\Enums\TimeOffReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\StoreClosedDayRequest;
use App\Models\Appointment;
use App\Models\TimeOff;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\ScheduleReview;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The days this year the whole clinic is closed (holidays, rest days): marked one by one on a year calendar. Each is a
 * whole-day, whole-clinic time off, so booking, the website and the AI assistant already honour it.
 */
class ClosedDayController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private ScheduleReview $review, private AppointmentService $appointments) {}

    /**
     * The year's closed days (whole days, also those inside a longer closure) and how many visits each day has.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('create', [TimeOff::class, null]);

        $shop = $this->currentShop->get();
        $today = ClinicTime::today($shop);
        $year = (int) substr($today, 0, 4);
        $first = ClinicTime::at($shop, "{$year}-01-01");
        $next = ClinicTime::at($shop, ($year + 1).'-01-01');

        $days = [];

        foreach (TimeOff::query()->whereNull('doctor_id')->where('starts_at', '<', $next)->where('ends_at', '>', $first)->orderBy('starts_at')->get() as $off) {
            $from = ClinicTime::date($shop, $off->starts_at);
            $wholeDays = $off->starts_at->equalTo(ClinicTime::at($shop, $from)) && $off->ends_at->equalTo(ClinicTime::at($shop, ClinicTime::date($shop, $off->ends_at)));

            if (! $wholeDays) {
                continue;
            }

            $to = ClinicTime::addDays(ClinicTime::date($shop, $off->ends_at), -1);

            foreach (ClinicTime::dates(max($from, "{$year}-01-01"), min($to, "{$year}-12-31")) as $date) {
                $days[$date] = [
                    'date' => $date,
                    'id' => $off->id,
                    'reason' => $off->reason->value,
                    'note' => $off->note,
                    'from' => $from,
                    'to' => $to,
                ];
            }
        }

        $visits = Appointment::query()
            ->whereIn('status', AppointmentStatus::upcoming())
            ->where('starts_at', '>=', max($first, ClinicTime::at($shop, $today)))
            ->where('starts_at', '<', $next)
            ->pluck('starts_at')
            ->countBy(fn ($start): string => ClinicTime::date($shop, $start));

        return response()->json([
            'year' => $year,
            'today' => $today,
            'days' => array_values($days),
            'visits' => $visits,
        ]);
    }

    public function store(StoreClosedDayRequest $request): RedirectResponse
    {
        $shop = $this->currentShop->get();
        $date = $request->string('date')->toString();

        $start = ClinicTime::at($shop, $date);
        $end = ClinicTime::at($shop, ClinicTime::addDays($date, 1));

        // In the booking's own queue: two taps at the same moment must not leave two closures for one day (opening it would
        // then remove only one), and a visit booked at this moment must not slip onto the day being closed.
        DB::transaction(function () use ($shop, $request, $start, $end): void {
            $this->appointments->waitForTurn($shop);

            if (TimeOff::query()->whereNull('doctor_id')->where('starts_at', '<=', $start)->where('ends_at', '>=', $end)->exists()) {
                throw ValidationException::withMessages(['date' => Terms::current()->t('The clinic is already closed on this day.')]);
            }

            TimeOff::create([
                'doctor_id' => null,
                'reason' => $request->validated('reason') ?? TimeOffReason::Holiday->value,
                'note' => $request->validated('note'),
                'starts_at' => $start,
                'ends_at' => $end,
                'created_by' => $request->user()->id,
            ]);
        });

        $flagged = $this->review->run($request->user());

        Inertia::flash('success', $flagged > 0
            ? trans_choice('{1} Closed day saved. 1 appointment needs attention.|[2,*] Closed day saved. :count appointments need attention.', $flagged, ['count' => $flagged])
            : __('Closed day saved.'));

        // Visits left on a closed day are sorted out right away, as with any time off.
        return $flagged > 0 ? redirect()->route('calendar.index', ['reassign' => 'all']) : back();
    }
}
