<?php

it('takes https from the local proxy but never a forwarded path prefix', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->get('/login', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Prefix' => '/evil'])
        ->assertOk();

    expect(request()->isSecure())->toBeTrue()
        ->and(route('password.request'))->toStartWith('https://')
        ->and(route('password.request'))->not->toContain('evil');
});
