<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use Illuminate\Support\Carbon;

/**
 * Reads Meta's webhooks into messages. Messenger ("page") and Instagram ("instagram") share the shapes:
 *
 * - Direct messages: entry[].messaging[] { sender, recipient, timestamp, message { mid, text, is_echo, attachments, reply_to }, referral }
 *   with photos, videos, voice notes, files and stickers; replies to and mentions in stories; shared posts and reels
 *   (Instagram "share" / "ig_post" / "ig_reel", Messenger "fallback" links);
 *   and the ad or post a conversation started from.
 * - Comments under posts: entry[].changes[] — Instagram field "comments", Facebook field "feed" (item "comment", verb "add").
 *
 * Reads, reactions, deliveries, edits and the shop's own comments are ignored.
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

            if ($accountId === '') {
                continue;
            }

            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                $messages[] = $this->message($provider, $accountId, (array) $event);
            }

            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $messages[] = $this->comment($provider, $accountId, (array) $change, $entry['time'] ?? null);
            }
        }

        return array_values(array_filter($messages));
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
        [$media, $context] = $this->attachments((array) ($message['attachments'] ?? []));
        $context ??= $this->storyReply($message) ?? $this->referral($event['referral'] ?? $message['referral'] ?? null);

        if ($buyerId === '' || $buyerId === $accountId || ($text === '' && $media === [] && $context === null)) {
            return null;
        }

        return new IncomingMessage(
            provider: $provider,
            accountId: $accountId,
            buyerId: $buyerId,
            mid: (string) $message['mid'],
            text: $text,
            fromShop: $fromShop,
            sentAt: $this->time($event['timestamp'] ?? null),
            attachment: $media[0]['type'] ?? null,
            media: $media,
            context: $context,
        );
    }

    /**
     * A comment under one of the shop's posts.
     *
     * @param  array<string, mixed>  $change
     */
    private function comment(ChannelProvider $provider, string $accountId, array $change, mixed $time): ?IncomingMessage
    {
        $value = (array) ($change['value'] ?? []);

        [$commentId, $text, $from, $postId, $mediaId] = match (true) {
            $provider === ChannelProvider::Instagram && ($change['field'] ?? null) === 'comments' => [
                $value['id'] ?? null, $value['text'] ?? '', (array) ($value['from'] ?? []), null, $value['media']['id'] ?? null,
            ],
            $provider === ChannelProvider::Facebook && ($change['field'] ?? null) === 'feed'
                && ($value['item'] ?? null) === 'comment' && ($value['verb'] ?? null) === 'add' => [
                    $value['comment_id'] ?? null, $value['message'] ?? '', (array) ($value['from'] ?? []), $value['post_id'] ?? null, null,
                ],
            default => [null, '', [], null, null],
        };

        $buyerId = (string) ($from['id'] ?? '');
        $text = trim((string) $text);

        // The shop answering under its own post is not a buyer writing.
        if ($commentId === null || $buyerId === '' || $buyerId === $accountId || $text === '') {
            return null;
        }

        return new IncomingMessage(
            provider: $provider,
            accountId: $accountId,
            buyerId: $buyerId,
            mid: 'comment_'.$commentId,
            text: $text,
            fromShop: false,
            sentAt: isset($value['created_time']) && is_numeric($value['created_time'])
                ? Carbon::createFromTimestamp((int) $value['created_time'])->setTimezone(config('app.timezone'))
                : $this->time(is_numeric($time) ? (int) $time * 1000 : null),
            context: ['kind' => 'comment', 'mediaId' => $mediaId, 'postId' => $postId],
            commentId: (string) $commentId,
            profile: ['name' => $from['name'] ?? null, 'username' => $from['username'] ?? null],
        );
    }

    /**
     * Media to keep, and what the message is about when it carries a story mention or a shared post.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @return array{0: list<array{type: string, url: string}>, 1: array<string, mixed>|null}
     */
    private function attachments(array $attachments): array
    {
        $media = [];
        $context = null;

        foreach ($attachments as $attachment) {
            $type = (string) ($attachment['type'] ?? '');
            $payload = (array) ($attachment['payload'] ?? []);
            $url = is_string($payload['url'] ?? null) ? $payload['url'] : null;

            if (in_array($type, ['image', 'video', 'audio', 'file', 'animated_image', 'sticker'], true)) {
                if ($url !== null) {
                    $media[] = ['type' => in_array($type, ['animated_image', 'sticker'], true) ? 'sticker' : $type, 'url' => $url];
                }
            } elseif (in_array($type, ['share', 'ig_post', 'ig_reel', 'reel'], true)) {
                // A post or reel shared into the chat: its picture (a reel's frames) and caption help find the product.
                $mediaId = $payload['reel_video_id'] ?? $payload['ig_post_media_id'] ?? null;
                $context = [
                    'kind' => in_array($type, ['ig_reel', 'reel'], true) ? 'reel_share' : 'post_share',
                    'url' => $url,
                    'title' => $payload['title'] ?? null,
                    'mediaId' => is_scalar($mediaId) ? (string) $mediaId : null,
                ];
            } elseif ($type === 'fallback') {
                // Messenger: a post or link shared into the chat comes as its link and title (the post's text).
                $link = $url ?? (is_string($attachment['url'] ?? null) ? $attachment['url'] : null);
                $title = $payload['title'] ?? $attachment['title'] ?? null;

                if ($link !== null || $title !== null) {
                    $context ??= ['kind' => 'post_share', 'url' => null, 'permalink' => $link, 'title' => $title];
                }
            } elseif ($type === 'story_mention') {
                $context = ['kind' => 'story_mention', 'url' => $url];
            }
        }

        return [$media, $context];
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    private function storyReply(array $message): ?array
    {
        $story = $message['reply_to']['story'] ?? null;

        return is_array($story) ? ['kind' => 'story_reply', 'url' => $story['url'] ?? null, 'mediaId' => isset($story['id']) ? (string) $story['id'] : null] : null;
    }

    /**
     * Where a conversation started: an ad, a post's "Message" button, a link.
     *
     * @return array<string, mixed>|null
     */
    private function referral(mixed $referral): ?array
    {
        if (! is_array($referral)) {
            return null;
        }

        $ad = (array) ($referral['ads_context_data'] ?? []);

        return [
            'kind' => ($referral['source'] ?? null) === 'ADS' || isset($referral['ad_id']) ? 'ad' : 'post',
            'url' => $ad['photo_url'] ?? $ad['video_url'] ?? null,
            'title' => $ad['ad_title'] ?? null,
            'postId' => isset($ad['post_id']) ? (string) $ad['post_id'] : null,
            // Which ad they tapped: chats and orders are traced back to it (Analytics → Ads).
            'adId' => isset($referral['ad_id']) ? (string) $referral['ad_id'] : (isset($ad['ad_id']) ? (string) $ad['ad_id'] : null),
        ];
    }

    private function time(mixed $milliseconds): Carbon
    {
        // Meta sends UTC epoch milliseconds; the app (and its timestamp columns) run on the app timezone.
        return (is_numeric($milliseconds) ? Carbon::createFromTimestampMs((int) $milliseconds) : now())->setTimezone(config('app.timezone'));
    }
}
