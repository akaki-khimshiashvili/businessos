<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use Illuminate\Support\Carbon;

/**
 * Reads Meta's message webhooks (Messenger "page" and Instagram "instagram" objects share the same shape):
 *
 *   { object, entry: [ { id: <account>, messaging: [ { sender: {id}, recipient: {id}, timestamp, message: { mid, text, is_echo, attachments } } ] } ] }
 *
 * Anything else in the payload (reads, reactions, deliveries, edits) is ignored.
 */
class MetaWebhookParser
{
    /**
     * @param  array<string, mixed>  $payload
     * @return list<IncomingMessage>
     */
    public function parse(array $payload): array
    {
        $provider = ChannelProvider::fromWebhookObject((string) ($payload['object'] ?? ''));

        if ($provider === null) {
            return [];
        }

        $messages = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $accountId = (string) ($entry['id'] ?? '');

            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                $message = $this->message($provider, $accountId, (array) $event);

                if ($message !== null) {
                    $messages[] = $message;
                }
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function message(ChannelProvider $provider, string $accountId, array $event): ?IncomingMessage
    {
        $message = $event['message'] ?? null;

        if (! is_array($message) || ! isset($message['mid']) || ($message['is_deleted'] ?? false) === true) {
            return null;
        }

        $fromShop = ($message['is_echo'] ?? false) === true;
        $buyerId = (string) ($fromShop ? ($event['recipient']['id'] ?? '') : ($event['sender']['id'] ?? ''));
        $text = trim((string) ($message['text'] ?? ''));
        $attachment = $this->attachment($message);

        if ($accountId === '' || $buyerId === '' || $buyerId === $accountId || ($text === '' && $attachment === null)) {
            return null;
        }

        $timestamp = $event['timestamp'] ?? null;

        return new IncomingMessage(
            provider: $provider,
            accountId: $accountId,
            buyerId: $buyerId,
            mid: (string) $message['mid'],
            text: $text,
            fromShop: $fromShop,
            // Meta sends UTC epoch milliseconds; the app (and its timestamp columns) run on the app timezone.
            sentAt: (is_numeric($timestamp) ? Carbon::createFromTimestampMs((int) $timestamp) : now())->setTimezone(config('app.timezone')),
            attachment: $attachment,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function attachment(array $message): ?string
    {
        $type = $message['attachments'][0]['type'] ?? null;

        if (! is_string($type)) {
            return null;
        }

        return match ($type) {
            'image', 'video', 'audio', 'file' => $type,
            'animated_image', 'sticker' => 'sticker',
            default => 'file',
        };
    }
}
