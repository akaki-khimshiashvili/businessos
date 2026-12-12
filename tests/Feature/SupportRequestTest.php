<?php

use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Mail\OpsAlertMail;
use App\Models\Scopes\ShopScope;
use App\Models\SupportRequest;
use App\Notifications\SupportReplyNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| "Help and ideas": shops send help requests, problems and feature ideas; the console sorts and answers them.
*/

beforeEach(function () {
    Mail::fake();
});

function supportRequests(): Builder
{
    return SupportRequest::withoutGlobalScope(ShopScope::class);
}

it('lets a shop send a feature idea, and tells the operators', function () {
    $admin = adminUser();
    [$owner, $shop] = ownerWithShop();

    $this->actingAs($owner)->get('/support')->assertInertia(fn (Assert $page) => $page
        ->component('Support/Index')
        ->has('categories', 5)
        ->has('requests', 0));

    $this->actingAs($owner)->post('/support', [
        'category' => 'feature',
        'subject' => 'Export orders to the courier',
        'message' => 'It would save me an hour a day to send orders straight to the courier.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $request = supportRequests()->sole();
    expect($request->shop_id)->toBe($shop->id)
        ->and($request->user_id)->toBe($owner->id)
        ->and($request->category)->toBe(SupportCategory::Feature)
        ->and($request->status)->toBe(SupportStatus::New);

    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => $mail->hasTo($admin->email)
        && $mail->envelope()->subject === "[NEW] An idea for a new feature from {$shop->name}: Export orders to the courier");
});

it('checks what was written', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->post('/support', ['category' => 'nonsense', 'subject' => '', 'message' => 'short'])
        ->assertSessionHasErrors(['category', 'subject', 'message']);

    expect(supportRequests()->count())->toBe(0);
});

it('shows owners every request of their shop, staff only their own, and never other shops', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [, $otherShop] = ownerWithShop();

    SupportRequest::factory()->for($shop)->create(['user_id' => $owner->id]);
    SupportRequest::factory()->for($shop)->create(['user_id' => $staff->id]);
    SupportRequest::factory()->for($otherShop)->create();

    $this->actingAs($owner)->get('/support')->assertInertia(fn (Assert $page) => $page->has('requests', 2));
    $this->actingAs($staff)->get('/support')->assertInertia(fn (Assert $page) => $page->has('requests', 1));
});

it('lists requests in the console by category and state', function () {
    $admin = adminUser();
    [, $shop] = ownerWithShop();
    SupportRequest::factory()->for($shop)->category(SupportCategory::Bug)->create(['subject' => 'Orders page is blank']);
    SupportRequest::factory()->for($shop)->category(SupportCategory::Feature)->create();
    SupportRequest::factory()->for($shop)->category(SupportCategory::Feature)->create(['status' => SupportStatus::Done]);

    asAdmin($admin)->get('/admin/requests')->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Requests')
        ->has('requests.data', 2) // open ones by default
        ->where('counts.new', 2)
        ->where('categories.1.id', 'bug')
        ->where('categories.1.open', 1));

    asAdmin($admin)->get('/admin/requests?category=bug')->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 1)
        ->where('requests.data.0.subject', 'Orders page is blank'));

    asAdmin($admin)->get('/admin/requests?category=feature&status=all')->assertInertia(fn (Assert $page) => $page->has('requests.data', 2));
    asAdmin($admin)->get('/admin/requests?status=done')->assertInertia(fn (Assert $page) => $page->has('requests.data', 1));
});

it('answers a request from the console, and the person who wrote is notified', function () {
    Notification::fake();
    $admin = adminUser();
    [$owner, $shop] = ownerWithShop();
    $request = SupportRequest::factory()->for($shop)->create(['user_id' => $owner->id]);

    asAdmin($admin)->get("/admin/requests/{$request->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Admin/RequestShow')
        ->where('request.subject', $request->subject));

    asAdmin($admin)->put("/admin/requests/{$request->id}", ['status' => 'new', 'reply' => 'გამარჯობა! ამას შემდეგ კვირას დავამატებთ.', 'internal_note' => 'Plan for sprint 3'])
        ->assertRedirect();

    $request->refresh();
    expect($request->status)->toBe(SupportStatus::InProgress)
        ->and($request->replied_by)->toBe($admin->email)
        ->and($request->internal_note)->toBe('Plan for sprint 3');
    Notification::assertSentTo($owner, SupportReplyNotification::class);

    // The owner reads the answer in the app; the internal note stays in the console.
    $this->actingAs($owner)->get("/support/{$request->id}")->assertInertia(fn (Assert $page) => $page
        ->where('ticket.messages.1.body', 'გამარჯობა! ამას შემდეგ კვირას დავამატებთ.')
        ->where('ticket.messages.1.fromAdmin', true)
        ->where('ticket.status', 'in_progress')
        ->where('ticket.answered', true)
        ->missing('ticket.internalNote'));
});

it('lets the shop and the console write back and forth, and the shop close it and open it again', function () {
    Notification::fake();
    $admin = adminUser();
    [$owner, $shop] = ownerWithShop();
    $request = SupportRequest::factory()->for($shop)->create(['user_id' => $owner->id]);
    $current = fn (): SupportRequest => supportRequests()->findOrFail($request->id);

    asAdmin($admin)->put("/admin/requests/{$request->id}", ['reply' => 'Which page?'])->assertSessionHasNoErrors();
    expect($current()->awaiting_reply)->toBeFalse();

    $this->actingAs($owner)->post("/support/{$request->id}/messages", ['body' => 'The products page'])->assertSessionHasNoErrors();
    expect($current()->awaiting_reply)->toBeTrue();

    asAdmin($admin)->get("/admin/requests/{$request->id}")->assertInertia(fn (Assert $page) => $page
        ->has('request.messages', 2)
        ->where('request.messages.1.body', 'The products page')
        ->where('request.awaiting', true));

    $this->actingAs($owner)->post("/support/{$request->id}/close")->assertRedirect();
    expect($current()->status)->toBe(SupportStatus::Done);

    // Saving a note in the console without picking a state leaves it closed.
    asAdmin($admin)->put("/admin/requests/{$request->id}", ['internal_note' => 'closed by them'])->assertSessionHasNoErrors();
    expect($current()->status)->toBe(SupportStatus::Done);

    $this->actingAs($owner)->post("/support/{$request->id}/messages", ['body' => 'It happened again'])->assertSessionHasNoErrors();
    expect($current()->status)->toBe(SupportStatus::InProgress)
        ->and($current()->messages()->count())->toBe(3);

    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail) => str_contains($mail->envelope()->subject, 'wrote again'));
});

it('keeps a chat to its own shop, and staff to their own requests', function () {
    [$owner, $shop] = ownerWithShop();
    $staff = staffOf($shop);
    [$stranger] = ownerWithShop();
    $request = SupportRequest::factory()->for($shop)->create(['user_id' => $owner->id]);

    foreach ([$staff, $stranger] as $person) {
        $this->actingAs($person)->get("/support/{$request->id}")->assertNotFound();
        $this->actingAs($person)->post("/support/{$request->id}/messages", ['body' => 'hello'])->assertNotFound();
        $this->actingAs($person)->post("/support/{$request->id}/close")->assertNotFound();
    }

    expect($request->messages()->count())->toBe(0);
});

it('keeps the console requests away from shop owners', function () {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get('/admin/requests')->assertRedirect('/admin/login');
});
