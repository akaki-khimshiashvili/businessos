<?php

/*
| The AI section: the assistant's switch, what is left of the AI limits and extra chats.
*/

use App\Enums\BusinessType;
use App\Models\CommentTemplate;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the owner the assistant and its limits, with extra chats for sale', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/settings/ai')->assertInertia(fn (Assert $page) => $page
        ->component('Settings/Ai')
        ->where('aiReplies', false)
        ->where('followUp', true)
        ->where('hasConnections', false)
        ->where('aiUsage.used', 0)
        ->where('topUp.aiReplies', (int) config('businessos.billing.top_up.ai_replies'))
        ->where('advice.left', fn (int $left) => $left > 0));
});

it('sells no extra chats on the free trial', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->startTrial();

    $this->actingAs($owner)->get('/settings/ai')->assertInertia(fn (Assert $page) => $page->where('topUp', null));
});

it('keeps the AI section from staff', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/settings/ai')->assertForbidden();
});

it('turns the reminder to quiet buyers off and on', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/ai/follow-up', ['enabled' => false])->assertSessionHasNoErrors();
    expect($shop->fresh()->followsUp())->toBeFalse();

    $this->put('/settings/ai/follow-up', ['enabled' => true]);
    expect($shop->fresh()->followsUp())->toBeTrue();

    $this->actingAs(staffOf($shop))->put('/settings/ai/follow-up', ['enabled' => false])->assertForbidden();
});

it('turns everything automatic in an online shop on and off with the one switch', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'comment_replies' => ['on' => false, 'ai' => false, 'greeting' => 'Hey!'], 'follow_up' => false]]);

    $this->actingAs($owner)->put('/settings/ai/assistant', ['enabled' => true])->assertSessionHasNoErrors();

    $shop->refresh();
    expect($shop->aiRepliesEnabled())->toBeTrue()
        ->and($shop->followsUp())->toBeTrue()
        ->and($shop->commentReplies())->toMatchArray(['on' => true, 'ai' => true, 'greeting' => 'Hey!'])
        ->and($shop->commentReplies()['since']->diffInSeconds(now()))->toBeLessThan(5);

    $this->put('/settings/ai/assistant', ['enabled' => false]);

    $shop->refresh();
    expect($shop->aiRepliesEnabled())->toBeFalse()
        ->and($shop->followsUp())->toBeFalse()
        ->and($shop->commentReplies())->toMatchArray(['on' => false, 'ai' => false, 'greeting' => 'Hey!']);
    $this->get('/settings/ai')->assertInertia(fn (Assert $page) => $page->where('aiReplies', false)->where('followUp', false)->where('commentReplies', false));
});

it('gives a shop that never set up comment replies the ready ones when the switch turns them on', function () {
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->put('/settings/ai/assistant', ['enabled' => true]);

    expect(inShop($shop, fn () => CommentTemplate::query()->count()))->toBeGreaterThan(0);
});

it('does not bring back replies to comments the owner deleted', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'comment_replies' => ['on' => false]]]);

    $this->actingAs($owner)->put('/settings/ai/assistant', ['enabled' => true]);

    expect(inShop($shop, fn () => CommentTemplate::query()->count()))->toBe(0);
});

it('changes only the assistant in a business without comment replies', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['business_type' => BusinessType::Clinic]);

    $this->actingAs($owner)->put('/settings/ai/assistant', ['enabled' => true]);

    expect($shop->fresh()->settings)->toHaveKey('ai_replies', true)->not->toHaveKey('comment_replies')->not->toHaveKey('follow_up');
});
