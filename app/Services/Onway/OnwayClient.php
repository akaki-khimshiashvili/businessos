<?php

namespace App\Services\Onway;

use App\Models\OnwayAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Onway.ge courier API: JSON posted to index.php?route=api/order/<action>, with the account's username and key
 * in the body. Onway does not document its answers, so they are read defensively.
 */
class OnwayClient
{
    private const TIMEOUT_SECONDS = 20;

    /**
     * Keys a tracking number may come back under, in the order they are tried (also inside "data").
     *
     * @var list<string>
     */
    private const TRACKING_KEYS = ['tracking', 'tracking_number', 'trackingNumber', 'TrackingNumber', 'order_id'];

    public function __construct(private OnwayAccount $account) {}

    public static function for(OnwayAccount $account): self
    {
        return new self($account);
    }

    /**
     * Checks that the login works (getusercod tells whether cash on delivery is enabled for the account).
     *
     * @throws OnwayApiException
     */
    public function testConnection(): void
    {
        $this->call('getusercod');
    }

    /**
     * Whether Onway bills this account by invoice (`getuserinvoice`): true or false when the answer says so, null when
     * it cannot be read (or the call fails). Asked when the connection is tested, never for every order.
     */
    public function invoiceEnabled(): ?bool
    {
        try {
            return self::readFlag($this->call('getuserinvoice'));
        } catch (OnwayApiException) {
            return null;
        }
    }

    /**
     * Reads an on/off answer whose shape Onway does not document: a flag under a likely key (also inside "data"), or the
     * bare value.
     *
     * @param  array<array-key, mixed>  $decoded
     */
    public static function readFlag(array $decoded): ?bool
    {
        foreach (['invoice', 'enabled', 'status', 'success', 'value', 'data'] as $key) {
            if (! array_key_exists($key, $decoded)) {
                continue;
            }

            $value = $decoded[$key];
            $flag = is_array($value) ? self::readFlag($value) : match (true) {
                $value === true, $value === 1, $value === '1', is_string($value) && in_array(mb_strtolower($value), ['true', 'yes', 'enabled'], true) => true,
                $value === false, $value === 0, $value === '0', is_string($value) && in_array(mb_strtolower($value), ['false', 'no', 'disabled'], true) => false,
                default => null,
            };

            if ($flag !== null) {
                return $flag;
            }
        }

        return null;
    }

    /**
     * Creates a delivery order and returns its tracking number.
     *
     * @param  array<string, mixed>  $fields  The documented `add` fields, without the login.
     *
     * @throws OnwayApiException When Onway refuses it, or answers without a tracking number.
     */
    public function addOrder(array $fields): string
    {
        return $this->extractTrackingNumber($this->call('add', $fields));
    }

    /**
     * @throws OnwayApiException
     */
    public function cancelOrder(?string $trackingNumber, ?string $orderNumber = null): void
    {
        $this->call('cancellation', array_filter([
            'tracking' => $trackingNumber,
            'order_number' => $orderNumber,
        ], fn (?string $value): bool => $value !== null && $value !== ''));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws OnwayApiException
     */
    private function call(string $action, array $fields = []): array
    {
        $url = rtrim((string) config('services.onway.base_url'), '?').'?route=api/order/'.$action;

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($url, ['username' => $this->account->username, 'key' => $this->account->api_key, ...$fields]);
        } catch (ConnectionException) {
            throw new OnwayApiException(__('Onway.ge could not be reached. Please try again in a minute.'));
        }

        $json = $response->json();
        $decoded = is_array($json) ? $json : (is_scalar($json) ? ['value' => $json] : []);

        if ($response->failed() || $this->reportsFailure($decoded)) {
            throw new OnwayApiException($this->failureMessage($response, $decoded));
        }

        return $decoded;
    }

    /**
     * @param  array<array-key, mixed>  $decoded
     */
    private function reportsFailure(array $decoded): bool
    {
        if (($decoded['success'] ?? null) === false || ($decoded['status'] ?? null) === false) {
            return true;
        }

        if (is_string($decoded['status'] ?? null) && in_array(mb_strtolower($decoded['status']), ['error', 'fail', 'failed', 'false'], true)) {
            return true;
        }

        return ! empty($decoded['error']);
    }

    /**
     * @param  array<array-key, mixed>  $decoded
     */
    private function failureMessage(Response $response, array $decoded): string
    {
        foreach (['error', 'message', 'msg', 'error_message'] as $key) {
            $value = $decoded[$key] ?? null;

            if (is_array($value)) {
                $value = implode(', ', array_filter($value, 'is_string'));
            }

            if (is_string($value) && trim($value) !== '') {
                return mb_strimwidth(trim($value), 0, 250, '…');
            }
        }

        return $response->failed()
            ? __('Onway.ge answered with an error (:code).', ['code' => $response->status()])
            : __('Onway.ge did not accept this.');
    }

    /**
     * @param  array<array-key, mixed>  $decoded
     *
     * @throws OnwayApiException
     */
    private function extractTrackingNumber(array $decoded): string
    {
        $places = [$decoded, is_array($decoded['data'] ?? null) ? $decoded['data'] : []];

        foreach ($places as $place) {
            foreach (self::TRACKING_KEYS as $key) {
                $value = $place[$key] ?? null;

                if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                    return mb_substr(trim((string) $value), 0, 64);
                }
            }
        }

        throw new OnwayApiException(__('Onway.ge did not return a tracking number, so the order was not marked as sent. Check your Onway account before trying again.'));
    }
}
