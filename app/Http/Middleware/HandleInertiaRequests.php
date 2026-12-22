<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use App\Enums\ShopType;
use App\Enums\StaffPermission;
use App\Models\ChatConversation;
use App\Models\Doctor;
use App\Models\OpsAlert;
use App\Models\Scopes\ShopScope;
use App\Models\SupportRequest;
use App\Notifications\ShopNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Billing\FlittClient;
use App\Services\Booking\DailyGreeting;
use App\Services\Catalog\OptionLists;
use App\Services\Help\AppAssistant;
use App\Services\Notifications\NotificationPresenter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /** @var array<string, array<string, string>> */
    private static array $translations = [];

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $currentShop = app(CurrentShop::class);
        $user = $request->user();
        $shop = $currentShop->get();
        $isOwner = $currentShop->isOwner();

        return [
            ...parent::share($request),
            'app' => [
                'name' => config('app.name'),
                'locale' => app()->getLocale(),
                'locales' => Locale::values(),
            ],
            // Switches from config/features.php, so the pages can hide what is off.
            'features' => ['deliveryServices' => (bool) config('features.delivery_services')],
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'locale' => $user->locale,
                    'theme' => $user->theme->value,
                    'emailVerified' => $user->hasVerifiedEmail(),
                    'isAdmin' => $user->is_admin,
                ],
            ],
            // Signed in to the admin console (its own guard); only shared on console pages.
            'admin' => $request->is('admin', 'admin/*') ? fn (): ?array => ($admin = Auth::guard('admin')->user()) === null ? null : [
                'name' => $admin->name,
                'email' => $admin->email,
                'environment' => app()->environment(),
                'openAlerts' => OpsAlert::query()->whereNull('resolved_at')->count(),
                'newRequests' => SupportRequest::withoutGlobalScope(ShopScope::class)->whereIn('status', ['new', 'in_progress'])->where('awaiting_reply', true)->count(),
                'testPayments' => (string) config('services.flitt.merchant_id') === FlittClient::TEST_MERCHANT_ID,
            ] : null,
            'shop' => $shop === null ? null : [
                'id' => $shop->id,
                'name' => $shop->name,
                'role' => $currentShop->role()?->value,
                // The signed-in person's own doctor row in a clinic (a doctor, or an owner who also treats).
                'doctorId' => $shop->hasBookings() && $user !== null ? Doctor::query()->where('user_id', $user->id)->value('id') : null,
                // An online shop, a clinic or an AI responder: the last two have services and no orders, catalog or website.
                'businessType' => $shop->business_type->value,
                // What an appointments business does (barbershop, salon...): null for every other business.
                'appointmentKind' => $shop->isAppointments() ? $shop->appointmentKind()->value : null,
                // Where the shop sells: Georgia-only screens and every money amount follow these.
                'country' => $shop->country,
                'isGeorgian' => $shop->isGeorgian(),
                'currency' => $shop->currency()->value,
                'timezone' => $shop->timezone(),
            ],
            // Whether the in-app assistant can be asked (the chat button).
            'assistant' => $shop !== null && app(AppAssistant::class)->available(),
            // What a product's options are called in this shop, so every screen says "Size" or "Volume" alike.
            'catalog' => $shop === null || ! $shop->isShop() ? null : fn (): array => [
                'type' => $shop->type()->value,
                'options' => $shop->optionLabels(),
                'quickValues' => array_values(array_unique(array_merge(...array_map(fn (ShopType $kind): array => OptionLists::localize($kind->quickValues(), $shop), $shop->kinds())))),
                // One row of one-tap values per kind the shop sells (clothes sizes, shoe sizes), named so the form can tell them apart.
                'quickGroups' => array_values(array_filter(
                    array_map(fn (ShopType $kind): array => ['label' => __($kind->label()), 'values' => OptionLists::localize($kind->quickValues(), $shop)], $shop->kinds()),
                    fn (array $group): bool => $group['values'] !== [],
                )),
            ],
            'can' => [
                'manageShop' => $isOwner,
                'manageTeam' => $isOwner,
                // What this person may do (Team → their switches); owners may do everything. A clinic or responder has no shop-only
                // sections, so for them nobody "may": every screen and link that asks hides itself (a clinic keeps Money, a responder
                // Posts and Customers).
                'viewFinancials' => $shop !== null && ! $shop->isResponder() && $currentShop->allows(StaffPermission::Money),
                ...collect(StaffPermission::cases())->mapWithKeys(fn (StaffPermission $permission): array => [
                    $permission->value => $shop !== null && $permission->existsFor($shop) && ($shop->isShop() || $permission->appliesToClinic() || ($shop->isResponder() && in_array($permission, [StaffPermission::Posts, StaffPermission::Customers], true))) && $currentShop->allows($permission),
                ])->all(),
            ],
            // Buyer chats still waiting to be handled: a badge on the Chats shortcut, so they are never out of sight on phones.
            // Chats the AI assistant is answering are not waiting for anyone.
            'openChats' => $shop === null || ! $currentShop->allows(StaffPermission::Chats) ? null
                : fn (): int => ChatConversation::query()->waitingForTeam($shop->aiRepliesEnabled())->count(),
            // The free trial, for the owner's banner: days and AI replies left, or that it ended. Null once a plan is bought.
            'trial' => $shop === null || ! $isOwner || $shop->trial() === null ? null : fn (): array => [
                'plan' => __($shop->trialPlan()->label()),
                'daysLeft' => $shop->isOnTrial() ? max(1, (int) ceil(now()->diffInDays($shop->trialEndsAt()))) : 0,
                'repliesLeft' => max(0, $shop->aiRepliesPerMonth() - app(AssistantAllowance::class)->used($shop)),
                'ended' => $shop->trialHasEnded(),
            ],
            // A clinic doctor's good-morning card, once a day (null otherwise, or when already seen).
            'greeting' => $shop === null || $currentShop->membership() === null || ! $currentShop->isClinicDoctor() ? null
                : fn (): ?array => app(DailyGreeting::class)->for($shop, $currentShop->membership()),
            'notifications' => $user === null || $shop === null ? null : Inertia::live(
                fn (): array => app(NotificationPresenter::class)->feed($user, $shop),
                on: ShopNotification::BROADCAST_NAME,
                // Laravel's default notification channel for a user (authorized in routes/channels.php).
                channel: new PrivateChannel('App.Models.User.'.$user->id),
            ),
            // The whole dictionary (~160 KB) travels once: the browser keeps it, and later visits skip it.
            // Keyed by language, so switching language fetches the other one.
            'translations' => Inertia::once(fn (): array => $this->translations(app()->getLocale()))->as('translations.'.app()->getLocale()),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function translations(string $locale): array
    {
        if (! isset(self::$translations[$locale])) {
            $path = lang_path("{$locale}.json");
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
            self::$translations[$locale] = is_array($decoded) ? $decoded : [];
        }

        return self::$translations[$locale];
    }
}
