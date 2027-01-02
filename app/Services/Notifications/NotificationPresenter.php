<?php

namespace App\Services\Notifications;

use App\Enums\ChatIntent;
use App\Enums\Currency;
use App\Enums\HandoffReason;
use App\Enums\Plan;
use App\Enums\StaffPermission;
use App\Models\Post;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\MorningSummaryNotification;
use App\Notifications\TrialNotification;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Carbon\CarbonInterface;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns stored, language-neutral notification data into what the bell shows, in the reader's language.
 *
 * @phpstan-type NotificationItem array{id: string, kind: string, intent: string|null, level: string|null, title: string, body: string, url: string, amount: int|null, read: bool, createdAt: string, sound: string, count: int, group: string|null, comment: bool}
 */
class NotificationPresenter
{
    /** How many notifications the bell keeps on hand. */
    public const FEED_SIZE = 30;

    /** How many recent notifications are put together into those lines. */
    private const LOOK_BACK = 200;

    /** Names listed on a line that stands for several notifications; the rest are counted. */
    private const NAMES_SHOWN = 2;

    public function __construct(private NotificationGroups $groups, private CurrentShop $currentShop) {}

    /**
     * The bell's contents for one person in one shop.
     *
     * @return array{unread: int, items: list<NotificationItem>}
     */
    public function feed(User $user, Shop $shop): array
    {
        $groups = $this->groupsFor($user, $shop);

        return [
            // Lines, not single notifications: twelve comments under one post are one thing to look at.
            'unread' => $groups->filter(fn (Collection $group): bool => $group->contains(fn (DatabaseNotification $notification): bool => $notification->read_at === null))->count(),
            'items' => $groups->take(self::FEED_SIZE)->map(fn (Collection $group): array => $this->presentGroup($group, $user))->values()->all(),
        ];
    }

    /**
     * The notifications shown on the same line as this one (at least itself).
     *
     * @return Collection<int, DatabaseNotification>
     */
    public function groupOf(User $user, Shop $shop, DatabaseNotification $notification): Collection
    {
        return $this->groupsFor($user, $shop)->first(fn (Collection $group): bool => $group->contains('id', $notification->id))
            ?? collect([$notification]);
    }

    /**
     * @return Collection<int, Collection<int, DatabaseNotification>>
     */
    private function groupsFor(User $user, Shop $shop): Collection
    {
        // Someone the owner did not let read chats (or orders) never sees them in the bell, old ones included.
        $member = $user->memberships()->where('shop_id', $shop->id)->first();
        $hidden = [
            ...($member?->allows(StaffPermission::Chats) ?? false ? [] : ['chat', 'handoff', 'lead']),
            ...($member?->allows(StaffPermission::Orders) ?? false ? [] : ['order']),
        ];

        // `data` is a text column, so read its kind as jsonb (this app runs only on PostgreSQL).
        $recent = $user->notifications()->where('shop_id', $shop->id)
            ->when($hidden !== [], fn ($query) => $query->whereRaw("(data::jsonb ->> 'kind') not in (".implode(', ', array_fill(0, count($hidden), '?')).')', $hidden))
            ->latest()->limit(self::LOOK_BACK)->get();

        return $this->groups->of($recent, $shop->timezone);
    }

    /**
     * One line of the bell for notifications about the same thing, newest first.
     *
     * @param  Collection<int, DatabaseNotification>  $group
     * @return NotificationItem
     */
    public function presentGroup(Collection $group, User $user): array
    {
        /** @var DatabaseNotification $newest */
        $newest = $group->first();
        // In one chat, an order ready to confirm matters more than what came after it.
        $shown = $group->first(fn (DatabaseNotification $notification): bool => $this->sound($notification->data) === 'order') ?? $newest;
        $item = $this->present((string) $shown->id, $shown->data, $shown->read_at, $newest->created_at ?? Carbon::now());

        if ($group->count() === 1) {
            return $item;
        }

        /** @var list<array<string, mixed>> $all */
        $all = $group->map(fn (DatabaseNotification $notification): array => $notification->data)->values()->all();
        $several = match (true) {
            $item['kind'] === 'order' => $this->orders($all),
            $item['kind'] === 'stock' => $this->stocks($all),
            $item['comment'] && isset($all[0]['post']) => $this->comments($all, $user),
            default => null,
        };

        if ($several !== null) {
            [$item['title'], $item['body'], $item['url']] = $several;
        }

        return [...$item, 'count' => $group->count()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return NotificationItem
     */
    public function present(string $id, array $data, ?CarbonInterface $readAt, CarbonInterface $createdAt): array
    {
        $kind = (string) ($data['kind'] ?? '');

        [$title, $body, $url] = match ($kind) {
            'chat' => $this->chat($data),
            'handoff' => $this->handoff($data),
            'lead' => [
                ($data['buyerName'] ?? null) ?: __('A buyer'),
                ($data['reason'] ?? null) ? __('Hot lead: :reason', ['reason' => (string) $data['reason']]) : __('Hot lead'),
                route('inbox.show', $data['conversationId']),
            ],
            'order' => [
                __('New Shopify order'),
                implode(' · ', array_filter([$data['number'] ?? null, $data['buyerName'] ?? null, $this->amount((int) $data['total'], $data)])),
                route('orders.show', $data['orderId']),
            ],
            'stock' => $this->stock($data),
            'restock' => $this->restock($data),
            'summary' => [
                __('Your day at :shop', ['shop' => (string) ($data['shopName'] ?? '')]),
                implode(' · ', array_slice(MorningSummaryNotification::lines($data), 0, 3)),
                route('orders.index'),
            ],
            'expense' => $this->expense($data),
            'appointment' => $this->appointment($data),
            'test' => [$this->sound($data) === 'order' ? __('Order ready to confirm') : __('New message'), __('This is a test message: alerts work.'), route('inbox.index')],
            'assistant' => $this->assistant($data),
            'billing' => $this->billing($data),
            'trial' => [...TrialNotification::text((string) ($data['stage'] ?? ''), (string) $data['endsAt'], (string) ($data['plan'] ?? '')), route('settings.plan')],
            'support' => [
                ($data['hasReply'] ?? false) ? __('BusinessOS answered your request') : __('Your request was updated'),
                '“'.(string) ($data['subject'] ?? '').'”',
                isset($data['requestId']) ? route('support.show', (int) $data['requestId']) : route('support.index'),
            ],
            default => [__('Update'), '', route('home')],
        };

        return [
            'id' => $id,
            'kind' => $kind,
            'intent' => in_array($kind, ['chat', 'handoff'], true) ? (string) $data['intent'] : null,
            'level' => $kind === 'stock' ? (string) $data['level'] : null,
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'amount' => $kind === 'expense' ? (int) $data['amount'] : null,
            'read' => $readAt !== null,
            'createdAt' => $createdAt->toIso8601String(),
            'sound' => $this->sound($data),
            'count' => 1,
            'group' => NotificationGroups::keyOf($data),
            'comment' => $kind === 'chat' && ($data['comment'] ?? false) === true,
        ];
    }

    /**
     * Several comments under one post: who wrote, and a way to the post with all of them.
     *
     * @param  non-empty-list<array<string, mixed>>  $all
     * @return array{string, string, string}
     */
    private function comments(array $all, User $user): array
    {
        $post = $all[0]['post'];
        $caption = $post['caption'] ?? null;

        return [
            __(':count new comments', ['count' => count($all)]),
            implode(' · ', array_filter([$this->names(array_column($all, 'buyerName')), $caption !== null ? '“'.$caption.'”' : null])),
            $this->currentShop->get()?->hasBookings() !== true && $user->can('viewAny', Post::class) ? route('posts.index', ['account' => $post['account'], 'post' => $post['id']]) : route('inbox.index'),
        ];
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $all
     * @return array{string, string, string}
     */
    private function orders(array $all): array
    {
        return [
            __(':count new Shopify orders', ['count' => count($all)]),
            $this->names(array_column($all, 'number')).' · '.$this->amount(array_sum(array_column($all, 'total')), $all[0]),
            route('orders.index'),
        ];
    }

    /**
     * Several sizes or products running out; null when it is all one product, whose own line says more.
     *
     * @param  non-empty-list<array<string, mixed>>  $all
     * @return array{string, string, string}|null
     */
    private function stocks(array $all): ?array
    {
        $products = array_column($all, 'productName', 'productId');

        if (count($products) === 1) {
            return null;
        }

        $levels = array_unique(array_column($all, 'level'));
        $count = ['count' => count($products)];

        return [
            match (true) {
                $levels === ['out'] => __(':count products are sold out', $count),
                $levels === ['low'] => __(':count products are running low', $count),
                default => __(':count products are running low or sold out', $count),
            },
            $this->names(array_values($products)),
            route('products.index', count($levels) === 1 ? ['stock' => reset($levels)] : []),
        ];
    }

    /**
     * "Nino, Giorgi +3": the first few different names, and how many more there are.
     *
     * @param  array<int, string|null>  $names
     */
    private function names(array $names): string
    {
        $names = array_values(array_unique(array_map(fn (?string $name): string => $name ?: __('A buyer'), $names)));
        $more = count($names) - self::NAMES_SHOWN;

        return implode(', ', array_slice($names, 0, self::NAMES_SHOWN)).($more > 0 ? ' +'.$more : '');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function amount(int $total, array $data): string
    {
        return Money::format($total, null, Currency::tryFrom((string) ($data['currency'] ?? '')));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function chat(array $data): array
    {
        $name = $data['buyerName'] ?? null;
        $intent = ChatIntent::tryFrom((string) $data['intent']) ?? ChatIntent::Info;

        // The bell shows the topic as an icon, so the text is only who wrote and what.
        return [
            ($data['comment'] ?? false) ? __('New comment: :name', ['name' => $name ?: __('A buyer')]) : ($name ?: __('A buyer')),
            ($data['preview'] ?? '') !== '' ? (string) $data['preview'] : __($intent->label()),
            route('inbox.show', $data['conversationId']),
        ];
    }

    /**
     * A clinic's appointments. Times are stored with the clinic's offset, so they read on its clock.
     *
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function appointment(array $data): array
    {
        $at = isset($data['at']) ? Carbon::parse((string) $data['at'])->locale(app()->getLocale()) : null;
        $who = implode(' · ', array_filter([$data['patientName'] ?? null, $at?->translatedFormat('j F, H:i')]));
        $url = isset($data['appointmentId'])
            ? route('calendar.index', ['date' => $at?->toDateString(), 'appointment' => $data['appointmentId']])
            : route('calendar.index');
        $count = (int) ($data['count'] ?? 0);

        return match ($data['event'] ?? '') {
            'new' => [__('New appointment'), $who, $url],
            'moved' => [__('Appointment moved'), $who, $url],
            'moved_away' => [Terms::current()->t('An appointment was moved to another doctor'), $who, route('calendar.index')],
            'cancelled' => [__('Appointment cancelled'), $who, $url],
            'ai_booking' => [Terms::current()->t('The AI assistant booked a visit'), implode(' · ', array_filter([$who, $data['doctorName'] ?? null])), $url],
            'ai_booking_cancelled_soon' => [Terms::current()->t('A booking made by the assistant was cancelled soon after'), implode(' · ', array_filter([$who, __('Check the chat')])), $url],
            'online_booking' => [Terms::current()->t('New online booking'), implode(' · ', array_filter([$who, $data['doctorName'] ?? null])), $url],
            'online_pending' => [Terms::current()->t('An online booking waits for your confirmation'), implode(' · ', array_filter([$who, $data['doctorName'] ?? null])), $url],
            'patient_cancelled' => [Terms::current()->t('A patient cancelled their visit online'), $who, $url],
            'patient_moved' => [Terms::current()->t('A patient moved their visit online'), $who, $url],
            'sms_limit' => [__('Text message limit reached'), __('The :count text messages of this month are used up. Until next month clients get no texts, and online bookings that need a code are refused.', ['count' => $count]), route('booking.settings')],
            'doctor_sick' => [Terms::current()->t(':doctor is sick', ['doctor' => (string) ($data['doctorName'] ?? '')]), Terms::current()->t('From :date', ['date' => (string) $at?->translatedFormat('j F')]), route('calendar.index', ['date' => $at?->toDateString()])],
            default => [
                trans_choice('{1} 1 appointment needs attention|[2,*] :count appointments need attention', $count, ['count' => $count]),
                __('Open the calendar to sort them out.'),
                route('calendar.index'),
            ],
        };
    }

    /**
     * What open pages play for it: a finished order waiting to be confirmed has its own, more noticeable sound.
     *
     * @param  array<string, mixed>  $data
     */
    private function sound(array $data): string
    {
        $orderReady = ($data['sound'] ?? null) === 'order' || ($data['kind'] ?? null) === 'order'
            || (($data['reason'] ?? null) === HandoffReason::OrderReady->value && ! isset($data['waiting']));

        return $orderReady ? 'order' : 'message';
    }

    /**
     * The AI assistant passed a chat to the team.
     *
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function handoff(array $data): array
    {
        $name = $data['buyerName'] ?? null;
        $reason = HandoffReason::tryFrom((string) ($data['reason'] ?? '')) ?? HandoffReason::Requested;

        // A buyer waiting for a person who keeps writing.
        if (isset($data['waiting'])) {
            return [
                $name ?: __('A buyer'),
                __(':count messages waiting for your answer', ['count' => (int) $data['waiting']]),
                route('inbox.show', $data['conversationId']),
            ];
        }

        return [
            $name ?: __('A buyer'),
            __($reason->label()),
            route('inbox.show', $data['conversationId']),
        ];
    }

    /**
     * The plan's payment did not go through: declined (the AI works until the paid period ends) or lapsed (AI off).
     *
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function billing(array $data): array
    {
        $date = Carbon::parse((string) $data['endsAt'])->locale(app()->getLocale())->translatedFormat('j F');

        [$title, $body] = match ($data['stage'] ?? '') {
            'ended' => [__('Your plan has ended'), __('It ended on :date and the AI assistant is off. Everything else still works.', ['date' => $date])],
            'lapsed' => [__('Your plan has ended'), __('It was not paid by :date, so the AI assistant is off. Everything else still works.', ['date' => $date])],
            'no_card' => [__('Add a card to keep your plan'), __('Your plan ends on :date and there is no card to renew it from.', ['date' => $date])],
            'refunded' => [__('Your payment was refunded'), __('The full amount is on its way back to your card.')],
            default => [__('We could not charge your card'), __('Pay by :date to keep the AI assistant working.', ['date' => $date])],
        };

        return [$title, $body, route('settings.plan')];
    }

    /**
     * The shop's monthly AI replies are running out, or used up.
     *
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function assistant(array $data): array
    {
        $used = (int) $data['used'];
        $allowance = (int) $data['allowance'];
        $credits = (int) ($data['credits'] ?? 0);
        $resetsOn = Carbon::parse((string) $data['resetsOn'])->locale(app()->getLocale())->translatedFormat('j F');
        // Older notifications have no stage: they were either the warning or "used up".
        $stage = (string) ($data['stage'] ?? ($used >= $allowance ? 'plan_used' : 'warning'));
        $counts = ['used' => number_format($used, 0, '.', ' '), 'allowance' => number_format($allowance, 0, '.', ' ')];

        [$title, $body] = match ($stage) {
            'credits_used' => [__('Extra AI replies are used up'), __('Your team answers until :date. You can buy more replies any time.', ['date' => $resetsOn])],
            'plan_used' => $credits > 0
                ? [__('AI replies for this month are used up'), __('The assistant now uses your extra replies: :count left.', ['count' => number_format($credits, 0, '.', ' ')])]
                : [__('AI replies for this month are used up'), __('Your team answers until :date. You can buy more replies any time.', ['date' => $resetsOn])],
            // The free trial: its replies do not come back, so the way on is buying a plan.
            'trial_plan_used' => [__('Your free trial AI replies are used up'), __('Your team answers now. Choose a plan to turn the AI back on.')],
            'trial_warning' => [__(':used of :allowance free trial AI replies used', $counts), __('When they run out, the AI pauses until you choose a plan.')],
            default => [__(':used of :allowance AI replies used this month', $counts), __('When they run out, your team answers until :date.', ['date' => $resetsOn])],
        };

        $plan = Plan::tryFrom((string) ($data['plan'] ?? ''));

        // Running out on a plan with a bigger one above it: say what the next plan gives, the step most shops take.
        // On the free trial, what the plan they are trying gives once bought. Not while extra replies are still answering.
        $next = match (true) {
            str_starts_with($stage, 'trial_') => $plan,
            $stage === 'plan_used' && $credits > 0 => null,
            default => $plan?->next(),
        };

        if ($next !== null && ! $next->isByAgreement()) {
            $body .= ' '.__(':plan gives :count AI replies a month for :price.', [
                'plan' => __($next->label()),
                'count' => number_format($next->aiReplies(), 0, '.', ' '),
                'price' => Money::format($next->monthlyPrice(), null, Plan::billingCurrency()),
            ]);
        }

        return [$title, $body, route('settings.ai')];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function stock(array $data): array
    {
        $product = (string) $data['productName'];
        $details = implode(' · ', array_filter([$data['size'] ?? null, $data['color'] ?? null]));
        $out = $data['level'] === 'out';
        $amount = $out ? __('None left') : __(':count left', ['count' => (int) $data['quantity']]);

        return [
            $out ? __(':product is sold out', ['product' => $product]) : __(':product is running low', ['product' => $product]),
            $details === '' ? $amount : $details.' — '.$amount,
            route('products.edit', $data['productId']),
        ];
    }

    /**
     * Who heard from the assistant already and who still needs a message from the team.
     */
    private function restockBody(int $waiting, int $told): string
    {
        $left = $waiting - $told;

        return match (true) {
            $told === 0 => trans_choice('{1} 1 buyer asked for it. Write to them now.|[2,*] :count buyers asked for it. Write to them now.', $waiting, ['count' => $waiting]),
            $left === 0 => trans_choice('{1} The AI assistant told the buyer who asked for it.|[2,*] The AI assistant told all :count buyers who asked for it.', $told, ['count' => $told]),
            default => trans_choice('{1} The AI assistant told 1 buyer. :left still need a message from you.|[2,*] The AI assistant told :count buyers. :left still need a message from you.', $told, ['count' => $told, 'left' => $left]),
        };
    }

    /**
     * A sold-out size is back, and buyers asked for it meanwhile.
     *
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function restock(array $data): array
    {
        $details = implode(' · ', array_filter([$data['size'] ?? null, $data['color'] ?? null]));
        $product = (string) $data['productName'];

        return [
            __(':product is back in stock', ['product' => $details === '' ? $product : $product.' ('.$details.')']),
            $this->restockBody((int) $data['waiting'], (int) ($data['told'] ?? 0)),
            route('products.edit', $data['productId']).'#waiting',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, string, string}
     */
    private function expense(array $data): array
    {
        $dueOn = Carbon::parse((string) $data['dueOn']);
        $overdue = $dueOn->lt(Carbon::today());

        return [
            $overdue ? __('Overdue: :name', ['name' => $data['name']]) : __('Payment due: :name', ['name' => $data['name']]),
            $overdue ? __('Was due on :date', ['date' => $dueOn->locale(app()->getLocale())->translatedFormat('j F')]) : __('Due today'),
            route('money.expenses'),
        ];
    }
}
