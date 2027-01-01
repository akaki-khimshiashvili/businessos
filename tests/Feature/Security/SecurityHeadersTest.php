<?php

/*
| The signed-in app's content policy outside local development.
*/

it('lets the app show the photos and videos of connected accounts from Meta, and scripts from nowhere else', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');
    $rules = collect(explode('; ', $policy))->mapWithKeys(fn (string $rule): array => [str($rule)->before(' ')->toString() => $rule]);

    expect($rules['img-src'])->toBe("img-src 'self' data: blob: https://*.fbcdn.net https://*.cdninstagram.com")
        ->and($rules['media-src'])->toBe("media-src 'self' blob: https://*.fbcdn.net https://*.cdninstagram.com")
        ->and($rules['script-src'])->not->toContain('fbcdn')
        ->and($rules['connect-src'])->not->toContain('fbcdn');
});
