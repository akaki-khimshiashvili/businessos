<?php

use App\Models\ChatConversation;
use App\Models\SavedReply;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The team's ready answers: listed on every chat page, written by anyone in the shop, deleted only by the owner.
*/

it('lists the shop’s saved replies on the chat page, by name, and never another shop’s', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $chat = inShop($shop, function () use ($shop) {
        SavedReply::factory()->create(['shop_id' => $shop->id, 'title' => 'მიწოდება', 'body' => '1-2 დღეში მოგივათ.']);
        SavedReply::factory()->create(['shop_id' => $shop->id, 'title' => 'კვირა', 'body' => 'კვირას არ ვმუშაობთ.']);

        return ChatConversation::factory()->create(['shop_id' => $shop->id]);
    });
    inShop($otherShop, fn () => SavedReply::factory()->create(['shop_id' => $otherShop->id, 'title' => 'სხვისი']));

    $this->actingAs($owner)->get("/inbox/{$chat->id}")->assertInertia(fn (Assert $page) => $page
        ->where('savedReplies.canDelete', true)
        ->has('savedReplies.items', 2)
        ->where('savedReplies.items.0.title', 'კვირა')
        ->where('savedReplies.items.1.body', '1-2 დღეში მოგივათ.'));
});

it('lets staff save and change replies, but only the owner delete them', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->post('/saved-replies', ['title' => '  ზომები ', 'body' => 'S — 36, M — 38 '])->assertSessionHasNoErrors();
    $reply = inShop($shop, fn () => SavedReply::sole());
    expect($reply)->title->toBe('ზომები')->body->toBe('S — 36, M — 38')->shop_id->toBe($shop->id);

    $this->put("/saved-replies/{$reply->id}", ['title' => 'ზომები', 'body' => 'S — 36, M — 38, L — 40'])->assertSessionHasNoErrors();
    expect($reply->fresh()->body)->toBe('S — 36, M — 38, L — 40');

    $this->delete("/saved-replies/{$reply->id}")->assertForbidden();
    $this->actingAs($owner)->delete("/saved-replies/{$reply->id}")->assertRedirect();
    expect(SavedReply::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('needs a name and a text, and keeps other shops’ replies out of reach', function () {
    [$owner] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $theirs = inShop($otherShop, fn () => SavedReply::factory()->create(['shop_id' => $otherShop->id]));

    $this->actingAs($owner)->post('/saved-replies', ['title' => '', 'body' => ''])->assertSessionHasErrors(['title', 'body']);
    $this->post('/saved-replies', ['title' => str_repeat('a', 61), 'body' => 'ok'])->assertSessionHasErrors('title');
    $this->put("/saved-replies/{$theirs->id}", ['title' => 'x', 'body' => 'y'])->assertNotFound();
    $this->delete("/saved-replies/{$theirs->id}")->assertNotFound();
});
