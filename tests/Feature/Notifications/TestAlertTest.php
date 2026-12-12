<?php

use App\Events\ChatUpdated;
use App\Notifications\TestAlertNotification;
use Illuminate\Support\Facades\Notification;

/*
| "Check it works" in the bell's sound settings: a test alert travels the same way as a real notification (queue, then
| Reverb), so the person can minimise the browser and check they hear and see it.
*/

it('sends a test alert only to the person who asked, without keeping it in the bell', function (string $sound) {
    Notification::fake();
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/notifications/test-alert', ['sound' => $sound])->assertRedirect();

    Notification::assertSentTo($owner, TestAlertNotification::class, function (TestAlertNotification $notification) use ($owner, $sound): bool {
        $item = $notification->toBroadcast($owner)->data['item'];

        return $notification->via($owner) === ['broadcast'] && $item['kind'] === 'test' && $item['sound'] === $sound;
    });
})->with(['message', 'order']);

it('refuses an unknown sound', function () {
    Notification::fake();
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/notifications/test-alert', ['sound' => 'siren'])->assertSessionHasErrors('sound');

    Notification::assertNothingSent();
});

it('sends chat refreshes with ids only', function () {
    expect((new ChatUpdated(1, 5))->broadcastWith())->toBe(['conversationId' => 5]);
});
