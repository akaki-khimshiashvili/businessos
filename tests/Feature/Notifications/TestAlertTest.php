<?php

use App\Events\ChatUpdated;
use Illuminate\Support\Facades\Event;

/*
| "Check it works" in the bell's sound settings: a test alert travels the same way as a buyer's message (queue, then
| Reverb to the shop's open pages), so the team can minimise the browser and check they hear and see it.
*/

it('sends a test message alert to the shop’s open pages', function () {
    Event::fake([ChatUpdated::class]);
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/notifications/test-alert', ['sound' => 'message'])->assertRedirect();

    Event::assertDispatched(ChatUpdated::class, fn (ChatUpdated $event): bool => $event->shopId === $shop->id
        && $event->conversationId === 0
        && $event->broadcastWith() === ['conversationId' => 0, 'sound' => 'message', 'buyer' => 'BusinessOS', 'preview' => 'This is a test message: alerts work.']);
});

it('sends a test ready-order alert with its own sound', function () {
    Event::fake([ChatUpdated::class]);
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->post('/notifications/test-alert', ['sound' => 'order'])->assertRedirect();

    Event::assertDispatched(ChatUpdated::class, fn (ChatUpdated $event): bool => $event->shopId === $shop->id && $event->sound === ChatUpdated::SOUND_ORDER);
});

it('refuses an unknown sound', function () {
    Event::fake([ChatUpdated::class]);
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/notifications/test-alert', ['sound' => 'siren'])->assertSessionHasErrors('sound');

    Event::assertNotDispatched(ChatUpdated::class);
});

it('keeps quiet refreshes to ids only', function () {
    expect((new ChatUpdated(1, 5))->broadcastWith())->toBe(['conversationId' => 5, 'sound' => null]);
});
