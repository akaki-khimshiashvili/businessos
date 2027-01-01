<?php

use App\Enums\AuthCodePurpose;
use App\Enums\ShopRole;
use App\Models\AuthCode;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\DataDeletionRequest;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\User;
use App\Services\Channels\MetaSignedRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Privacy Policy, Terms, the data processing agreement and data deletion: the public pages, Meta's account callbacks,
| exporting and deleting a shop or an account, and the clean-up that keeps the retention periods the policy states.
*/

beforeEach(function () {
    config([
        'services.meta.app_secret' => 'fb-secret',
        'businessos.legal.operator' => ['name' => 'შპს ბიზნესოს', 'id_code' => '400000000', 'address' => 'თბილისი, რუსთაველის 1', 'email' => 'privacy@example.ge'],
    ]);
});

it('shows every legal document to anyone, filled in from the settings', function (string $path, string $locale, string $heading) {
    $this->withCookie('locale', $locale)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Legal/Document')
        ->where('title', $heading)
        ->where('html', fn (string $html): bool => ! str_contains($html, '{{') && ! str_contains($html, '[OPERATOR'))
        ->has('documents', 4));
})->with([
    ['/privacy', 'en', 'Privacy Policy'],
    ['/terms', 'en', 'Terms of Service'],
    ['/dpa', 'en', 'Data Processing Agreement'],
    ['/data-deletion', 'en', 'Data deletion'],
    ['/privacy', 'ka', 'კონფიდენციალურობის პოლიტიკა'],
    ['/terms', 'ka', 'მომსახურების პირობები'],
    ['/dpa', 'ka', 'მონაცემთა დამუშავების ხელშეკრულება'],
    ['/data-deletion', 'ka', 'მონაცემების წაშლა'],
]);

it('states the retention periods the clean-up actually uses, and who runs the service', function () {
    config(['businessos.legal.retention.chat_months' => 18]);

    $this->withCookie('locale', 'en')->get('/privacy')->assertInertia(fn (Assert $page) => $page
        ->where('html', fn (string $html): bool => str_contains($html, '<strong>18 months</strong>')
            && str_contains($html, 'შპს ბიზნესოს')
            && str_contains($html, 'privacy@example.ge')
            && str_contains($html, '180 days')));
});

it('shows a missing operator detail as a visible marker instead of hiding it', function () {
    config(['businessos.legal.operator.id_code' => null]);

    $this->withCookie('locale', 'en')->get('/terms')->assertInertia(fn (Assert $page) => $page
        ->where('html', fn (string $html): bool => str_contains($html, '[OPERATOR ID]')));
});

it('requires accepting the Terms to create a shop, and records the version', function () {
    $data = [
        'shop_name' => 'ნინოს ბუტიკი', 'country' => 'GE', 'name' => 'ნინო ბერიძე', 'email' => 'nino@example.ge', 'phone' => '555 12 34 56',
        'password' => 'Tbilisi-Shop-2026', 'password_confirmation' => 'Tbilisi-Shop-2026',
    ];

    $this->post('/register', $data)->assertSessionHasErrors('terms');

    $this->post('/register', [...$data, 'terms' => '1'])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'nino@example.ge')->sole();
    expect($user->terms_version)->toBe(config('businessos.legal.version'))
        ->and($user->terms_accepted_at)->not->toBeNull();
});

it('stops using the accounts of someone who removed the app in Facebook', function () {
    $connection = ChannelConnection::factory()->create(['meta_user_id' => '9001']);
    $other = ChannelConnection::factory()->create(['meta_user_id' => '9002']);

    $this->post('/meta/deauthorize', ['signed_request' => MetaSignedRequest::make(['user_id' => '9001'], 'fb-secret')])->assertOk();

    $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)->find($connection->id);
    expect($connection->status)->toBe(ChannelConnection::STATUS_ERROR)
        ->and($connection->access_token)->toBeNull()
        ->and(ChannelConnection::withoutGlobalScope(ShopScope::class)->find($other->id)->status)->toBe(ChannelConnection::STATUS_ACTIVE);
});

it('refuses Meta callbacks that are not signed with the app secret', function (string $path) {
    $connection = ChannelConnection::factory()->create(['meta_user_id' => '9001']);

    $this->post($path, ['signed_request' => MetaSignedRequest::make(['user_id' => '9001'], 'wrong-secret')])->assertForbidden();
    $this->post($path, ['signed_request' => 'not-a-signed-request'])->assertForbidden();

    expect(ChannelConnection::withoutGlobalScope(ShopScope::class)->find($connection->id)?->status)->toBe(ChannelConnection::STATUS_ACTIVE);
})->with(['/meta/deauthorize', '/meta/data-deletion']);

it('deletes the connections of someone who asks Meta to delete their data, and shows the status', function () {
    $connection = ChannelConnection::factory()->create(['meta_user_id' => '9001']);
    $chat = ChatConversation::factory()->create(['shop_id' => $connection->shop_id, 'channel_connection_id' => $connection->id]);

    $response = $this->post('/meta/data-deletion', ['signed_request' => MetaSignedRequest::make(['user_id' => '9001'], 'fb-secret')])
        ->assertOk()
        ->assertJsonStructure(['url', 'confirmation_code']);

    $code = $response->json('confirmation_code');

    expect(ChannelConnection::withoutGlobalScope(ShopScope::class)->find($connection->id))->toBeNull()
        ->and($response->json('url'))->toBe(route('legal.data-deletion', ['code' => $code]))
        // The shop's chats are its business records: they stay, without the connection.
        ->and(ChatConversation::withoutGlobalScope(ShopScope::class)->find($chat->id)->channel_connection_id)->toBeNull();

    $this->get('/data-deletion?code='.$code)->assertInertia(fn (Assert $page) => $page
        ->where('lookup.found', true)
        ->where('lookup.code', $code));

    $this->get('/data-deletion?code=NOPE')->assertInertia(fn (Assert $page) => $page->where('lookup.found', false));
});

it('exports all of the shop’s data, and nothing from other shops', function () {
    [$owner, $shop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();

    inShop($shop, fn () => Product::factory()->create(['shop_id' => $shop->id, 'name' => 'შავი კაბა']));
    inShop($shop, fn () => Customer::factory()->create(['shop_id' => $shop->id, 'name' => 'მარიამ ლომიძე']));
    inShop($otherShop, fn () => Customer::factory()->create(['shop_id' => $otherShop->id, 'name' => 'სხვისი მყიდველი']));
    ChannelConnection::factory()->create(['shop_id' => $shop->id]);

    $response = $this->actingAs($owner)->get('/settings/shop/export')->assertOk();
    $export = json_decode($response->streamedContent(), true);

    expect($export['shop']['name'])->toBe($shop->name)
        ->and(array_column($export['products'], 'name'))->toBe(['შავი კაბა'])
        ->and(array_column($export['customers'], 'name'))->toBe(['მარიამ ლომიძე'])
        ->and($export['team'])->toHaveCount(1)
        ->and($response->streamedContent())->not->toContain('სხვისი მყიდველი')
        ->not->toContain('test-token-');
});

it('lets only the owner export or delete the shop', function () {
    [, $shop] = ownerWithShop();
    $staff = staffOf($shop);

    $this->actingAs($staff)->get('/settings/shop/export')->assertForbidden();
    $this->actingAs($staff)->delete('/settings/shop', ['password' => 'password'])->assertForbidden();

    expect(Shop::find($shop->id))->not->toBeNull();
});

it('deletes the shop with all its data and files once the owner confirms with the password', function () {
    Storage::fake(config('filesystems.default'));
    [$owner, $shop] = ownerWithShop();
    $chat = ChatConversation::factory()->create(['shop_id' => $shop->id]);
    Storage::disk(config('filesystems.default'))->put("chat-media/{$shop->id}/photo.jpg", 'jpg');
    Storage::disk(config('filesystems.default'))->put("products/{$shop->id}/dress.jpg", 'jpg');

    $this->actingAs($owner)->delete('/settings/shop', ['password' => 'wrong'])->assertSessionHasErrors('password');
    expect(Shop::find($shop->id))->not->toBeNull();

    $this->actingAs($owner)->delete('/settings/shop', ['password' => 'password'])->assertRedirect();

    expect(Shop::find($shop->id))->toBeNull()
        ->and(ChatConversation::withoutGlobalScope(ShopScope::class)->find($chat->id))->toBeNull()
        ->and(Storage::disk(config('filesystems.default'))->exists("chat-media/{$shop->id}/photo.jpg"))->toBeFalse()
        ->and(Storage::disk(config('filesystems.default'))->exists("products/{$shop->id}/dress.jpg"))->toBeFalse()
        ->and(User::find($owner->id))->not->toBeNull();
});

it('deletes the account with the shops it owns, and only removes it from shops where it is staff', function () {
    [$owner, $ownShop] = ownerWithShop();
    [, $otherShop] = ownerWithShop();
    $otherShop->addMember($owner, ShopRole::Staff);

    $this->actingAs($owner)->delete('/account', ['password' => 'password'])->assertRedirect('/login');

    expect(User::find($owner->id))->toBeNull()
        ->and(Shop::find($ownShop->id))->toBeNull()
        ->and(Shop::find($otherShop->id))->not->toBeNull();
    $this->assertGuest();
});

it('deletes old chats with their files, expired login codes, abandoned imports and old notifications on schedule', function () {
    Storage::fake(config('filesystems.default'));
    $disk = Storage::disk(config('filesystems.default'));
    [$owner, $shop] = ownerWithShop();

    $old = ChatConversation::factory()->create([
        'shop_id' => $shop->id,
        'last_message_at' => now()->subMonths(25),
        'messages' => [['author' => 'n', 'fromShop' => false, 'text' => 'photo', 'time' => null, 'media' => [['type' => 'image', 'path' => "chat-media/{$shop->id}/old.jpg"]]]],
    ]);
    $recent = ChatConversation::factory()->create(['shop_id' => $shop->id, 'last_message_at' => now()->subMonths(23)]);
    $disk->put("chat-media/{$shop->id}/old.jpg", 'jpg');

    $import = ProductImport::factory()->create(['shop_id' => $shop->id, 'created_at' => now()->subDays(8)]);
    $disk->put($import->path, 'csv');

    AuthCode::query()->forceCreate(['user_id' => $owner->id, 'purpose' => AuthCodePurpose::cases()[0], 'code_hash' => str_repeat('a', 64), 'expires_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);
    DataDeletionRequest::factory()->create(['created_at' => now()->subMonths(13)]);
    DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $owner->id, 'shop_id' => $shop->id, 'data' => '{}', 'created_at' => now()->subDays(181), 'updated_at' => now()->subDays(181)]);

    Artisan::call('model:prune');
    Artisan::call('schedule:test', ['--name' => 'prune-notifications']);

    expect(ChatConversation::withoutGlobalScope(ShopScope::class)->find($old->id))->toBeNull()
        ->and(ChatConversation::withoutGlobalScope(ShopScope::class)->find($recent->id))->not->toBeNull()
        ->and($disk->exists("chat-media/{$shop->id}/old.jpg"))->toBeFalse()
        ->and(ProductImport::withoutGlobalScope(ShopScope::class)->find($import->id))->toBeNull()
        ->and($disk->exists($import->path))->toBeFalse()
        ->and(AuthCode::query()->count())->toBe(0)
        ->and(DataDeletionRequest::query()->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('explains the AI consent of a clinic’s patients in every document that touches it', function (string $path, string $locale, string $text) {
    $this->withCookie('locale', $locale)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('html', fn (string $html): bool => str_contains(html_entity_decode($html, ENT_QUOTES), $text)));
})->with([
    ['/privacy', 'en', 'writes that they are under 18'], ['/privacy', 'ka', 'დაწერს, რომ 18 წლის არ არის'],
    ['/terms', 'en', 'confirms that they are 18 or older'], ['/terms', 'ka', 'დაადასტურებს, რომ 18 წლის ან მეტისაა'],
    ['/dpa', 'en', 'before it reads anything'], ['/dpa', 'ka', 'სანამ ის რამეს წაიკითხავს'],
]);

it('tells clinics in the agreement that the service history is kept and that they inform patients they book themselves', function (string $locale, string $text) {
    $this->withCookie('locale', $locale)->get('/dpa')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('html', fn (string $html): bool => str_contains(html_entity_decode($html, ENT_QUOTES), $text)));
})->with([
    ['en', "keeps one line of each completed visit in the patient's history"], ['en', 'at reception or by phone'],
    ['ka', 'ვიზიტის ერთ ჩანაწერს პაციენტის ისტორიაში'], ['ka', 'მიმღებში ან ტელეფონით'],
]);

it('covers bookings, who handles a chat, kept contacts and website hosting in the policies', function (string $path, string $locale, string $text) {
    $this->withCookie('locale', $locale)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('html', fn (string $html): bool => str_contains(html_entity_decode($html, ENT_QUOTES), $text)));
})->with([
    ['/privacy', 'en', 'at reception or by phone'], ['/privacy', 'ka', 'მიმღებში თუ ტელეფონით'],
    ['/privacy', 'en', 'is handling a chat'], ['/privacy', 'ka', 'უძღვება ჩატს'],
    ['/privacy', 'en', "stay in the business's contacts"], ['/privacy', 'ka', 'ბიზნესის კონტაქტებში რჩება'],
    ['/privacy', 'en', 'Netlify'], ['/privacy', 'ka', 'Netlify'],
    ['/terms', 'en', "stay in the patient's history until you delete them"], ['/terms', 'ka', 'პაციენტის ისტორიაში რჩება, სანამ არ წაშლით'],
]);
