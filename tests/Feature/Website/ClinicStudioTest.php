<?php

use App\Enums\WebsiteTemplate;
use App\Jobs\PublishWebsite;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Models\User;
use App\Services\Website\ClinicLook;
use App\Services\Website\ClinicSiteBundle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The clinic website's Studio: a design is the starting point, and the owner may change the accent, fonts, corners,
| first theme and text size, a few words, and which sections show. A draft is only for the editor; saving puts it on the
| site (and online again); the page keeps every colour readable whatever the accent.
*/

/**
 * A clinic with a service and a doctor, and its owner.
 *
 * @return array{0: User, 1: Shop}
 */
function studioClinic(): array
{
    [$owner, $shop] = bookingClinic();
    $shop->update(['name' => 'Smile Clinic', 'phone' => '+995322000000', 'address' => 'Rustaveli 1', 'booking_slug' => 'smile', 'booking_page_enabled' => true]);
    $service = clinicService($shop, 30, ['name' => 'Check-up', 'price' => 5000]);
    clinicDoctor($shop, [$service], ['name' => 'Dr Giorgi']);

    return [$owner, $shop->refresh()];
}

function studioSite(Shop $shop, array $attributes = []): ShopWebsite
{
    return ShopWebsite::factory()->live()->create(['shop_id' => $shop->id, 'template' => WebsiteTemplate::Clinic, 'subdomain' => 'smile-clinic', ...$attributes]);
}

/**
 * @return array<string, mixed>
 */
function studioPayload(array $overrides = []): array
{
    return [
        'template' => 'clinic-soft',
        'look' => ['accent' => '#2563EB', 'headingFont' => 'serif', 'bodyFont' => 'humanist', 'corners' => 'round', 'theme' => 'dark', 'textSize' => 'large'],
        'words' => ['headline' => 'Smiles for everyone', 'tagline' => 'Gentle dentistry', 'about' => 'We care.', 'ctaLabel' => 'Reserve a visit'],
        'sections' => ['doctors' => true, 'services' => true, 'search' => true, 'hours' => true],
        ...$overrides,
    ];
}

function clinicPage(ShopWebsite $website, array $overrides = [], bool $preview = false): string
{
    return app(ClinicSiteBundle::class)->page($website, live: false, template: WebsiteTemplate::from($overrides['template'] ?? $website->template->value), state: ClinicLook::clean($overrides['look'] ?? [], $overrides['words'] ?? [], $overrides['sections'] ?? []), preview: $preview);
}

it('opens the Studio for an owner with the draft, the saved values, the designs and the options', function () {
    [$owner, $shop] = studioClinic();
    $website = studioSite($shop, ['template' => WebsiteTemplate::ClinicEditorial, 'settings' => ['published_template' => 'clinic-editorial', 'tagline' => 'Old line', 'about' => null, 'look' => ['accent' => '#7c2d2d', 'bogus' => 'x']]]);

    $response = $this->actingAs($owner)->get(route('clinic-website.studio'));
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Website/ClinicStudio')
        ->where('website.exists', true)->where('website.subdomain', 'smile-clinic')->where('website.publishedTemplate', 'clinic-editorial')->where('website.isPublic', true)->where('website.draftSavedAt', null)
        ->where('values.template', 'clinic-editorial')->where('values.look.accent', '#7c2d2d')->where('values.look.corners', null)
        ->where('values.words.tagline', 'Old line')->where('values.words.headline', '')->where('values.sections.search', true)
        ->where('saved.words.tagline', 'Old line')
        ->has('designs', 4)->where('designs.0.value', 'clinic')->where('designs.0.defaults.accent', '#0f766e')->where('designs.3.defaults.accent', '#c8f23a')->where('designs.1.defaults.headingFont', 'serif')
        ->has('options.fonts', 10)->where('options.fonts.0.id', 'sans')->where('options.fonts.3.web', true)->where('options.fontsHref', fn ($href) => str_contains($href, 'family=Inter'))->has('options.accents', 12)->has('options.corners', 3)->has('options.themes', 3)->has('options.textSizes', 3)
        ->where('limits.headline', 60)->where('limits.ctaLabel', 24)->where('canManage', true)
        ->where('previewUrl', '/clinic-website/preview')->where('clinic.name', 'Smile Clinic'));

    // A draft takes the place of the saved values in the Studio, and the saved ones stay available.
    $this->actingAs($owner)->postJson(route('clinic-website.draft.save'), studioPayload())->assertNoContent();
    $this->actingAs($owner)->get(route('clinic-website.studio'))->assertInertia(fn (Assert $page) => $page
        ->where('values.template', 'clinic-soft')->where('values.look.accent', '#2563eb')->where('values.words.headline', 'Smiles for everyone')
        ->where('saved.template', 'clinic-editorial')->where('saved.look.accent', '#7c2d2d')->where('website.draftSavedAt', fn ($at) => $at !== null));
    expect($website->refresh()->template)->toBe(WebsiteTemplate::ClinicEditorial);
});

it('works before the first deploy and keeps staff read-only and shop owners out', function () {
    [$owner, $shop] = studioClinic();

    $this->actingAs($owner)->get(route('clinic-website.studio'))->assertInertia(fn (Assert $page) => $page
        ->where('website.exists', false)->where('website.url', null)->where('values.template', 'clinic')->where('values.sections.hours', true)->where('canManage', true));
    $this->actingAs($owner)->postJson(route('clinic-website.draft.save'), studioPayload())->assertNotFound();

    $staff = staffOf($shop);
    $this->actingAs($staff)->get(route('clinic-website.studio'))->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($staff)->postJson(route('clinic-website.draft.save'), studioPayload())->assertForbidden();
    $this->actingAs($staff)->deleteJson(route('clinic-website.draft.discard'))->assertForbidden();
    $this->actingAs($staff)->put(route('clinic-website.studio.save'), studioPayload())->assertForbidden();

    [$shopOwner] = ownerWithShop();
    $this->actingAs($shopOwner)->get(route('clinic-website.studio'))->assertNotFound();
});

it('keeps a draft out of the published page and throws it away on request', function () {
    [$owner, $shop] = studioClinic();
    $website = studioSite($shop);
    Http::fake();

    $before = app(ClinicSiteBundle::class)->files($website)['index.html'];
    $this->actingAs($owner)->postJson(route('clinic-website.draft.save'), studioPayload())->assertNoContent();
    $website->refresh();

    expect($website->settings['draft']['look']['accent'])->toBe('#2563eb')->and($website->settings['draft']['saved_at'])->toBeString()
        ->and($website->template)->toBe(WebsiteTemplate::Clinic)->and($website->settings)->not->toHaveKey('look')
        ->and(app(ClinicSiteBundle::class)->files($website)['index.html'])->toBe($before)->and($before)->not->toContain('Smiles for everyone');

    $this->actingAs($owner)->get(route('clinic-website.preview'))->assertSee('Smiles for everyone')->assertSee('Reserve a visit');
    $this->actingAs($owner)->get(route('clinic-website.preview', ['saved' => 1]))->assertDontSee('Smiles for everyone');

    $this->actingAs($owner)->deleteJson(route('clinic-website.draft.discard'))->assertNoContent();
    expect($website->refresh()->settings)->not->toHaveKey('draft');
    Http::assertNothingSent();
});

it('saves the Studio on the site, clears the draft and publishes again only a public site on an outside host', function () {
    Queue::fake();
    [$owner, $shop] = studioClinic();
    $local = studioSite($shop);

    $this->actingAs($owner)->postJson(route('clinic-website.draft.save'), studioPayload());
    $this->actingAs($owner)->put(route('clinic-website.studio.save'), studioPayload())->assertRedirect()->assertSessionHasNoErrors();

    $local->refresh();
    expect($local->template)->toBe(WebsiteTemplate::ClinicSoft)->and($local->settings)->not->toHaveKey('draft')
        ->and($local->settings['look'])->toBe(['accent' => '#2563eb', 'headingFont' => 'serif', 'bodyFont' => 'humanist', 'corners' => 'round', 'theme' => 'dark', 'textSize' => 'large'])
        ->and($local->settings['words']['headline'])->toBe('Smiles for everyone')->and($local->tagline())->toBe('Gentle dentistry')
        ->and($local->status)->toBe(ShopWebsite::LIVE);
    Queue::assertNothingPushed();

    $local->update(['host' => 'netlify']);
    $this->actingAs($owner)->put(route('clinic-website.studio.save'), studioPayload(['words' => ['headline' => 'Another headline']]))->assertRedirect();
    expect($local->refresh()->status)->toBe(ShopWebsite::PUBLISHING);
    Queue::assertPushed(PublishWebsite::class, 1);

    $local->update(['status' => ShopWebsite::OFFLINE]);
    $this->actingAs($owner)->put(route('clinic-website.studio.save'), studioPayload(['words' => ['headline' => 'Third']]))->assertRedirect();
    Queue::assertPushed(PublishWebsite::class, 1);
});

it('refuses bad values and strips what is unknown', function () {
    [$owner, $shop] = studioClinic();
    $website = studioSite($shop);

    foreach ([
        ['look' => ['accent' => 'blue']],
        ['look' => ['accent' => '#12345']],
        ['look' => ['secondary' => 'red']],
        ['look' => ['background' => '#fff']],
        ['look' => ['text' => 'rgb(0,0,0)']],
        ['look' => ['band' => '#12345g']],
        ['look' => ['headingFont' => 'comic']],
        ['look' => ['corners' => 'pointy']],
        ['look' => ['theme' => 'sepia']],
        ['look' => ['textSize' => 'huge']],
        ['words' => ['headline' => str_repeat('a', 61)]],
        ['words' => ['tagline' => str_repeat('a', 121)]],
        ['words' => ['about' => str_repeat('a', 601)]],
        ['words' => ['ctaLabel' => str_repeat('a', 25)]],
        ['template' => 'atelier'],
    ] as $bad) {
        $this->actingAs($owner)->putJson(route('clinic-website.studio.save'), studioPayload($bad))->assertUnprocessable();
        $this->actingAs($owner)->postJson(route('clinic-website.draft.save'), studioPayload($bad))->assertUnprocessable();
    }

    $this->actingAs($owner)->putJson(route('clinic-website.studio.save'), studioPayload(['look' => ['accent' => '#ABCDEF', 'headingFont' => null, 'sneaky' => '<script>'], 'words' => ['headline' => "  Two \n lines  ", 'tagline' => '   '], 'sections' => ['doctors' => false, 'unknown' => false]]))->assertRedirect();

    $website->refresh();
    expect($website->settings['look'])->toBe(['accent' => '#abcdef'])
        ->and($website->settings['words'])->toBe(['headline' => 'Two lines', 'tagline' => null, 'about' => null, 'ctaLabel' => null])
        ->and($website->settings['sections'])->toBe(['doctors' => false, 'services' => true, 'search' => true, 'hours' => true]);
});

it('treats the tagline and about written before the Studio as words, and the old form writes the same place', function () {
    [$owner, $shop] = studioClinic();
    $website = studioSite($shop, ['settings' => ['tagline' => 'Old line', 'about' => 'Old about']]);

    expect(ClinicLook::saved($website)['words'])->toMatchArray(['tagline' => 'Old line', 'about' => 'Old about', 'headline' => null])
        ->and(app(ClinicSiteBundle::class)->files($website)['index.html'])->toContain('Old line')->toContain('Old about');

    $this->actingAs($owner)->get(route('clinic-website.index'))->assertInertia(fn (Assert $page) => $page->where('website.tagline', 'Old line')->where('studioUrl', '/clinic-website/studio'));

    $this->actingAs($owner)->put(route('clinic-website.update'), ['tagline' => 'New line', 'about' => ''])->assertSessionHasNoErrors();
    $website->refresh();
    expect($website->settings['words'])->toMatchArray(['tagline' => 'New line', 'about' => null])->and($website->settings['tagline'])->toBeNull()
        ->and($website->about())->toBeNull();

    $this->actingAs($owner)->get(route('clinic-website.studio'))->assertInertia(fn (Assert $page) => $page->where('values.words.tagline', 'New line')->where('values.words.about', ''));
});

it('draws the headline, button words, accent, fonts, corners, theme and size in every design', function (string $design) {
    [, $shop] = studioClinic();
    $website = studioSite($shop, ['template' => WebsiteTemplate::from($design)]);

    $page = clinicPage($website, studioPayload(['template' => $design]));
    $h1 = '<h1 data-edit="headline">Smiles for everyone</h1>';

    expect($page)->toContain($h1)->toContain('<title>Smile Clinic</title>')
        ->toContain('>Reserve a visit</a>')
        ->toContain('<style id="look-override">')->toContain('--accent:#2563eb;')->toContain('--on-accent:#ffffff;')
        ->toContain('--font-display:'.ClinicLook::FONTS['serif']['stack'].';')->toContain('--font-body:'.ClinicLook::FONTS['humanist']['stack'].';')
        ->toContain('--r-pill:')->toContain('font-size:112.5%;')
        ->toContain('data-theme="dark"')->toContain("D = 'dark'")
        ->toContain('data-template="'.$design.'"')->not->toContain('data-preview')->not->toContain('clinic-studio');

    // Without choices the page is the design as it was.
    $plain = clinicPage($website, ['template' => $design]);
    expect($plain)->not->toContain('look-override')->not->toContain('" data-theme=')->toContain('>Smile Clinic</h1>')->not->toContain('Reserve a visit')->toContain('data-edit="cta"');
})->with(['clinic', 'clinic-editorial', 'clinic-soft', 'clinic-bold']);

it('leaves a hidden section out of the published page and keeps booking working', function () {
    [, $shop] = studioClinic();
    $website = studioSite($shop);

    $page = clinicPage($website, ['sections' => ['doctors' => false, 'services' => false, 'search' => false, 'hours' => false]]);

    expect($page)->not->toContain('id="doctors"')->not->toContain('id="services"')->not->toContain('id="finder"')->not->toContain('id="q"')
        ->not->toContain('Opening hours')->not->toContain('data-nav="doctors"')->not->toContain('data-nav="services"')->not->toContain('data-trust="doctors"')
        ->toContain('id="heroCta"')->toContain('data-book-api=')->toContain('data-book data-edit="cta"')->toContain('id="catalog"')->toContain('id="band"')
        ->toContain('Rustaveli 1');

    $only = clinicPage($website, ['sections' => ['doctors' => false]]);
    expect($only)->not->toContain('id="doctors"')->toContain('id="services"')->toContain('Check-up')->toContain('id="finder"');

    // The live refresh of a deployed site follows what is saved.
    $website->update(['settings' => ['sections' => ['doctors' => false]]]);
    expect(app(ClinicSiteBundle::class)->catalogHtml($website))->not->toContain('id="doctors"')->toContain('id="services"');
});

it('keeps sections in a preview, switched off, and listens for the editor there only', function () {
    [$owner, $shop] = studioClinic();
    $website = studioSite($shop);

    $page = clinicPage($website, ['sections' => ['doctors' => false, 'search' => false]], preview: true);

    expect($page)->toContain('id="doctors"')->toContain('data-section="doctors" data-off')->toContain('data-section="search" data-off')
        ->toContain("'clinic-studio'")->toContain('clinic-preview-ready')->toContain('clinic-preview-reload')
        ->toContain('data-look-defaults=')->toContain('id="look-override"');

    $this->actingAs($owner)->get(route('clinic-website.preview'))->assertSee('clinic-preview-ready', false);
    expect(app(ClinicSiteBundle::class)->files($website)['index.html'])->not->toContain('clinic-preview-ready')->not->toContain('data-look-defaults');
});

it('previews a look held only by the editor before the first deploy, without saving or calling out', function () {
    [$owner, $shop] = studioClinic();
    Http::fake();
    $state = rtrim(strtr(base64_encode(json_encode(['template' => 'clinic-bold', 'look' => ['accent' => '#dc2626', 'corners' => 'sharp'], 'words' => ['headline' => 'Hello there', 'ctaLabel' => 'Call dibs'], 'sections' => ['doctors' => false]])), '+/', '-_'), '=');

    $this->actingAs($owner)->get(route('clinic-website.preview', ['state' => $state]))->assertOk()
        ->assertSee('Hello there')->assertSee('Call dibs')->assertSee('--accent:#dc2626;', false)->assertSee('data-template="clinic-bold"', false)->assertSee('data-section="doctors" data-off', false);
    $this->actingAs($owner)->get(route('clinic-website.preview', ['template' => 'clinic-soft', 'state' => $state]))->assertSee('data-template="clinic-soft"', false);
    $this->actingAs($owner)->get(route('clinic-website.preview', ['state' => '!!']))->assertUnprocessable();
    $this->actingAs($owner)->get(route('clinic-website.preview', ['state' => rtrim(strtr(base64_encode(json_encode(['words' => ['about' => str_repeat('x', 5000)]])), '+/', '-_'), '=')]))->assertUnprocessable();

    expect(inShop($shop, fn () => ShopWebsite::query()->count()))->toBe(0);
    Http::assertNothingSent();
});

it('creates the site with the look, words and sections sent with the first deploy', function () {
    [$owner, $shop] = studioClinic();

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic', ...studioPayload(['look' => ['accent' => '#16A34A', 'bogus' => 'x'], 'sections' => ['hours' => false]])])->assertSessionHasNoErrors();

    $website = inShop($shop, fn () => ShopWebsite::query()->sole());
    expect($website->template)->toBe(WebsiteTemplate::ClinicSoft)->and($website->settings['look'])->toBe(['accent' => '#16a34a'])
        ->and($website->settings['words']['ctaLabel'])->toBe('Reserve a visit')->and($website->settings['sections']['hours'])->toBeFalse()
        ->and(app(ClinicSiteBundle::class)->files($website)['index.html'])->toContain('Smiles for everyone')->not->toContain('Opening hours');

    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic', 'look' => ['accent' => 'nope']])->assertSessionHasErrors('look.accent');
    $this->actingAs($owner)->post(route('clinic-website.publish'), ['subdomain' => 'smile-clinic', 'template' => 'clinic-bold', 'look' => ['accent' => '#dc2626']])->assertSessionHasNoErrors();
    expect($website->refresh()->settings['look'])->toBe(['accent' => '#dc2626'])->and($website->template)->toBe(WebsiteTemplate::ClinicSoft);
});

it('keeps every text and button readable whatever the accent, in light and dark, in every design', function (string $accent) {
    foreach (WebsiteTemplate::clinicOptions() as $design) {
        $spec = ClinicLook::spec($design);
        $tokens = ClinicLook::tokens(['accent' => $accent], $design);

        foreach (['light' => 0, 'dark' => 1] as $mode => $index) {
            $vars = $tokens[$mode];
            $pairs = [
                'accent-ink on the page' => [$vars['--accent-ink'], $spec['bg'][$index]],
                'accent-ink on the recessed band' => [$vars['--accent-ink'], $spec['surface'][$index]],
                'on-accent on the accent' => [$vars['--on-accent'], $vars['--accent']],
            ];

            if (isset($vars['--btn-bg'])) {
                $pairs['button'] = [$vars['--btn-ink'], $vars['--btn-bg']];
            }

            if (isset($vars['--band'])) {
                $pairs['closing band'] = [$vars['--on-band'], $vars['--band']];
            }

            if (isset($vars['--t1'])) {
                $pairs['chip'] = [$mode === 'light' ? '#231f2e' : '#f3f0fa', $vars['--t1']];
            }

            foreach ($pairs as $name => [$text, $background]) {
                expect(ClinicLook::contrast($text, $background))->toBeGreaterThanOrEqual(4.5, "$design->value $mode $accent: $name ($text on $background)");
            }
        }
    }
})->with(['#ffeb3b', '#f5f5dc', '#0a1a3a', '#dc2626', '#ffffff', '#000000', '#c8f23a', '#2563eb']);

it('knows the contrast maths', function () {
    expect(ClinicLook::contrast('#000000', '#ffffff'))->toBeGreaterThan(20.9)->and(ClinicLook::contrast('#777777', '#777777'))->toBe(1.0)
        ->and(ClinicLook::onAccent('#ffeb3b'))->toBe('#0b0b0c')->and(ClinicLook::onAccent('#0a1a3a'))->toBe('#ffffff')
        ->and(ClinicLook::mix('#000000', '#ffffff', .5))->toBe('#808080');
});

/**
 * Every awkward colour the contrast checks run through.
 *
 * @return array<string, array<string, string>>
 */
function awkwardLooks(): array
{
    return [
        'white page, mid-grey text' => ['background' => '#ffffff', 'text' => '#888888', 'accent' => '#ffeb3b', 'secondary' => '#ffffff', 'band' => '#ffffff'],
        'black page, black text' => ['background' => '#000000', 'text' => '#000000', 'accent' => '#000000', 'secondary' => '#000000', 'band' => '#000000'],
        'yellow page, yellow text' => ['background' => '#ffeb3b', 'text' => '#ffee58', 'accent' => '#ffeb3b', 'secondary' => '#ffeb3b', 'band' => '#ffeb3b'],
        'mid-grey everything' => ['background' => '#777777', 'text' => '#808080', 'accent' => '#7f7f7f', 'secondary' => '#7a7a7a', 'band' => '#767676'],
        'text only' => ['text' => '#9a9a9a'],
        'background only' => ['background' => '#0a1a3a'],
        'second button only' => ['secondary' => '#c8f23a'],
        'band only' => ['band' => '#f5f5dc'],
    ];
}

it('validates the new colours, lowercases them and drops what is invalid', function () {
    expect(ClinicLook::clean(['secondary' => '#ABCDEF', 'background' => '#FFFFFF', 'text' => '#123456', 'band' => '#0A0B0C'])['look'])
        ->toBe(['secondary' => '#abcdef', 'background' => '#ffffff', 'text' => '#123456', 'band' => '#0a0b0c'])
        ->and(ClinicLook::clean(['secondary' => 'red', 'background' => '#fff', 'text' => 12, 'band' => null, 'accent' => '#12345'])['look'])->toBe([])
        ->and(ClinicLook::KEYS)->toBe(['accent', 'secondary', 'background', 'text', 'band', 'headingFont', 'bodyFont', 'corners', 'theme', 'textSize']);

    [$owner, $shop] = studioClinic();
    $website = studioSite($shop);
    $this->actingAs($owner)->putJson(route('clinic-website.studio.save'), studioPayload(['look' => ['secondary' => '#2563EB', 'background' => '#F8F8F8', 'text' => '#222222', 'band' => '#16A34A', 'accent' => null, 'headingFont' => 'playfair', 'bodyFont' => 'inter']]))->assertRedirect();

    expect($website->refresh()->settings['look'])->toBe(['secondary' => '#2563eb', 'background' => '#f8f8f8', 'text' => '#222222', 'band' => '#16a34a', 'headingFont' => 'playfair', 'bodyFont' => 'inter']);
    $this->actingAs($owner)->get(route('clinic-website.studio'))->assertInertia(fn (Assert $page) => $page
        ->where('values.look.secondary', '#2563eb')->where('values.look.band', '#16a34a')->where('values.look.accent', null)
        ->where('designs.0.defaults.background', '#fbfcfb')->where('designs.0.defaults.text', '#0e1514')->where('designs.0.defaults.secondary', '#0f766e')->has('designs.1.defaults.band'));
});

it('writes the second button, background, text and band as variables in every design', function (string $design) {
    $look = ['accent' => '#2563eb', 'secondary' => '#d97706', 'background' => '#f4efe6', 'text' => '#223344', 'band' => '#1e293b'];
    $css = ClinicLook::css($look, $design);

    expect($css)->toContain('--quiet-bg:')->toContain('--quiet-ink:')->toContain('--bg:#f4efe6;')->toContain('--surface:')->toContain('--card:')->toContain('--ink:')->toContain('--muted:')
        ->toContain('--band:#1e293b;')->toContain('--on-band:#ffffff;')->toContain('html[data-theme="dark"]{');

    $tokens = ClinicLook::tokens($look, $design);
    // Dark mode is a dark shade of the owner's background, never the background itself.
    expect($tokens['dark']['--bg'])->not->toBe('#f4efe6')->and(ClinicLook::luminance($tokens['dark']['--bg']))->toBeLessThan(.05);

    // Nothing is written for a colour the owner left to the design.
    expect(ClinicLook::css(['accent' => '#2563eb'], $design))->not->toContain('--quiet-bg')->not->toContain('--ink:')->not->toContain('--bg:');
    expect(ClinicLook::css([], $design))->toBe('');

    $page = clinicPage(studioSite(studioClinic()[1], ['template' => WebsiteTemplate::from($design)]), ['template' => $design, 'look' => $look]);
    expect($page)->toContain('--quiet-bg:')->toContain('<meta name="theme-color" content="#f4efe6" media="(prefers-color-scheme: light)">');
})->with(['clinic', 'clinic-editorial', 'clinic-soft', 'clinic-bold']);

it('keeps text, buttons, the second button and the band readable for awkward colours, in light and dark, in every design', function (string $name) {
    $look = ClinicLook::clean(awkwardLooks()[$name])['look'];

    foreach (WebsiteTemplate::clinicOptions() as $design) {
        $spec = ClinicLook::spec($design);

        foreach (['light' => 0, 'dark' => 1] as $mode => $index) {
            $vars = ClinicLook::tokens($look, $design)[$mode];
            $bg = $vars['--bg'] ?? $spec['bg'][$index];
            $surface = $vars['--surface'] ?? $spec['surface'][$index];
            $card = $vars['--card'] ?? $spec['card'][$index];
            $ink = $vars['--ink'] ?? $spec['text'][$index];
            $pairs = ['ink on the page' => [$ink, $bg], 'ink on the recessed band' => [$ink, $surface], 'ink on a card' => [$ink, $card]];

            foreach (array_filter([$vars['--t2'] ?? null, $vars['--t3'] ?? null, $vars['--t4'] ?? null, $vars['--t1'] ?? null]) as $index2 => $chip) {
                $pairs['ink on chip '.$index2] = [$ink, $chip];
            }

            if (isset($vars['--muted'])) {
                $pairs += ['muted on the page' => [$vars['--muted'], $bg], 'muted on a card' => [$vars['--muted'], $card]];
            }

            if (isset($vars['--accent'])) {
                $pairs += ['accent-ink on the page' => [$vars['--accent-ink'], $bg], 'on-accent' => [$vars['--on-accent'], $vars['--accent']]];
            }

            if (isset($vars['--btn-bg'])) {
                $pairs['button'] = [$vars['--btn-ink'], $vars['--btn-bg']];
            }

            if (isset($vars['--quiet-bg'])) {
                $pairs['second button'] = [$vars['--quiet-ink'], $vars['--quiet-bg']];
            }

            if (isset($vars['--band'])) {
                $pairs['closing band'] = [$vars['--on-band'], $vars['--band']];
                $pairs['light button in the band'] = [$vars['--band'], $vars['--on-band']];
            }

            foreach ($pairs as $pair => [$text, $background]) {
                expect(ClinicLook::contrast($text, $background))->toBeGreaterThanOrEqual(4.5, "$design->value $mode [{$name}]: $pair ($text on $background)");
            }
        }
    }
})->with(fn (): array => array_keys(awkwardLooks()));

it('asks for one web font stylesheet only when a web font is chosen', function () {
    [, $shop] = studioClinic();
    $website = studioSite($shop);

    $system = clinicPage($website, ['look' => ['headingFont' => 'serif', 'bodyFont' => 'rounded']]);
    expect($system)->not->toContain('fonts.googleapis.com')->not->toContain('fonts.gstatic.com')->not->toContain('look-fonts');
    expect(clinicPage($website))->not->toContain('fonts.googleapis.com');

    $web = clinicPage($website, ['look' => ['headingFont' => 'playfair', 'bodyFont' => 'inter']]);
    expect(substr_count($web, 'fonts.googleapis.com/css2'))->toBe(1)
        ->and($web)->toContain('family=Playfair+Display:wght@400;600;700&amp;family=Inter:wght@400;500;600;700&amp;display=swap')
        ->toContain('<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>')->not->toContain('family=Lora');

    // One font for both roles is asked for once; a system font beside a web font adds nothing.
    expect(ClinicLook::fontHref(['headingFont' => 'lora', 'bodyFont' => 'lora'], 'clinic'))->toBe('https://fonts.googleapis.com/css2?family=Lora:wght@400;500;600;700&display=swap')
        ->and(ClinicLook::fontHref(['bodyFont' => 'dmsans'], 'clinic-editorial'))->toBe('https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap')
        ->and(ClinicLook::fontHref(['headingFont' => 'mono'], 'clinic'))->toBeNull();

    // The Studio offers the curated set; fonts stored before it stay valid.
    $offered = array_column(ClinicLook::options()['fonts'], 'id');
    expect($offered)->toBe(['sans', 'serif', 'rounded', 'inter', 'manrope', 'dmsans', 'jakarta', 'playfair', 'lora', 'fraunces'])
        ->and(ClinicLook::clean(['headingFont' => 'mono', 'bodyFont' => 'humanist'])['look'])->toBe(['headingFont' => 'mono', 'bodyFont' => 'humanist']);
});

it('lets the Studio and its preview, and only them, load the web fonts under the strict policy', function () {
    [$owner, $shop] = studioClinic();
    studioSite($shop);
    app()->detectEnvironment(fn (): string => 'production');

    $studio = $this->actingAs($owner)->get(route('clinic-website.studio'))->headers->get('Content-Security-Policy');
    $preview = $this->actingAs($owner)->get(route('clinic-website.preview'))->headers->get('Content-Security-Policy');
    $other = $this->actingAs($owner)->get(route('clinic-website.index'))->headers->get('Content-Security-Policy');

    expect($studio)->toContain('https://fonts.googleapis.com')->toContain('https://fonts.gstatic.com')
        ->and($preview)->toContain('https://fonts.googleapis.com')->toContain('https://fonts.gstatic.com')
        ->and($other)->not->toContain('fonts.googleapis.com')->not->toContain('fonts.gstatic.com');
});

it('uses only the two font roles on the page, the booking sheet and every design', function (string $design) {
    [, $shop] = studioClinic();
    $website = studioSite($shop, ['template' => WebsiteTemplate::from($design)]);

    foreach ([[], ['headingFont' => 'playfair', 'bodyFont' => 'dmsans', 'secondary' => '#d97706', 'background' => '#101820', 'text' => '#e8eef4', 'band' => '#0f766e']] as $look) {
        $page = clinicPage($website, ['template' => $design, 'look' => $look], preview: true);

        preg_match_all('/font-family\s*:\s*([^;}]+)/i', $page, $declarations);
        $families = array_unique(array_map('trim', $declarations[1]));
        sort($families);

        expect($families)->each->toBeIn(['var(--font-body)', 'var(--font-display)'])
            ->and($page)->not->toContain('font-family: system-ui');

        // The type is set once per role: the design's two stacks, or the owner's.
        preg_match_all('/--font-(?:body|display)\s*:/', $page, $roles);
        expect(count($roles[0]))->toBeLessThanOrEqual(4);
    }
})->with(['clinic', 'clinic-editorial', 'clinic-soft', 'clinic-bold']);
