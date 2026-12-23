<?php

use App\Enums\ConsentAnswer;
use App\Enums\ShopRole;
use App\Enums\Support\SupportCategory;
use App\Enums\Support\SupportStatus;
use App\Mail\OpsAlertMail;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\SupportRequest;
use App\Models\User;
use App\Notifications\SupportReplyNotification;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Assistant\ConsentWords;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| A clinic asks for its own first message to patients; nothing changes until BusinessOS approves it in the console.
*/

beforeEach(function () {
    Mail::fake();
    Notification::fake();
});

/**
 * @return array{0: User, 1: Shop}
 */
function clinicWithOwner(): array
{
    $owner = User::factory()->create(['locale' => 'en']);
    $shop = Shop::factory()->clinic()->create(['name' => 'Smile', 'settings' => ['ai_replies' => true]]);
    $shop->addMember($owner, ShopRole::Owner);

    return [$owner, $shop];
}

function askForFirstMessage(User $user, array $texts): TestResponse
{
    return test()->actingAs($user)->post(route('settings.shop.first-message'), ['texts' => $texts]);
}

function firstMessageRequest(): SupportRequest
{
    return SupportRequest::withoutGlobalScope(ShopScope::class)->sole();
}

function decideFirstMessage(array $data, ?SupportRequest $request = null): TestResponse
{
    return asAdmin(adminUser())->post(route('admin.requests.decide', ($request ?? firstMessageRequest())->id), $data);
}

it('sends the change for approval and leaves the message as it is', function () {
    $admin = adminUser();
    [$owner, $shop] = clinicWithOwner();
    $before = ChatConsentGate::question($shop, 'ka');

    askForFirstMessage($owner, ['ka' => ' გამარჯობა, აქ Smile! ', 'en' => '', 'ru' => null])->assertSessionHasNoErrors();

    $request = firstMessageRequest();
    expect($request->category)->toBe(SupportCategory::FirstMessage)
        ->and($request->shop_id)->toBe($shop->id)
        ->and($request->proposal)->toEqual(['texts' => ['ka' => 'გამარჯობა, აქ Smile!'], 'decision' => null])
        ->and(ChatConsentGate::question($shop->fresh(), 'ka'))->toBe($before);
    Mail::assertSent(OpsAlertMail::class, fn (OpsAlertMail $mail): bool => $mail->hasTo($admin->email) && str_contains($mail->envelope()->subject, 'First message to patients from Smile'));

    $this->actingAs($owner)->get(route('settings.shop'))->assertInertia(fn (Assert $page) => $page
        ->where('details.fixedIntro', ChatConsentGate::question($shop, app()->getLocale()))
        ->where('firstMessage.pending.id', $request->id)
        ->where('firstMessage.pending.texts.ka', 'გამარჯობა, აქ Smile!'));
});

it('uses the new greeting once approved, always with the consent question and its link', function () {
    [$owner, $shop] = clinicWithOwner();
    $english = ChatConsentGate::question($shop, 'en');
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!']);

    decideFirstMessage(['approve' => true])->assertSessionHasNoErrors();

    $shop->refresh();
    expect(ChatConsentGate::question($shop, 'ka'))->toStartWith("გამარჯობა, აქ Smile!\n\nთანახმა ხართ")->toEndWith(ChatConsentGate::pageUrl($shop, 'ka'))
        ->and(ChatConsentGate::question($shop, 'en'))->toBe($english)
        ->and($shop->settings['ai_replies'])->toBeTrue()
        ->and(firstMessageRequest()->status)->toBe(SupportStatus::Done)
        ->and(firstMessageRequest()->messages()->sole()->from_admin)->toBeTrue();
    Notification::assertSentTo($owner, SupportReplyNotification::class);

    // The greeting follows the clinic's name.
    $shop->update(['name' => 'Bright']);
    expect(ChatConsentGate::question($shop, 'ka'))->toStartWith('გამარჯობა, აქ Bright!');
});

it('changes nothing when declined, and says why', function () {
    [$owner, $shop] = clinicWithOwner();
    $before = ChatConsentGate::question($shop, 'ka');
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!']);

    decideFirstMessage(['approve' => false])->assertSessionHasErrors('reply');
    expect(firstMessageRequest()->hasOpenProposal())->toBeTrue();

    decideFirstMessage(['approve' => false, 'reply' => 'Please say it is an AI.'])->assertSessionHasNoErrors();

    expect(ChatConsentGate::question($shop->fresh(), 'ka'))->toBe($before)
        ->and(firstMessageRequest()->status)->toBe(SupportStatus::Declined)
        ->and(firstMessageRequest()->messages()->sole()->body)->toBe('Please say it is an AI.');
    Notification::assertSentTo($owner, SupportReplyNotification::class);

    // Declined is final: approving it afterwards does nothing. The clinic can ask again.
    decideFirstMessage(['approve' => true]);
    expect(ChatConsentGate::question($shop->fresh(), 'ka'))->toBe($before);
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, მე AI ვარ!'])->assertSessionHasNoErrors();
    expect(SupportRequest::withoutGlobalScope(ShopScope::class)->count())->toBe(2);
});

it('takes one change at a time', function () {
    [$owner] = clinicWithOwner();
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!']);
    askForFirstMessage($owner, ['ka' => 'სხვა შეტყობინება აქ']);

    expect(firstMessageRequest()->proposal['texts']['ka'])->toBe('გამარჯობა, აქ Smile!');
});

it('does not approve a change the clinic took back', function () {
    [$owner, $shop] = clinicWithOwner();
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!']);
    $this->actingAs($owner)->post(route('support.close', firstMessageRequest()->id));

    decideFirstMessage(['approve' => true]);

    expect($shop->fresh()->settings)->not->toHaveKey('first_message');
});

it('checks the text', function (array $texts, string $field) {
    [$owner] = clinicWithOwner();

    askForFirstMessage($owner, $texts)->assertSessionHasErrors($field);
    expect(SupportRequest::withoutGlobalScope(ShopScope::class)->count())->toBe(0);
})->with([
    'nothing written' => [['ka' => ' ', 'en' => null], 'texts.ka'],
    'a link' => [['ka' => 'გამარჯობა, ნახეთ https://example.com'], 'texts.ka'],
    'code' => [['en' => 'Hello <b>there</b> friend'], 'texts.en'],
    'too long' => [['ru' => str_repeat('а', 301)], 'texts.ru'],
    'another language' => [['ka' => 'გამარჯობა, აქ Smile!', 'de' => 'Guten Tag zusammen'], 'texts'],
]);

it('is only for the owner of a clinic, and only decided in the console', function () {
    [$owner, $shop] = clinicWithOwner();
    askForFirstMessage(staffOf($shop), ['ka' => 'გამარჯობა, აქ Smile!'])->assertForbidden();
    [$shopOwner] = ownerWithShop();
    askForFirstMessage($shopOwner, ['ka' => 'გამარჯობა, აქ Smile!']);
    expect(SupportRequest::withoutGlobalScope(ShopScope::class)->count())->toBe(0);

    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!']);
    $this->actingAs($owner)->post(route('admin.requests.decide', firstMessageRequest()->id), ['approve' => true])->assertRedirect('/admin/login');
    // Neither the settings form nor "Help and ideas" is a way around it.
    $this->put(route('settings.shop.update'), ['name' => 'Smile', 'first_message' => ['texts' => ['ka' => 'x']]]);
    $this->post('/support', ['category' => 'first_message', 'subject' => 'Change it', 'message' => 'Please change it now'])->assertSessionHasErrors('category');

    expect($shop->fresh()->settings)->not->toHaveKey('first_message');
});

it('shows the console what patients read now and what the clinic wants', function () {
    [$owner] = clinicWithOwner();
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!']);

    asAdmin(adminUser())->get(route('admin.requests.show', firstMessageRequest()->id))->assertInertia(fn (Assert $page) => $page
        ->where('request.proposal.open', true)
        ->has('request.proposal.languages', 3)
        ->where('request.proposal.languages.0.proposed', 'გამარჯობა, აქ Smile!')
        ->where('request.proposal.languages.1.proposed', null));
});

it('tells patients to answer yes or no in their language, and reads exactly those words', function (string $locale, string $yes, string $no) {
    [$owner, $shop] = clinicWithOwner();
    askForFirstMessage($owner, ['ka' => 'გამარჯობა, აქ Smile!', 'en' => 'Hello from Smile!', 'ru' => 'Здравствуйте, это Smile!']);
    $standard = ChatConsentGate::question($shop, $locale);
    decideFirstMessage(['approve' => true]);

    foreach ([$standard, ChatConsentGate::question($shop->fresh(), $locale)] as $question) {
        expect($question)->toContain($yes)->toContain($no)->toEndWith(ChatConsentGate::pageUrl($shop, $locale));
    }

    expect(ConsentWords::read($yes, true))->toBe(ConsentAnswer::Granted)
        ->and(ConsentWords::read($no, true))->toBe(ConsentAnswer::Declined);
})->with([['ka', '„კი“', '„არა“'], ['en', '“yes”', '“no”'], ['ru', '«да»', '«нет»']]);
