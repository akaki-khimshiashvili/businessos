<?php

namespace App\Http\Controllers;

use App\Enums\StaffPermission;
use App\Models\Doctor;
use App\Models\Shop;
use App\Services\Booking\BookingStats;
use App\Services\Money\BookingFinanceReport;
use App\Services\Money\FinanceReport;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Analytics for those allowed to see money. A shop: profit, revenue, channels and cash on delivery. A booking business: the whole business, one doctor or specialist, or the signed-in one's own numbers.
 */
class MoneyController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private BookingStats $stats) {}

    public function index(Request $request, FinanceReport $report, BookingFinanceReport $bookings): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('viewFinancials', $shop);

        if ($shop->hasBookings()) {
            return $this->bookingPage($request, $bookings, $shop, 'business', null);
        }

        [$range, $offset] = $this->period($request);

        return Inertia::render('Money/Index', [
            'report' => $report->build($shop, $range, $offset, CarbonImmutable::now()),
        ]);
    }

    public function doctor(Request $request, Doctor $doctor, BookingFinanceReport $report): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('viewFinancials', $shop);

        return $this->bookingPage($request, $report, $shop, 'doctor', $doctor);
    }

    /**
     * The signed-in doctor or specialist's own numbers; costs and profit only for those who may see money anyway.
     */
    public function mine(Request $request, BookingFinanceReport $report): Response|RedirectResponse
    {
        $shop = $this->currentShop->get();
        $mayViewFinancials = Gate::allows('viewFinancials', $shop);
        $doctor = Doctor::query()->where('user_id', $request->user()->id)->first();

        if ($doctor === null) {
            abort_unless($mayViewFinancials, 404);

            return redirect()->route('money.index');
        }

        abort_unless($mayViewFinancials || $this->currentShop->allows(StaffPermission::OwnMoney), 403);

        return $this->bookingPage($request, $report, $shop, 'mine', $doctor);
    }

    private function bookingPage(Request $request, BookingFinanceReport $report, Shop $shop, string $kind, ?Doctor $doctor): Response
    {
        [$range, $offset] = $this->period($request);
        $withCosts = Gate::allows('viewFinancials', $shop);
        $myDoctorId = Doctor::query()->where('user_id', $request->user()->id)->value('id');
        $myDoctorId = $myDoctorId === null ? null : (int) $myDoctorId;

        return Inertia::render('Money/Bookings', [
            'report' => $report->build($shop, $range, $offset, CarbonImmutable::now(), $doctor, $withCosts, $myDoctorId),
            // Bookings made this week and month: about now, whatever period the report shows.
            'bookings' => $this->stats->for($shop, $doctor),
            'scope' => [
                'kind' => $kind,
                'doctor' => $doctor === null ? null : [
                    'id' => $doctor->id,
                    'name' => $doctor->name,
                    'specialty' => $doctor->specialty,
                    'photoUrl' => $doctor->profileForPage()['photoUrl'],
                ],
            ],
            'people' => $withCosts
                ? Doctor::query()->orderBy('position')->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Doctor $person): array => ['id' => $person->id, 'name' => $person->name, 'isMe' => $person->id === $myDoctorId])->all()
                : [],
        ]);
    }

    /**
     * @return array{0: string, 1: int} The range and how many periods back
     */
    private function period(Request $request): array
    {
        return [
            in_array($request->query('range'), FinanceReport::RANGES, true) ? (string) $request->query('range') : 'month',
            max(0, min(60, $request->integer('offset'))),
        ];
    }
}
