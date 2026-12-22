<?php

use App\Enums\Plan;
use App\Models\AssistantReply;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Notifications\TrialNotification;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Notifications\NotificationPresenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| New shops try Business for free: 14 days with 4000 AI replies in all. When either runs out the AI pauses until a plan is
| bought; buying one ends the trial and starts the plan's own replies.
*/

beforeEach(function () {
    Mail::fake();
    Carbon::setTestNow('2026-12-04 12:00:00');
    config(['businessos.billing.self_serve' => true]);
});

function registerShop(string $phone = '555 12 34 56', string $email = 'nino@example.com'): Shop
{
    test()->post('/register', [
        'name' => 'Nino Beridze',
        'shop_name' => 'Nino Boutique',
        'country' => 'GE',
        'email' => $email,
        'phone' => $phone,
        'password' => 'Tbilisi-Shop-2026',
        'password_confirmation' => 'Tbilisi-Shop-2026',
        'terms' => '1',
    ]);

    return Shop::query()->latest('id')->firstOrFail();
}

/**
 * The AI made this many replies in the shop, at the given time.
 */
function countedReplies(Shop $shop, int $count, string $at): void
{
    $chat = inShop($shop, fn () => ChatConversation::factory()->create(['shop_id' => $shop->id]));

    inShop($shop, fn () => AssistantReply::factory()->count($count)->create([
        'chat_conversation_id' => $chat->id,
        'created_at' => Carbon::parse($at),
    ]));
}

it('starts every new shop on a 14-day Business trial with 4000 AI replies', function () {
    $this->get('/register')->assertInertia(fn (Assert $page) => $page->where('trial', ['plan' => 'Business', 'clinicPlan' => 'Clinic', 'appointmentsPlan' => 'Studio', 'responderPlan' => 'Plus', 'days' => 14, 'aiReplies' => 4000]));

    $shop = registerShop();

    expect($shop->isOnTrial())->toBeTrue()
        ->and($shop->plan())->toBe(Plan::Business)
        ->and($shop->aiRepliesPerMonth())->toBe(4000)
        ->and($shop->trialEndsAt()->toDateString())->toBe('2026-12-18')
        ->and($shop->teamSeats())->toBe(5);
});

it('gives no second trial to a phone number that already has a shop', function () {
    Shop::factory()->create(['phone' => '+995555123456']);
    $second = registerShop('555 12 34 56', 'other@example.com');

    expect($second->trial()['repeat'] ?? false)->toBeTrue()
        ->and($second->isOnTrial())->toBeFalse()
        ->and($second->trialHasEnded())->toBeTrue()
        ->and($second->aiRepliesPerMonth())->toBe(0);
});

it('counts the trial’s replies for the whole trial, across the month’s end, and pauses the AI when they run out', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    Carbon::setTestNow('2026-12-25 12:00:00');
    $shop->startTrial();

    countedReplies($shop, 2400, '2026-12-28 10:00:00');
    Carbon::setTestNow('2027-01-02 12:00:00');
    countedReplies($shop, 1600, '2027-01-02 11:00:00');

    $shop->refresh();
    expect(inShop($shop, fn () => app(AssistantAllowance::class)->used($shop)))->toBe(4000)
        ->and(inShop($shop, fn () => app(AssistantAllowance::class)->hasRepliesLeft($shop)))->toBeFalse();

    $this->actingAs($owner)->get('/settings/plan')->assertInertia(fn (Assert $page) => $page
        ->where('usage.used', 4000)
        ->where('usage.allowance', 4000)
        ->where('usage.trial', true)
        ->where('trial.ended', false)
        ->where('trial.planId', 'business'));
});

it('pauses the AI once the trial’s days are over, while the rest of the app keeps working', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => ['ai_replies' => true]]);
    $shop->startTrial();
    expect($shop->aiRepliesEnabled())->toBeTrue();

    Carbon::setTestNow('2026-12-19 12:00:00');
    $shop->refresh();

    expect($shop->trialHasEnded())->toBeTrue()
        ->and($shop->aiRepliesPerMonth())->toBe(0)
        ->and($shop->aiRepliesEnabled())->toBeFalse();

    $this->actingAs($owner)->get('/orders')->assertOk()->assertInertia(fn (Assert $page) => $page->where('trial.ended', true)->where('trial.repliesLeft', 0));
});

it('ends the trial when a plan is bought: the plan starts with all its replies', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->startTrial();
    countedReplies($shop, 50, '2026-12-04 11:00:00');

    $this->actingAs($owner)->put('/settings/plan', ['plan' => 'business', 'period' => 'monthly'])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->trial())->toBeNull()
        ->and($shop->plan())->toBe(Plan::Business)
        ->and($shop->aiRepliesPerMonth())->toBe(12000)
        ->and(inShop($shop, fn () => app(AssistantAllowance::class)->used($shop)))->toBe(0);

    $this->actingAs($owner)->get('/orders')->assertInertia(fn (Assert $page) => $page->where('trial', null));
});

it('sells no extra replies on the trial: a plan comes first', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->startTrial();

    $this->actingAs($owner)->post('/settings/plan/top-up')->assertSessionHas('inertia.flash_data.error');

    expect($shop->fresh()->aiReplyCredits())->toBe(0);
});

it('shows the trial only to the owner, not to staff', function () {
    [, $shop] = ownerWithShop();
    $shop->startTrial();

    $this->actingAs(staffOf($shop))->get('/orders')->assertInertia(fn (Assert $page) => $page->where('trial', null));
});

it('reminds the owner three days before the trial ends, and once when it ended', function () {
    Notification::fake();
    [$owner, $shop] = ownerWithShop();
    $shop->startTrial();

    $this->artisan('trials:remind')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow('2026-12-15 12:00:00');
    $this->artisan('trials:remind');
    $this->artisan('trials:remind');
    Notification::assertSentToTimes($owner, TrialNotification::class, 1);

    Carbon::setTestNow('2026-12-18 13:00:00');
    $this->artisan('trials:remind');
    $this->artisan('trials:remind');
    Notification::assertSentToTimes($owner, TrialNotification::class, 2);

    $sent = Notification::sent($owner, TrialNotification::class)
        ->map(fn (TrialNotification $notification): array => app(NotificationPresenter::class)->present('n', $notification->toArray($owner), null, now()))
        ->values();

    expect($sent[0]['title'])->toBe('Your free trial ends on 18 December')
        ->and($sent[1]['title'])->toBe('Your free trial has ended')
        ->and($sent[1]['body'])->toEndWith('Business gives 12 000 AI replies a month for 299 ₾.')
        ->and($sent[1]['url'])->toBe(route('settings.plan'));
});
