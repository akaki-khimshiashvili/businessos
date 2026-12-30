<?php

/*
| The AI section: the assistant's switch, what is left of the AI limits and extra chats.
*/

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
