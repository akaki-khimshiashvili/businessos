<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Plan;
use App\Http\Controllers\Controller;
use App\Models\ChannelConnection;
use App\Models\Payment;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\Subscription;
use App\Services\Admin\AdminShopDirectory;
use App\Services\Billing\SubscriptionBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Shops across BusinessOS: who they are, what they pay, how much they use it. Admins can give free days and extra AI
 * chats (for support cases and trials).
 */
class AdminShopController extends Controller
{
    public function __construct(private AdminShopDirectory $directory) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['paying', 'active', 'past_due', 'expired', 'none', 'cancelling'])],
        ]);

        $shops = Shop::query()
            ->with(['subscription', 'members.user'])
            ->when($filters['q'] ?? null, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('name', 'ilike', "%{$term}%")
                ->orWhere('phone', 'ilike', "%{$term}%")
                ->orWhereHas('members.user', fn (Builder $query) => $query->where('email', 'ilike', "%{$term}%"))))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => match ($status) {
                'none' => $query->whereDoesntHave('subscription'),
                'paying' => $query->whereHas('subscription', fn (Builder $query) => $query->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])),
                'cancelling' => $query->whereHas('subscription', fn (Builder $query) => $query->where('cancel_at_period_end', true)->where('status', '!=', SubscriptionStatus::Expired)),
                default => $query->whereHas('subscription', fn (Builder $query) => $query->where('status', $status)),
            })
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Admin/Shops', [
            'shops' => [...$shops->toArray(), 'data' => $this->directory->rows($shops->getCollection())],
            'filters' => ['q' => $filters['q'] ?? null, 'status' => $filters['status'] ?? null],
            'counts' => [
                'all' => Shop::query()->count(),
                'paying' => Subscription::query()->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])->count(),
                'past_due' => Subscription::query()->where('status', SubscriptionStatus::PastDue)->count(),
                'expired' => Subscription::query()->where('status', SubscriptionStatus::Expired)->count(),
                'none' => Shop::query()->whereDoesntHave('subscription')->count(),
            ],
        ]);
    }

    public function show(Shop $shop): Response
    {
        $shop->load(['subscription', 'members.user']);
        [$row] = $this->directory->rows(collect([$shop]));

        return Inertia::render('Admin/ShopShow', [
            'shop' => [
                ...$row,
                'phone' => $shop->phone,
                'address' => $shop->address,
                'type' => $shop->type()->value,
                'aiReplies' => ($shop->settings['ai_replies'] ?? false) === true,
                'aiReplyCredits' => $shop->aiReplyCredits(),
                'customAiReplies' => isset($shop->settings['ai_replies_per_month']) ? (int) $shop->settings['ai_replies_per_month'] : null,
                'planId' => $shop->plan()->value,
            ],
            // Plans whose price is agreed (clinics): staff pick the size when they add the paid days. Empty otherwise.
            'agreedPlans' => array_map(fn (Plan $plan): array => ['id' => $plan->value, 'name' => $plan->label(), 'doctors' => $plan->doctorSeats()], self::agreedPlans($shop)),
            'members' => $shop->members->map(fn (ShopMember $member): array => [
                'name' => $member->user->name,
                'email' => $member->user->email,
                'role' => $member->role->value,
                'verified' => $member->user->hasVerifiedEmail(),
            ])->values()->all(),
            'counts' => $this->directory->counts($shop),
            'channels' => ChannelConnection::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->get()
                ->map(fn (ChannelConnection $connection): array => [
                    'provider' => $connection->provider->value,
                    'name' => $connection->username ?? $connection->name,
                    'status' => $connection->status,
                    'lastError' => $connection->last_error,
                    'demo' => $connection->is_demo,
                ])->all(),
            'payments' => Payment::query()->where('shop_id', $shop->id)->with('shop:id,name')->latest()->limit(30)->get()
                ->map(fn (Payment $payment): array => AdminPaymentController::row($payment))->all(),
            'monthlyOrders' => DB::table('orders')->where('shop_id', $shop->id)->where('created_at', '>=', now()->subMonths(5)->startOfMonth())
                ->selectRaw("to_char(created_at, 'YYYY-MM') as month, count(*) as total")->groupBy('month')->orderBy('month')->pluck('total', 'month'),
        ]);
    }

    /**
     * Adds days to the shop's paid period (starting a subscription on its current plan if it never paid). For a plan
     * whose price is agreed (clinics), "plan" switches the agreed size on and ends the free trial.
     */
    public function extend(Request $request, Shop $shop, SubscriptionBilling $billing): RedirectResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:366'],
            'plan' => ['nullable', Rule::in(array_column(self::agreedPlans($shop), 'value'))],
        ]);
        $days = (int) $validated['days'];
        $plan = Plan::tryFrom((string) ($validated['plan'] ?? ''));

        if ($plan !== null) {
            if ($plan->doctorSeats() !== null && $shop->activeDoctorCount() > $plan->doctorSeats()) {
                throw ValidationException::withMessages(['plan' => "This plan allows {$plan->doctorSeats()} doctors and the clinic has {$shop->activeDoctorCount()} active."]);
            }

            $shop->update(['settings' => [
                ...Shop::withoutTrial($shop->settings ?? []),
                'plan' => $plan->value,
                ...($shop->trial() !== null ? ['ai_usage_from' => now()->toIso8601String()] : []),
            ]]);
        }

        $subscription = $shop->subscription ?? Subscription::query()->create([
            'shop_id' => $shop->id,
            'plan' => $shop->plan(),
            'period' => 'monthly',
            'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => now(),
        ]);

        if ($plan !== null) {
            $subscription->update(['plan' => $plan, 'pending_plan' => null, 'pending_period' => null, 'switch_at' => null]);
        }

        $billing->extend($subscription, $days);
        Log::info('Admin gave free days', ['shop_id' => $shop->id, 'days' => $days, 'plan' => $plan?->value, 'admin' => Auth::guard('admin')->user()?->email]);

        Inertia::flash('success', "{$days} free days added. Paid until {$subscription->refresh()->current_period_ends_at->format('j M Y')}.");

        return back();
    }

    /**
     * Gives the shop extra AI replies (they never expire).
     */
    public function credits(Request $request, Shop $shop): RedirectResponse
    {
        $replies = (int) $request->validate(['replies' => ['required', 'integer', 'min:1', 'max:200000']])['replies'];

        DB::transaction(function () use ($shop, $replies): void {
            $locked = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();
            $locked->update(['settings' => [...($locked->settings ?? []), 'ai_reply_credits' => $locked->aiReplyCredits() + $replies]]);
        });

        Log::info('Admin gave extra AI replies', ['shop_id' => $shop->id, 'replies' => $replies, 'admin' => Auth::guard('admin')->user()?->email]);
        Inertia::flash('success', number_format($replies)." AI replies added to {$shop->name}.");

        return back();
    }

    /**
     * @return list<Plan>
     */
    private static function agreedPlans(Shop $shop): array
    {
        return array_values(array_filter(Plan::forType($shop->business_type), fn (Plan $plan): bool => $plan->isByAgreement()));
    }
}
