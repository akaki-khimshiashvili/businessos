<?php

namespace App\Http\Controllers\Clinic;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\SaveBookingSettingsRequest;
use App\Models\ShopWebsite;
use App\Models\TimeOff;
use App\Services\Booking\BookingLink;
use App\Services\Booking\BookingPagePublisher;
use App\Services\Booking\BookingSlug;
use App\Services\Booking\ClinicTime;
use App\Services\Booking\ScheduleReview;
use App\Services\Website\ClinicWebsitePanel;
use App\Support\BookingRules;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * How the clinic takes bookings, its opening hours and holidays.
 */
class BookingSettingsController extends Controller
{
    public function __construct(private CurrentShop $currentShop, private BookingSlug $slugs, private BookingPagePublisher $pages) {}

    public function edit(Request $request, ClinicWebsitePanel $panel): Response
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $rules = BookingRules::for($shop);

        return Inertia::render('Booking/Settings', [
            'rules' => $rules->toArray(),
            // Text messages are for Georgian mobile numbers, so only Georgian shops are offered them.
            'sms' => ['available' => $shop->isGeorgian(), 'monthlyLimit' => $shop->plan()->smsPerMonth()],
            'clinicWebsite' => $panel->props($shop, $request->user()?->can('manage', ShopWebsite::class) ?? false),
            'today' => ClinicTime::today($shop),
            'page' => [
                'enabled' => $shop->booking_page_enabled,
                'slug' => $shop->booking_slug,
                'suggestion' => $shop->booking_slug ?? $this->slugs->suggest($shop),
                'url' => BookingLink::for($shop) ?? ($shop->booking_slug !== null ? route('book.show', $shop->booking_slug) : null),
                'base' => url('/book').'/',
            ],
            'holidays' => TimeOff::query()->whereNull('doctor_id')->where('ends_at', '>', now())->orderBy('starts_at')->get()
                ->map(function (TimeOff $off) use ($shop): array {
                    $from = ClinicTime::local($shop, $off->starts_at)->locale(app()->getLocale());
                    // The end is exclusive: whole days end at the next midnight.
                    $to = ClinicTime::local($shop, $off->ends_at->copy()->subSecond())->locale(app()->getLocale());

                    return [
                        'id' => $off->id,
                        'fromDate' => $from->toDateString(),
                        'toDate' => $to->toDateString(),
                        'label' => $from->isSameDay($to) ? $from->translatedFormat('j F') : $from->translatedFormat('j F').' – '.$to->translatedFormat('j F'),
                        'reason' => $off->reason->value,
                        'reasonLabel' => __($off->reason->label()),
                        'note' => $off->note,
                    ];
                }),
            'options' => [
                'slotSteps' => BookingRules::SLOT_STEPS,
                'confirmations' => BookingRules::CONFIRMATIONS,
                'assignments' => BookingRules::ASSIGNMENTS,
                'sickPolicies' => BookingRules::SICK_POLICIES,
                'maxDaysAhead' => BookingRules::MAX_DAYS_AHEAD,
            ],
        ]);
    }

    public function update(SaveBookingSettingsRequest $request, ScheduleReview $review): RedirectResponse
    {
        $shop = $this->currentShop->get();
        $validated = $request->validated();
        $page = array_intersect_key($validated, array_flip(['booking_slug', 'booking_page_enabled']));
        $rules = array_diff_key($validated, $page);

        $this->pages->savePage($shop, $page);
        BookingRules::save($shop, $rules);
        $review->run($request->user());
        Inertia::flash('success', __('Booking settings saved.'));

        return back();
    }

    /**
     * One click to a working booking page (see BookingPagePublisher).
     */
    public function publish(Request $request, BookingPagePublisher $publisher): RedirectResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $publisher->publish($shop, $request->user());
        Inertia::flash('success', __('Your booking page is live.'));

        return back();
    }

    /**
     * Whether an address can be used, as the owner types it.
     */
    public function slug(Request $request): JsonResponse
    {
        $shop = $this->currentShop->get();
        Gate::authorize('update', $shop);

        $slug = $this->slugs->clean((string) $request->query('slug', ''));

        return response()->json(['slug' => $slug, 'problem' => $this->slugs->problem($slug, $shop)]);
    }
}
