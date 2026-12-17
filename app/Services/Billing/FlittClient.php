<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Flitt's payment API (https://docs.flitt.com/api/). Requests go as {"request": {...}} JSON, signed with
 * SHA-1 over "secret|value|value…" (values sorted by key, empty values left out).
 */
class FlittClient
{
    /** Flitt's public test merchant: payments are not real, any test card works. */
    public const TEST_MERCHANT_ID = '1549901';

    public function isConfigured(): bool
    {
        return $this->merchantId() !== '' && $this->secret() !== '';
    }

    public function isTestMode(): bool
    {
        return $this->merchantId() === self::TEST_MERCHANT_ID;
    }

    /**
     * Creates a checkout page and returns its URL and Flitt's payment id.
     *
     * @param  array<string, string|int>  $params  order_id, order_desc, amount (tetri), currency, response_url, server_callback_url…
     * @return array{checkout_url: string, payment_id: string|null}
     *
     * @throws FlittException
     */
    public function checkoutUrl(array $params): array
    {
        $response = $this->post('/api/checkout/url', $params);
        $url = (string) ($response['checkout_url'] ?? '');

        if ($url === '') {
            throw new FlittException('Flitt did not return a checkout URL.');
        }

        return ['checkout_url' => $url, 'payment_id' => isset($response['payment_id']) ? (string) $response['payment_id'] : null];
    }

    /**
     * Charges a saved card (rectoken) without the buyer. The answer carries the order's final fields (order_status…).
     *
     * @param  array<string, string|int>  $params  order_id, order_desc, amount, currency, rectoken, server_callback_url
     * @return array<string, mixed>
     *
     * @throws FlittException
     */
    public function chargeSavedCard(array $params): array
    {
        $response = $this->post('/api/recurring', $params);

        if (! $this->hasValidSignature($response)) {
            throw new FlittException('Flitt answered the renewal with an invalid signature.');
        }

        return $response;
    }

    /**
     * Refunds an approved order. reverse_id makes a repeated request the same refund, never a second one. The answer's
     * reverse_status is "approved", "declined", or "created"/"processing" while the bank works on it.
     *
     * @return array<string, mixed>
     *
     * @throws FlittException
     */
    public function reverse(string $orderId, int $amount, string $currency): array
    {
        $response = $this->post('/api/reverse/order_id', [
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
            'reverse_id' => $orderId.'_refund',
            'comment' => 'Refund requested in BusinessOS',
        ]);

        if (! $this->hasValidSignature($response)) {
            throw new FlittException('Flitt answered the refund with an invalid signature.');
        }

        return $response;
    }

    /**
     * The order's current state at Flitt (order_status, amount, masked_card…).
     *
     * @return array<string, mixed>
     *
     * @throws FlittException
     */
    public function status(string $orderId): array
    {
        return $this->post('/api/status/order_id', ['order_id' => $orderId]);
    }

    /**
     * SHA-1 signature of the parameters: the secret, then every non-empty value in key order, joined with "|".
     *
     * @param  array<string, mixed>  $params
     */
    public function sign(array $params): string
    {
        unset($params['signature'], $params['response_signature_string']);

        $values = array_filter($params, fn (mixed $value): bool => $value !== null && $value !== '' && ! is_array($value));
        ksort($values);

        return sha1(implode('|', [$this->secret(), ...array_map(fn (mixed $value): string => is_bool($value) ? ($value ? '1' : '0') : (string) $value, array_values($values))]));
    }

    /**
     * Whether Flitt signed these fields (a callback, a browser return, or an API answer).
     *
     * @param  array<string, mixed>  $fields
     */
    public function hasValidSignature(array $fields): bool
    {
        $signature = $fields['signature'] ?? null;

        return $this->isConfigured() && is_string($signature) && $signature !== '' && hash_equals($this->sign($fields), $signature);
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array<string, mixed>
     *
     * @throws FlittException
     */
    private function post(string $path, array $params): array
    {
        if (! $this->isConfigured()) {
            throw new FlittException('Flitt is not configured (FLITT_MERCHANT_ID, FLITT_SECRET_KEY).');
        }

        $request = ['merchant_id' => $this->merchantId(), 'version' => '1.0.1', ...$params];
        $request['signature'] = $this->sign($request);

        try {
            $response = Http::baseUrl((string) config('services.flitt.base_url'))
                ->acceptJson()
                ->timeout(30)
                ->post($path, ['request' => $request]);
        } catch (ConnectionException $exception) {
            throw new FlittException('Could not reach Flitt: '.$exception->getMessage(), previous: $exception);
        }

        $body = $response->json('response');

        if (! is_array($body)) {
            throw new FlittException("Flitt answered {$path} with HTTP {$response->status()} and no response body.");
        }

        if (($body['response_status'] ?? null) !== 'success') {
            throw new FlittException(sprintf('Flitt refused %s: %s (code %s)', $path, $body['error_message'] ?? 'unknown error', $body['error_code'] ?? '?'), (string) ($body['error_code'] ?? ''));
        }

        return $body;
    }

    private function merchantId(): string
    {
        return (string) config('services.flitt.merchant_id');
    }

    private function secret(): string
    {
        return (string) config('services.flitt.secret_key');
    }
}
