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
        ->where('aiInPlan', true)
        ->where('hasConnections', false)
        ->where('aiUsage.used', 0)
        ->where('topUp.aiChats', (int) config('businessos.billing.top_up.ai_chats'))
        ->where('advice.left', fn (int $left) => $left > 0));
});

it('sells no extra chats to a plan without AI replies', function () {
    [$owner, $shop] = ownerWithShop();
    $shop->update(['settings' => [...($shop->settings ?? []), 'plan' => 'lite']]);

    $this->actingAs($owner)->get('/settings/ai')->assertInertia(fn (Assert $page) => $page
        ->where('aiInPlan', false)
        ->where('topUp', null));
});

it('keeps the AI section from staff', function () {
    [, $shop] = ownerWithShop();

    $this->actingAs(staffOf($shop))->get('/settings/ai')->assertForbidden();
});
