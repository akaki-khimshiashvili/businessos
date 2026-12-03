<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;
use Illuminate\Support\Carbon;

/**
 * Turns messages read from Meta's conversations API into IncomingMessage, the shape webhooks give, so the inbox check
 * and the "Import a chat" picker feed the same ChannelMessageIngestor.
 */
class MetaApiMessages
{
    /**
     * One message from the conversations API, in the shape webhooks give.
     *
     * @param  array<string, mixed>  $message
     */
    public function toIncoming(ChannelConnection $connection, array $message): ?IncomingMessage
    {
        $fromId = (string) ($message['from']['id'] ?? '');
        $fromShop = $fromId === $connection->external_id;
        $buyerId = $fromShop ? (string) ($message['to']['data'][0]['id'] ?? '') : $fromId;
        $text = trim((string) ($message['message'] ?? ''));
        [$media, $context] = $this->attachments($message);

        if (! isset($message['id'], $message['created_time']) || $buyerId === '' || $buyerId === $connection->external_id
            || ($text === '' && $media === [] && $context === null)) {
            return null;
        }

        $from = (array) ($message['from'] ?? []);

        return new IncomingMessage(
            provider: $connection->provider,
            accountId: $connection->external_id,
            buyerId: $buyerId,
            mid: (string) $message['id'],
            text: $text,
            fromShop: $fromShop,
            sentAt: Carbon::parse((string) $message['created_time'])->setTimezone(config('app.timezone')),
            attachment: $media[0]['type'] ?? null,
            media: $media,
            context: $context,
            // The API names the buyer, which saves asking Meta for their profile.
            profile: $fromShop ? null : ['name' => $from['name'] ?? null, 'username' => $from['username'] ?? null],
        );
    }

    /**
     * Photos, videos, voice notes and files, plus the story or post the message answers or shares.
     *
     * @param  array<string, mixed>  $message
     * @return array{0: list<array{type: string, url: string}>, 1: array<string, mixed>|null}
     */
    private function attachments(array $message): array
    {
        $media = [];

        foreach ((array) ($message['attachments']['data'] ?? []) as $attachment) {
            $mime = (string) ($attachment['mime_type'] ?? '');

            [$type, $url] = match (true) {
                isset($attachment['image_data']['url']) => [str_contains($mime, 'gif') ? 'sticker' : 'image', $attachment['image_data']['url']],
                isset($attachment['video_data']['url']) => ['video', $attachment['video_data']['url']],
                isset($attachment['file_url']) => [str_starts_with($mime, 'audio/') ? 'audio' : 'file', $attachment['file_url']],
                default => [null, null],
            };

            if ($type !== null && is_string($url)) {
                $media[] = ['type' => $type, 'url' => $url];
            }
        }

        $story = (array) ($message['story'] ?? []);
        $share = $message['shares']['data'][0] ?? null;

        $context = match (true) {
            isset($story['reply_to']) => ['kind' => 'story_reply', 'url' => $story['reply_to']['link'] ?? null, 'mediaId' => isset($story['reply_to']['id']) ? (string) $story['reply_to']['id'] : null],
            isset($story['mention']) => ['kind' => 'story_mention', 'url' => $story['mention']['link'] ?? null],
            is_array($share) => ['kind' => 'post_share', 'url' => null, 'permalink' => $share['link'] ?? null, 'title' => $share['name'] ?? $share['description'] ?? null],
            default => null,
        };

        return [$media, $context];
    }
}
