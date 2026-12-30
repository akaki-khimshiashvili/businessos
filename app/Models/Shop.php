<?php

namespace App\Models;

use App\Enums\AppointmentKind;
use App\Enums\BusinessType;
use App\Enums\Currency;
use App\Enums\MarketingGoal;
use App\Enums\PaymentType;
use App\Enums\Plan;
use App\Enums\ShopFact;
use App\Enums\ShopRole;
use App\Enums\ShopType;
use App\Services\Reports\MorningSummary;
use App\Support\Countries;
use Closure;
use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $city
 * @property string|null $booking_slug The clinic's public booking page: /book/{slug}
 * @property bool $booking_page_enabled
 * @property array<string, mixed>|null $settings
 * @property int $order_seq
 * @property string $country ISO 3166 alpha-2, e.g. "GE"
 * @property string $currency ISO 4217 code of a Currency case
 * @property string $timezone
 * @property BusinessType $business_type
 * @property Carbon|null $created_at
 */
#[Fillable(['name', 'phone', 'address', 'city', 'settings', 'country', 'currency', 'timezone', 'business_type', 'booking_slug', 'booking_page_enabled'])]
class Shop extends Model
{
    /** @use HasFactory<ShopFactory> */
    use HasFactory;

    /**
     * Same as the column defaults, so a shop just created (not yet reloaded) already knows where it sells.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'country' => 'GE',
        'currency' => 'GEL',
        'timezone' => 'Asia/Tbilisi',
        'business_type' => 'shop',
        'booking_page_enabled' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'order_seq' => 'integer',
            'booking_page_enabled' => 'boolean',
            'business_type' => BusinessType::class,
        ];
    }

    /**
     * @return HasMany<ShopMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(ShopMember::class);
    }

    /**
     * Whether the shop paid for a plan whose period has ended unpaid (renewal declined, or cancelled): the AI is off.
     * Shops that never paid have no subscription and are not lapsed.
     */
    public function hasLapsedPlan(): bool
    {
        // Loaded on purpose: this runs on shops that came in a list (e.g. a member's shops), where lazy loading is refused.
        $subscription = $this->loadMissing('subscription')->subscription;

        return $subscription !== null && ! $subscription->givesAi();
    }

    /**
     * The card renewals are charged to; null when none is saved.
     *
     * @return HasOne<SavedCard, $this>
     */
    public function savedCard(): HasOne
    {
        return $this->hasOne(SavedCard::class);
    }

    /**
     * The paid plan at Flitt; null for a shop that never paid.
     *
     * @return HasOne<Subscription, $this>
     */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * People to notify: every member, or only those with the given role, optionally leaving one person out.
     *
     * @return Collection<int, User>
     */
    public function recipients(?ShopRole $role = null, ?int $exceptUserId = null): Collection
    {
        return User::query()
            ->whereHas('memberships', fn (Builder $query) => $query
                ->where('shop_id', $this->id)
                ->when($role !== null, fn (Builder $query) => $query->where('role', $role)))
            ->when($exceptUserId !== null, fn (Builder $query) => $query->whereKeyNot($exceptUserId))
            ->get();
    }

    public function addMember(User $user, ShopRole $role): ShopMember
    {
        return $this->members()->firstOrCreate(['user_id' => $user->id], ['role' => $role]);
    }

    /**
     * A clinic has services instead of products, and no orders, stock or website.
     */
    public function isClinic(): bool
    {
        return $this->business_type === BusinessType::Clinic;
    }

    /**
     * A barbershop, salon, studio or any other appointment business: the clinic's booking engine with everyday wording.
     */
    public function isAppointments(): bool
    {
        return $this->business_type === BusinessType::Appointments;
    }

    /**
     * Runs on the booking engine: a clinic or an appointments business. Use this (not isClinic) for anything about
     * services, specialists, calendars and appointments; isClinic is for medical wording only.
     */
    public function hasBookings(): bool
    {
        return $this->business_type->hasBookings();
    }

    /**
     * What an appointments business does; Other when it never said (and for every other business type).
     */
    public function appointmentKind(): AppointmentKind
    {
        return AppointmentKind::tryFrom((string) ($this->settings['appointment_kind'] ?? '')) ?? AppointmentKind::Other;
    }

    /**
     * An AI responder only answers questions in chats from its services and knowledge: no orders, bookings or products.
     */
    public function isResponder(): bool
    {
        return $this->business_type === BusinessType::Responder;
    }

    /**
     * An online shop: products, stock, orders and payments. Clinics and responders are not.
     */
    public function isShop(): bool
    {
        return $this->business_type === BusinessType::Shop;
    }

    /**
     * Whether the shop sells in Georgia: it gets the Georgia-only features (Georgian couriers, +995 mobiles, Georgian
     * holidays in advice).
     */
    public function isGeorgian(): bool
    {
        return strtoupper($this->country ?? Countries::GEORGIA) === Countries::GEORGIA;
    }

    /**
     * The currency the shop's prices, orders, money reports and plan are in.
     */
    public function currency(): Currency
    {
        return Currency::tryFrom((string) $this->currency) ?? Currency::Gel;
    }

    /**
     * The shop's time zone, falling back to the app's when the stored one is unknown.
     */
    public function timezone(): string
    {
        return in_array($this->timezone, timezone_identifiers_list(), true) ? $this->timezone : (string) config('app.timezone');
    }

    /**
     * The language buyer-facing texts default to when the buyer's own language is unknown.
     */
    public function buyerLanguage(): string
    {
        return $this->isGeorgian() ? 'ka' : 'en';
    }

    /**
     * What the shop sells: detected from its products (see ShopTypeDetector) unless the owner picked it;
     * "something else" while the catalog is empty or mixed.
     */
    public function type(): ShopType
    {
        return ShopType::tryFrom((string) ($this->settings['type'] ?? '')) ?? ShopType::Other;
    }

    /**
     * Every kind of goods the shop sells (dresses and shoes, say): the ones the owner ticked, or the ones its products point to.
     * Always at least the main type; "something else" only when nothing is known.
     *
     * @return list<ShopType>
     */
    public function kinds(): array
    {
        $kinds = array_values(array_filter(
            array_map(fn (mixed $value): ?ShopType => ShopType::tryFrom((string) $value), (array) ($this->settings['types'] ?? [])),
            fn (?ShopType $kind): bool => $kind !== null,
        ));

        return $kinds !== [] ? $kinds : [$this->type()];
    }

    /**
     * What the owner told the marketing advisor: the goal (a MarketingGoal value), the monthly ad budget in GEL and a note.
     *
     * @return array{goal: string|null, budget: int|null, note: string|null}
     */
    public function marketingSettings(): array
    {
        $marketing = (array) ($this->settings['marketing'] ?? []);
        $goal = MarketingGoal::tryFrom((string) ($marketing['goal'] ?? ''))?->value;
        $note = trim((string) ($marketing['note'] ?? ''));

        return [
            'goal' => $goal,
            'budget' => is_numeric($marketing['budget'] ?? null) ? max(0, (int) $marketing['budget']) : null,
            'note' => $note !== '' ? $note : null,
        ];
    }

    /**
     * Automatic answers to comments under posts, as the owner set them (see CommentReplies). Off until they turn it on; only
     * comments written since then are answered. "public" is the short note under the comment, empty for none.
     *
     * @return array{on: bool, since: Carbon|null, greeting: string, public: string, ai: bool}
     */
    public function commentReplies(): array
    {
        $saved = (array) ($this->settings['comment_replies'] ?? []);
        $locale = $this->isGeorgian() ? 'ka' : 'en';

        return [
            'on' => (bool) ($saved['on'] ?? false),
            'since' => is_string($saved['since'] ?? null) ? Carbon::parse($saved['since']) : null,
            'greeting' => (string) ($saved['greeting'] ?? self::commentGreeting($locale)),
            'public' => (string) ($saved['public'] ?? __('We sent you a private message 💌', [], $locale)),
            'ai' => (bool) ($saved['ai'] ?? true),
        ];
    }

    /**
     * Whether buyers who go quiet get one reminder (on until the owner turns it off).
     */
    public function followsUp(): bool
    {
        return ($this->settings['follow_up'] ?? true) === true;
    }

    /**
     * How an answer to a comment starts until the owner writes their own greeting.
     */
    public static function commentGreeting(string $locale): string
    {
        return $locale === 'ka' ? 'გამარჯობა, {სახელი}! 😊' : 'Hello, {name}! 😊';
    }

    /**
     * Whether the AI assistant answers buyers in imported chats (the owner's switch on Connected accounts; off by default).
     */
    public function aiRepliesEnabled(): bool
    {
        // A paid plan that was not renewed stops the AI completely; extra replies bought earlier wait until it is paid again.
        if ($this->hasLapsedPlan()) {
            return false;
        }

        // A shop without any AI replies (no plan replies and no extra ones) has no assistant, whatever the switch says.
        return ($this->settings['ai_replies'] ?? false) === true && ($this->aiRepliesPerMonth() > 0 || $this->aiReplyCredits() > 0);
    }

    /**
     * The plan the running (or ended) free trial gives. A stored plan of the other business type does not count.
     */
    public function trialPlan(): Plan
    {
        $plan = Plan::tryFrom((string) ($this->settings['trial']['plan'] ?? ''));

        return $plan?->businessType() === $this->business_type ? $plan : Plan::trialFor($this->business_type);
    }

    /**
     * The subscription plan: the trial's plan while the free trial runs, otherwise the one bought (the default one
     * until the owner picks).
     */
    public function plan(): Plan
    {
        if ($this->isOnTrial()) {
            return $this->trialPlan();
        }

        $plan = Plan::tryFrom((string) ($this->settings['plan'] ?? ''));

        return $plan?->businessType() === $this->business_type ? $plan : Plan::defaultFor($this->business_type);
    }

    /**
     * The free trial new shops get (see config billing.trial), until a plan is bought: then it is gone. Null for shops
     * that bought a plan, and for shops from before trials.
     *
     * @return array{plan: string, ai_replies: int, started_at: string, ends_at: string, repeat?: bool, reminded?: bool, ended_notified?: bool}|null
     */
    public function trial(): ?array
    {
        $trial = $this->settings['trial'] ?? null;

        return is_array($trial) && isset($trial['ends_at'], $trial['started_at']) ? $trial : null;
    }

    /**
     * Starts the free trial on a new shop. A phone number that already had a shop gets no new trial: its trial is over
     * from the start, so the AI waits for a plan.
     */
    public function startTrial(bool $eligible = true): void
    {
        $now = now();

        $this->update(['settings' => [...($this->settings ?? []), 'trial' => [
            'plan' => Plan::trialFor($this->business_type)->value,
            'ai_replies' => (int) config('businessos.billing.trial.ai_replies'),
            'started_at' => $now->toIso8601String(),
            'ends_at' => ($eligible ? $now->copy()->addDays((int) config('businessos.billing.trial.days')) : $now)->toIso8601String(),
            ...($eligible ? [] : ['repeat' => true]),
        ]]]);
    }

    /**
     * Settings with the trial gone: a plan was bought.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function withoutTrial(array $settings): array
    {
        unset($settings['trial']);

        return $settings;
    }

    public function trialEndsAt(): ?Carbon
    {
        $trial = $this->trial();

        return $trial !== null ? Carbon::parse($trial['ends_at']) : null;
    }

    /**
     * Whether the free trial is running: started, not ended, and no plan bought yet.
     */
    public function isOnTrial(): bool
    {
        return $this->trialEndsAt()?->isFuture() ?? false;
    }

    /**
     * Whether the free trial ended without a plan being bought: the AI waits for a plan, everything else works.
     */
    public function trialHasEnded(): bool
    {
        $endsAt = $this->trialEndsAt();

        return $endsAt !== null && ! $endsAt->isFuture();
    }

    /**
     * Whether the plan is paid yearly.
     */
    public function paysYearly(): bool
    {
        return ($this->settings['billing_period'] ?? 'monthly') === 'yearly';
    }

    /**
     * Extra AI replies the shop bought and has not used yet. They never expire: the assistant uses them only once the
     * plan's replies for the month have run out.
     */
    public function aiReplyCredits(): int
    {
        return max(0, (int) ($this->settings['ai_reply_credits'] ?? 0));
    }

    /**
     * How many replies the plan gives the AI assistant each calendar month. A custom plan sets its own number in
     * settings.ai_replies_per_month. Extra replies come on top (see aiReplyCredits).
     */
    public function aiRepliesPerMonth(): int
    {
        // A paid plan whose period ended unpaid (renewal declined, cancelled) gives no AI replies until a payment succeeds.
        // Everything else in the app keeps working.
        if ($this->hasLapsedPlan() || $this->trialHasEnded()) {
            return 0;
        }

        // The free trial: its own number of replies for the whole trial (counted from its start, see AssistantAllowance).
        if ($this->isOnTrial()) {
            return (int) $this->settings['trial']['ai_replies'];
        }

        return isset($this->settings['ai_replies_per_month']) ? (int) $this->settings['ai_replies_per_month'] : $this->plan()->aiReplies();
    }

    /**
     * Whether the shop is on a custom plan (bigger shops): its own number of AI replies, and the biggest plan's limits.
     */
    public function hasCustomPlan(): bool
    {
        return isset($this->settings['ai_replies_per_month']);
    }

    /**
     * How many people besides the owner the plan lets on the team (members plus open invites); null means no limit.
     */
    public function teamSeats(): ?int
    {
        return $this->hasCustomPlan() ? null : $this->plan()->teamSeats();
    }

    /**
     * Team seats in use: everyone besides the owners, plus invites not yet accepted (each one will take a seat). Doctor
     * logins and their invites never take a seat: a clinic plan counts doctors separately (see doctorSeats).
     */
    public function teamSeatsTaken(): int
    {
        $staff = $this->members()->whereNotIn('role', [ShopRole::Owner->value, 'doctor'])->count();
        $invites = Invite::query()->withoutGlobalScopes()->where('shop_id', $this->id)->where('role', '!=', 'doctor')->pending()->count();

        return $staff + $invites;
    }

    /**
     * Runs a seat check and what it allows (adding a doctor, an invite) one at a time per shop: the shop's row is
     * locked until the callback is done, so two requests at the limit cannot both get the last seat.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function underSeatLock(Closure $callback): mixed
    {
        return DB::transaction(function () use ($callback): mixed {
            self::query()->whereKey($this->id)->lockForUpdate()->first();

            return $callback();
        });
    }

    /**
     * Whether one more person may be invited on the current plan.
     */
    public function hasFreeTeamSeat(): bool
    {
        $seats = $this->teamSeats();

        return $seats === null || $this->teamSeatsTaken() < $seats;
    }

    /**
     * How many products may be for sale at once; null means no limit (clinics). A custom plan and the free trial take
     * the limit of their plan (see ProductLimit).
     */
    public function productLimit(): ?int
    {
        return $this->plan()->productLimit();
    }

    /**
     * How many active doctors the clinic may have; null means no limit (custom plans, and shops, which have no doctors).
     * A smaller plan already queued for the renewal counts right away, so the clinic cannot outgrow it before it starts.
     */
    public function doctorSeats(): ?int
    {
        if (! $this->hasBookings() || $this->hasCustomPlan()) {
            return null;
        }

        $seats = $this->plan()->doctorSeats();
        $queued = $this->loadMissing('subscription')->subscription?->pending_plan?->doctorSeats();

        return $queued === null || $seats === null ? $seats : min($seats, $queued);
    }

    /**
     * Doctors who can be booked: each takes one of the plan's doctor seats.
     */
    public function activeDoctorCount(): int
    {
        // The doctors table comes with the clinic calendar.
        if (! Schema::hasTable('doctors')) {
            return 0;
        }

        return DB::table('doctors')->where('shop_id', $this->id)->where('is_active', true)->count();
    }

    /**
     * Whether one more doctor may be added or switched back on.
     */
    public function hasFreeDoctorSeat(): bool
    {
        $seats = $this->doctorSeats();

        return $seats === null || $this->activeDoctorCount() < $seats;
    }

    /**
     * How many times a month the AI may write this shop's ads advice. A custom plan gets the biggest plan's.
     */
    public function aiAdvicePerMonth(): int
    {
        if (! $this->hasCustomPlan()) {
            return $this->plan()->aiAdvicePerMonth();
        }

        $biggest = match ($this->business_type) {
            BusinessType::Clinic => Plan::ClinicCenter,
            BusinessType::Appointments => Plan::AppointmentsNetwork,
            BusinessType::Responder => Plan::ResponderPlus,
            BusinessType::Shop => Plan::Pro,
        };

        return $biggest->aiAdvicePerMonth();
    }

    /**
     * How buyers may pay, as the owner set it (the AI assistant offers exactly these). Shops that never chose get cash on
     * delivery, plus bank transfer when they gave bank details.
     *
     * @return list<PaymentType>
     */
    public function paymentMethods(): array
    {
        $chosen = array_values(array_filter(array_map(
            fn (mixed $value): ?PaymentType => is_string($value) ? PaymentType::tryFrom($value) : null,
            (array) ($this->settings['payment_methods'] ?? []),
        )));

        if ($chosen !== []) {
            return $chosen;
        }

        return $this->paymentDetails() !== null ? [PaymentType::BankTransfer, PaymentType::Cod] : [PaymentType::Cod];
    }

    /**
     * Bank accounts buyers transfer to, as the owner typed them.
     */
    public function paymentDetails(): ?string
    {
        $details = trim((string) ($this->settings['payment_details'] ?? ''));

        return $details !== '' ? $details : null;
    }

    /**
     * The shop's online payment link (e.g. a bank's pay page), if it has one.
     */
    public function paymentLink(): ?string
    {
        $link = trim((string) ($this->settings['payment_link'] ?? ''));

        return $link !== '' ? $link : null;
    }

    /**
     * Whether the owner gets the morning summary (in the bell); on until they turn it off on Shop details.
     */
    public function wantsMorningSummary(): bool
    {
        return ($this->settings['morning_summary'] ?? true) !== false;
    }

    /**
     * The hour of the morning summary on the shop's own clock.
     */
    public function morningSummaryHour(): int
    {
        return (int) ($this->settings['morning_summary_hour'] ?? 9);
    }

    /**
     * What the owner wants in the morning summary; everything until they pick.
     *
     * @return list<string>
     */
    public function morningSummaryTopics(): array
    {
        return array_values(array_intersect(array_keys(MorningSummary::TOPICS), $this->settings['morning_summary_topics'] ?? array_keys(MorningSummary::TOPICS)));
    }

    /**
     * Whether buyers can return or exchange what they bought (the owner's choice on Shop details; yes until they say no).
     */
    public function acceptsReturns(): bool
    {
        return ($this->settings['accepts_returns'] ?? true) !== false;
    }

    /**
     * The owner's own words on returns and exchanges (time limit, condition of the item, who pays the delivery), if written.
     */
    public function returnPolicy(): ?string
    {
        $policy = trim((string) ($this->settings['return_policy'] ?? ''));

        return $policy !== '' ? $policy : null;
    }

    /**
     * The owner's answers to what buyers often ask, one question at a time. Shops that wrote them as one text before
     * get it split: each block that opens with a "?" line is a question, any other block an answer without one.
     * A responder has none: it answers from its services and knowledge.
     *
     * @return list<array{question: string, answer: string}>
     */
    public function faqItems(): array
    {
        if ($this->isResponder()) {
            return [];
        }

        $stored = $this->settings['faq'] ?? null;

        if (is_array($stored)) {
            $items = array_filter($stored, fn (mixed $item): bool => is_array($item)
                && is_string($item['question'] ?? null) && is_string($item['answer'] ?? null));

            // The database keeps JSON keys in its own order; pages get them always in this one.
            return array_values(array_map(fn (array $item): array => ['question' => $item['question'], 'answer' => $item['answer']], $items));
        }

        $blocks = preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim((string) $stored)), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(function (string $block): array {
            [$first, $rest] = array_map(trim(...), [...explode("\n", trim($block), 2), '']);

            return str_ends_with($first, '?') && $rest !== ''
                ? ['question' => $first, 'answer' => $rest]
                : ['question' => '', 'answer' => trim($block)];
        }, $blocks);
    }

    /**
     * Most common questions the shop may keep.
     */
    public function faqMaxItems(): int
    {
        return $this->isShop() ? 40 : 20;
    }

    /**
     * Most characters all common questions and answers may have together; the assistant reads all of them.
     */
    public function faqMaxChars(): int
    {
        return $this->isShop() ? 6000 : 3000;
    }

    /**
     * @param  array<mixed>  $items  Question and answer pairs, as sent by a form or kept in settings
     */
    public static function faqLength(array $items): int
    {
        return (int) array_sum(array_map(fn (mixed $item): int => is_array($item)
            ? mb_strlen((is_string($item['question'] ?? null) ? $item['question'] : '').(is_string($item['answer'] ?? null) ? $item['answer'] : ''))
            : 0, $items));
    }

    /**
     * One of the facts the owner wrote for the AI assistant on Shop details; null when left empty.
     */
    public function fact(ShopFact $fact): ?string
    {
        $text = trim((string) ($this->settings[$fact->value] ?? ''));

        return $text !== '' ? $text : null;
    }

    /**
     * The questions and answers as one text, for the AI assistant.
     */
    public function faq(): ?string
    {
        $faq = implode("\n\n", array_map(fn (array $item): string => trim($item['question']."\n".$item['answer']), $this->faqItems()));

        return $faq !== '' ? $faq : null;
    }

    /**
     * Delivery prices that differ by place ("Tbilisi" 5 GEL, "Rustavi" 8 GEL), in tetri, in the owner's order.
     *
     * @return list<array{name: string, fee: int}>
     */
    public function deliveryZones(): array
    {
        $zones = [];

        foreach ((array) ($this->settings['delivery_zones'] ?? []) as $zone) {
            if (is_array($zone) && filled($zone['name'] ?? null) && is_numeric($zone['fee'] ?? null)) {
                $zones[] = ['name' => trim((string) $zone['name']), 'fee' => (int) $zone['fee']];
            }
        }

        return $zones;
    }

    /**
     * The usual delivery price in tetri (null: agreed in the chat).
     */
    public function defaultDeliveryFee(): ?int
    {
        return isset($this->settings['delivery_fee']) ? (int) $this->settings['delivery_fee'] : null;
    }

    /**
     * The delivery price to a city or district: the zone whose name it matches, otherwise the usual price.
     * "Tbilisi, Vake" matches the zone "Tbilisi"; the zone "Vake" matches "vake".
     */
    public function deliveryFeeFor(?string $place): ?int
    {
        $place = mb_strtolower(trim((string) $place));

        if ($place !== '') {
            foreach ($this->deliveryZones() as $zone) {
                $name = mb_strtolower($zone['name']);

                if ($name === $place || str_contains($place, $name) || str_contains($name, $place)) {
                    return $zone['fee'];
                }
            }
        }

        return $this->defaultDeliveryFee();
    }

    /**
     * Delivery time windows buyers pick from ("10:00–13:00"); none: the shop does not deliver at a chosen time.
     *
     * @return list<string>
     */
    public function deliverySlots(): array
    {
        return array_values(array_filter(array_map(fn (mixed $slot): string => trim((string) $slot), (array) ($this->settings['delivery_slots'] ?? []))));
    }

    /**
     * Orders placed before this time ("14:00") can still be delivered the same day; null: no same-day delivery.
     */
    public function sameDayUntil(): ?string
    {
        $time = trim((string) ($this->settings['same_day_until'] ?? ''));

        return preg_match('/^\d{2}:\d{2}$/', $time) === 1 ? $time : null;
    }

    /**
     * The assistant's first message to a buyer, as the owner wrote it; null uses the built-in introduction. A clinic never
     * has its own: its patients get the fixed consent question first (see ChatConsentGate).
     */
    public function assistantIntro(): ?string
    {
        if ($this->isClinic()) {
            return null;
        }

        $intro = trim((string) ($this->settings['ai_intro'] ?? ''));

        return $intro !== '' ? $intro : null;
    }

    /**
     * Whether the owner switched the first message off: the assistant then answers straight away without introducing itself.
     */
    public function assistantIntroIsOff(): bool
    {
        return ! $this->isClinic() && ($this->settings['ai_intro_off'] ?? false) === true;
    }

    /**
     * The business's own website: the address the owner saved (a checked public address), else the website generated
     * here once it is online; null when none.
     */
    public function websiteUrl(): ?string
    {
        $url = trim((string) ($this->settings['website_url'] ?? ''));

        if ($url !== '') {
            return $url;
        }

        $generated = ShopWebsite::query()->withoutGlobalScope(ShopScope::class)->where('shop_id', $this->id)->first();

        return $generated !== null && $generated->isPublic() && filled($generated->url) ? $generated->url : null;
    }

    /**
     * Whether the owner overrode the detected type by picking one themselves.
     */
    public function hasManualType(): bool
    {
        return ($this->settings['type_manual'] ?? false) === true;
    }

    /**
     * What a product's two options are called in this shop ("Size" and "Color", "Volume" and "Shade", or the owner's own words),
     * in the given language. Names the owner typed are used as typed.
     *
     * @return array{0: string, 1: string}
     */
    public function optionLabels(?string $locale = null): array
    {
        $custom = $this->settings['option_labels'] ?? [];
        [$first, $second] = $this->type()->optionLabels();

        return [
            is_string($custom[0] ?? null) && trim($custom[0]) !== '' ? trim($custom[0]) : __($first, [], $locale),
            is_string($custom[1] ?? null) && trim($custom[1]) !== '' ? trim($custom[1]) : __($second, [], $locale),
        ];
    }
}
