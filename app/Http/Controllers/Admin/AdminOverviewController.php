<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Billing\ChargeStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminShopDirectory;
use App\Services\Booking\BookingStats;
use App\Services\Health\HealthMonitor;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The admin panel's first page: the business at a glance (shops, paying shops, revenue) and whether the site is healthy.
 */
class AdminOverviewController extends Controller
{
    public function __invoke(AdminShopDirectory $directory, HealthMonitor $health, BookingStats $bookings): Response
    {
        $checks = $health->checks();
        $paying = Subscription::query()->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue]);

        return Inertia::render('Admin/Overview', [
            'stats' => [
                'shops' => Shop::query()->count(),
                'newShops30d' => Shop::query()->where('created_at', '>=', now()->subDays(30))->count(),
                'users' => User::query()->count(),
                'paying' => (clone $paying)->count(),
                'pastDue' => Subscription::query()->where('status', SubscriptionStatus::PastDue)->count(),
                'expired' => Subscription::query()->where('status', SubscriptionStatus::Expired)->count(),
                'cancelling' => (clone $paying)->where('cancel_at_period_end', true)->count(),
                'mrr' => $directory->mrr(),
                'revenue30d' => AdminPaymentController::sumByCurrency(Payment::query()->where('status', ChargeStatus::Approved)->where('paid_at', '>=', now()->subDays(30))),
                'revenueMonth' => AdminPaymentController::sumByCurrency(Payment::query()->where('status', ChargeStatus::Approved)->where('paid_at', '>=', now()->startOfMonth())),
                'failedPayments30d' => Payment::query()->whereIn('status', [ChargeStatus::Declined, ChargeStatus::Expired])->where('created_at', '>=', now()->subDays(30))->count(),
            ],
            'bookings' => $bookings->acrossShops(),
            'planMix' => (clone $paying)->select('plan', DB::raw('count(*) as total'))->groupBy('plan')->pluck('total', 'plan'),
            'daily' => $this->daily(),
            'recentShops' => $directory->rows(Shop::query()->with(['subscription', 'members.user'])->latest()->limit(6)->get()),
            'recentPayments' => Payment::query()->with('shop:id,name')->latest()->limit(8)->get()->map(fn (Payment $payment): array => AdminPaymentController::row($payment))->all(),
            'health' => [
                'overall' => HealthMonitor::overall($checks),
                'problems' => array_values(array_filter($checks, fn (array $check): bool => in_array($check['status'], ['fail', 'warn'], true))),
                'traffic' => $health->traffic(24)['totals'],
            ],
        ]);
    }

    /**
     * New shops and revenue per day for the last 30 days.
     *
     * @return list<array{date: string, shops: int, revenue: array<string, int>}>
     */
    private function daily(): array
    {
        $from = now()->subDays(29)->startOfDay();
        $shops = Shop::query()->where('created_at', '>=', $from)->selectRaw('date(created_at) as day, count(*) as total')->groupBy('day')->pluck('total', 'day');
        $revenue = Payment::query()->where('status', ChargeStatus::Approved)->where('paid_at', '>=', $from)
            ->selectRaw('date(paid_at) as day, currency, sum(amount) as total')->groupBy('day', 'currency')->get()
            ->groupBy('day')->map(fn ($rows): array => $rows->mapWithKeys(fn ($row): array => [$row->currency => (int) $row->total])->all());

        $days = [];

        for ($day = $from->copy(); $day->lessThanOrEqualTo(now()); $day->addDay()) {
            $key = $day->toDateString();
            $days[] = ['date' => $day->format('j M'), 'shops' => (int) ($shops[$key] ?? 0), 'revenue' => $revenue[$key] ?? []];
        }

        return $days;
    }
}
