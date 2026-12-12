<?php

use App\Http\Middleware\HandleInertiaRequests;

it('gzips pages for browsers that accept it and leaves other requests alone', function () {
    $plain = $this->get('/login')->assertOk();
    $packed = $this->get('/login', ['Accept-Encoding' => 'gzip, br'])->assertOk()->assertHeader('Content-Encoding', 'gzip');

    expect($plain->headers->has('Content-Encoding'))->toBeFalse()
        ->and($packed->baseResponse->getVary())->toContain('Accept-Encoding')
        ->and(strlen((string) $packed->getContent()))->toBeLessThan(strlen((string) $plain->getContent()) / 2)
        ->and((string) gzdecode((string) $packed->getContent()))->toContain('Auth\\/Login');
});

it('gzips Inertia data too', function () {
    [$owner] = ownerWithShop();
    $version = app(HandleInertiaRequests::class)->version(request());

    $response = $this->actingAs($owner)->get('/more', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'Accept-Encoding' => 'gzip'])
        ->assertOk()->assertHeader('Content-Encoding', 'gzip');

    expect(json_decode((string) gzdecode((string) $response->getContent()), true)['component'])->toBe('More/Index');
});
