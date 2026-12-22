<?php

namespace App\Services\Sms;

use App\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * UBill.ge (https://api.ubill.dev/v1). The API key travels in the URL (?key=), so nothing here logs a URL or an
 * unscrubbed exception message.
 */
class UbillSmsProvider implements SmsProvider
{
    public function __construct(
        private ?string $key,
        private ?string $brandId,
        private bool $stopList = false,
        private string $baseUrl = 'https://api.ubill.dev/v1',
    ) {}

    public function isConfigured(): bool
    {
        return filled($this->key) && is_numeric($this->brandId);
    }

    public function send(string $number, string $text): SmsResult
    {
        if (! $this->isConfigured()) {
            return SmsResult::failed('UBill is not configured.');
        }

        try {
            // Retried only when the connection could not be made; once a request may have reached UBill (or timed out)
            // it is never repeated, so a message cannot be sent twice.
            $response = $this->request()
                ->retry(2, 300, fn (Throwable $exception): bool => $exception instanceof ConnectionException && ! Str::contains($exception->getMessage(), ['timed out', 'timeout', 'cURL error 28', 'cURL error 52', 'cURL error 56']), throw: false)
                ->post('sms/send', [
                    'brandID' => (int) $this->brandId,
                    'numbers' => [(int) $number],
                    'text' => $text,
                    'stopList' => $this->stopList,
                ]);
        } catch (Throwable $exception) {
            return $this->failure('send', $exception);
        }

        $body = (array) $response->json();

        if (! $this->isAccepted($response, $body)) {
            $reason = 'HTTP '.$response->status().', statusID '.($body['statusID'] ?? '?').': '.Str::limit(Redactor::scrub((string) ($body['message'] ?? '')), 120, '');
            Log::warning('UBill refused an SMS.', ['reason' => $this->clean($reason)]);

            return SmsResult::failed($this->clean($reason));
        }

        return SmsResult::accepted(isset($body['smsID']) ? (string) $body['smsID'] : null);
    }

    public function balance(): ?int
    {
        $body = $this->read('sms/balance');

        return isset($body['sms']) && is_numeric($body['sms']) ? (int) $body['sms'] : null;
    }

    public function report(string $providerId): ?string
    {
        $body = $this->read('sms/report/'.rawurlencode($providerId));
        $status = $body['result'][0]['statusID'] ?? null;

        return $status === null ? null : (string) $status;
    }

    /**
     * The brand (sender) names of the account, with whether each is approved.
     *
     * @return list<array{id: int|string, name: string, authorized: bool}>|null
     */
    public function brands(): ?array
    {
        $body = $this->read('sms/brandNames');

        if (! isset($body['brands']) || ! is_array($body['brands'])) {
            return null;
        }

        return array_values(array_map(
            fn (array $brand): array => ['id' => $brand['id'] ?? '', 'name' => (string) ($brand['name'] ?? ''), 'authorized' => (bool) ($brand['authorized'] ?? false)],
            array_filter($body['brands'], 'is_array'),
        ));
    }

    /**
     * Whether UBill took the message. Its status codes are not documented: HTTP 2xx with statusID 0 or 200, or with a
     * message id, counts as taken.
     *
     * @param  array<string, mixed>  $body
     */
    public function isAccepted(Response $response, array $body): bool
    {
        if (! $response->successful()) {
            return false;
        }

        return in_array((int) ($body['statusID'] ?? -1), [0, 200], true) || filled($body['smsID'] ?? null);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/').'/')->acceptJson()->asJson()->timeout(10)->withQueryParameters(['key' => (string) $this->key]);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $path): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        try {
            $response = $this->request()->get($path);

            return $response->successful() ? (array) $response->json() : [];
        } catch (Throwable $exception) {
            $this->failure($path, $exception);

            return [];
        }
    }

    private function failure(string $what, Throwable $exception): SmsResult
    {
        $message = $this->clean(class_basename($exception).': '.Str::limit($exception->getMessage(), 300, ''));
        Log::warning("UBill {$what} failed.", ['error' => $message]);

        return SmsResult::failed(Str::limit($message, 200, ''));
    }

    /**
     * Takes the key (and anything shaped like one) out of text that may go to a log or the database.
     */
    private function clean(string $text): string
    {
        if (filled($this->key)) {
            $text = str_replace((string) $this->key, '[redacted]', $text);
        }

        return Redactor::scrub($text);
    }
}
