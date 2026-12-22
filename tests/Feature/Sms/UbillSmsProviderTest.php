<?php

use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\UbillSmsProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function ubill(): UbillSmsProvider
{
    return new UbillSmsProvider('KEY-SECRET-1', '7', false);
}

it('sends the documented request and takes a message id as accepted', function () {
    Http::fake(['api.ubill.dev/*' => Http::response(['statusID' => 0, 'message' => null, 'smsID' => 'abc-1'])]);

    $result = ubill()->send('995555123456', 'გამარჯობა');

    expect($result->accepted)->toBeTrue()->and($result->providerId)->toBe('abc-1');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_starts_with($request->url(), 'https://api.ubill.dev/v1/sms/send?key=KEY-SECRET-1')
        && $request['brandID'] === 7 && $request['numbers'] === [995555123456] && $request['text'] === 'გამარჯობა' && $request['stopList'] === false);
});

it('treats other statuses and server errors as a failure, once', function (int $http, array $body) {
    Http::fake(['api.ubill.dev/*' => Http::response($body, $http)]);

    $result = ubill()->send('995555123456', 'x');

    expect($result->accepted)->toBeFalse()->and($result->error)->not->toContain('KEY-SECRET-1');
    Http::assertSentCount(1);
})->with([
    'refused' => [200, ['statusID' => 5, 'message' => 'No credit', 'smsID' => null]],
    'server error' => [500, ['statusID' => 0]],
    'unauthorised' => [401, ['message' => 'bad key']],
]);

it('never repeats a send that timed out, and never leaks the key', function () {
    Log::spy();
    $calls = 0;
    Http::fake(['api.ubill.dev/*' => function () use (&$calls): never {
        $calls++;

        throw new ConnectionException('cURL error 28: Operation timed out for https://api.ubill.dev/v1/sms/send?key=KEY-SECRET-1');
    }]);

    $result = ubill()->send('995555123456', 'x');

    expect($result->accepted)->toBeFalse()->and($result->error)->not->toContain('KEY-SECRET-1')->toContain('[redacted]');
    expect($calls)->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains(json_encode($context), 'KEY-SECRET-1'))->once();
});

it('retries only when the connection could not be made', function () {
    $calls = 0;
    Http::fake(['api.ubill.dev/*' => function () use (&$calls) {
        if (++$calls === 1) {
            throw new ConnectionException('cURL error 6: Could not resolve host');
        }

        return Http::response(['statusID' => 200, 'smsID' => 'ok-1']);
    }]);

    expect(ubill()->send('995555123456', 'x')->accepted)->toBeTrue()->and($calls)->toBe(2);
});

it('fails without calling UBill when it is not configured', function () {
    Http::fake();

    $result = (new UbillSmsProvider(null, null))->send('995555123456', 'x');

    expect($result->accepted)->toBeFalse();
    Http::assertNothingSent();
});

it('reads the balance, the delivery report and the brand names', function () {
    Http::fake([
        'api.ubill.dev/v1/sms/balance*' => Http::response(['statusID' => 0, 'sms' => '123']),
        'api.ubill.dev/v1/sms/report/*' => Http::response(['statusID' => 0, 'result' => [['number' => '995555123456', 'statusID' => '2']]]),
        'api.ubill.dev/v1/sms/brandNames*' => Http::response(['brands' => [['id' => 7, 'name' => 'Shop', 'authorized' => true, 'createdAt' => 'x']]]),
    ]);

    expect(ubill()->balance())->toBe(123)->and(ubill()->report('abc-1'))->toBe('2')
        ->and(ubill()->brands())->toBe([['id' => 7, 'name' => 'Shop', 'authorized' => true]]);
});

it('answers null when a read fails', function () {
    Http::fake(['api.ubill.dev/*' => Http::response('nope', 500)]);

    expect(ubill()->balance())->toBeNull()->and(ubill()->report('x'))->toBeNull()->and(ubill()->brands())->toBeNull();
});

it('uses the log driver unless ubill is chosen', function () {
    expect(app(SmsProvider::class))->toBeInstanceOf(LogSmsProvider::class);

    config(['services.sms.driver' => 'ubill']);

    expect(app(SmsProvider::class))->toBeInstanceOf(UbillSmsProvider::class);
});
