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
 * - WhatsApp ("whatsapp_business_account"): entry[].changes[] field "messages" { metadata.phone_number_id, contacts[], messages[] },
 *   and field "smb_message_echoes" for what the shop typed in the WhatsApp Business app on the same number. Media come as
 *   ids ("whatsapp-media:<id>"), downloaded with the account's token.
 *
 * Reads, reactions, deliveries, edits and the shop's own comments are ignored.
 */
class MetaWebhookParser
{
    /** What Facebook calls a post in its "feed" notices. */
    private const POST_ITEMS = ['post', 'status', 'photo', 'video', 'share', 'album', 'link'];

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

        if ($provider === ChannelProvider::Whatsapp) {
            return $this->whatsapp($payload);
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
     * WhatsApp Business Accounts whose owner (or WhatsApp itself, after weeks without opening the app) took the number back from us.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function disconnectedBusinessAccounts(array $payload): array
    {
        if (ChannelProvider::fromWebhookObject((string) ($payload['object'] ?? '')) !== ChannelProvider::Whatsapp) {
            return [];
        }

        $ids = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $id = $change['value']['waba_info']['waba_id'] ?? null;

                if (($change['field'] ?? null) === 'account_update' && ($change['value']['event'] ?? null) === 'PARTNER_REMOVED' && is_scalar($id) && (string) $id !== '') {
                    $ids[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Posts that were published, changed or deleted on a Facebook Page, whoever did it and wherever. Instagram sends no such notice.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{accountId: string, postId: string, removed: bool}>
     */
    public function postChanges(array $payload): array
    {
        if (ChannelProvider::fromWebhookObject((string) ($payload['object'] ?? '')) !== ChannelProvider::Facebook) {
            return [];
        }

        $changes = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $postId = $this->id($value['post_id'] ?? null);
                $verb = $value['verb'] ?? null;

                // "feed" also carries comments and reactions, which change nothing about the post itself.
                if (($change['field'] ?? null) === 'feed' && $postId !== null && in_array($value['item'] ?? null, self::POST_ITEMS, true)
                    && in_array($verb, ['add', 'edit', 'edited', 'remove'], true)) {
                    $changes[] = ['accountId' => (string) ($entry['id'] ?? ''), 'postId' => $postId, 'removed' => $verb === 'remove'];
                }
            }
        }

        return $changes;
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
            replyToMid: $this->id($message['reply_to']['mid'] ?? null),
        );
    }

    private function id(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * WhatsApp messages from buyers, and the shop's own from the WhatsApp Business app. Statuses (sent, delivered, read) are skipped.
     *
     * @param  array<string, mixed>  $payload
     * @return list<IncomingMessage>
     */
    private function whatsapp(array $payload): array
    {
        $messages = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = $change['field'] ?? null;
                $value = (array) ($change['value'] ?? []);
                $accountId = (string) ($value['metadata']['phone_number_id'] ?? '');

                if ($accountId === '' || ! in_array($field, ['messages', 'smb_message_echoes'], true)) {
                    continue;
                }

                $names = collect((array) ($value['contacts'] ?? []))
                    ->filter(fn (mixed $contact): bool => is_array($contact) && isset($contact['wa_id']))
                    ->mapWithKeys(fn (array $contact): array => [(string) $contact['wa_id'] => $contact['profile']['name'] ?? null]);

                $fromShop = $field === 'smb_message_echoes';

                foreach ((array) ($fromShop ? ($value['message_echoes'] ?? []) : ($value['messages'] ?? [])) as $message) {
                    if (is_array($message)) {
                        $messages[] = $this->whatsappMessage($accountId, $message, $fromShop, $names->all());
                    }
                }
            }
        }

        return array_values(array_filter($messages));
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, string|null>  $names  wa_id => the name the buyer set in WhatsApp
     */
    private function whatsappMessage(string $accountId, array $message, bool $fromShop, array $names): ?IncomingMessage
    {
        $buyerId = (string) ($fromShop ? ($message['to'] ?? '') : ($message['from'] ?? ''));
        $type = (string) ($message['type'] ?? '');
        $part = (array) ($message[$type] ?? []);
        $media = [];

        if (in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) && isset($part['id'])) {
            $media[] = ['type' => $type === 'document' ? 'file' : $type, 'url' => 'whatsapp-media:'.$part['id']];
        }

        $text = trim((string) match ($type) {
            'text' => $part['body'] ?? '',
            'image', 'video', 'document' => $part['caption'] ?? '',
            'button' => $part['text'] ?? '',
            'interactive' => $part['button_reply']['title'] ?? $part['list_reply']['title'] ?? '',
            'location' => trim('📍 '.implode(', ', array_filter([$part['name'] ?? null, $part['address'] ?? null, isset($part['latitude'], $part['longitude']) ? "https://maps.google.com/?q={$part['latitude']},{$part['longitude']}" : null]))),
            'contacts' => implode(', ', array_filter(array_map(fn (mixed $contact): ?string => is_array($contact) ? trim(($contact['name']['formatted_name'] ?? '').' '.($contact['phones'][0]['phone'] ?? '')) : null, $part ?: (array) ($message['contacts'] ?? [])))),
            default => '',
        });

        $context = null;
        $referral = $message['referral'] ?? null;

        // A click-to-WhatsApp ad: which ad, and its picture and headline.
        if (is_array($referral)) {
            $context = [
                'kind' => ($referral['source_type'] ?? null) === 'ad' ? 'ad' : 'post',
                'url' => $referral['image_url'] ?? $referral['thumbnail_url'] ?? null,
                'title' => $referral['headline'] ?? $referral['body'] ?? null,
                'permalink' => $referral['source_url'] ?? null,
                'adId' => ($referral['source_type'] ?? null) === 'ad' && isset($referral['source_id']) ? (string) $referral['source_id'] : null,
            ];
        }

        if ($buyerId === '' || ! isset($message['id']) || ($text === '' && $media === [] && $context === null)) {
            return null;
        }

        return new IncomingMessage(
            provider: ChannelProvider::Whatsapp,
            accountId: $accountId,
            buyerId: $buyerId,
            mid: (string) $message['id'],
            text: $text,
            fromShop: $fromShop,
            sentAt: $this->time(is_numeric($message['timestamp'] ?? null) ? (int) $message['timestamp'] * 1000 : null),
            attachment: $media[0]['type'] ?? null,
            media: $media,
            context: $context,
            profile: $fromShop ? null : ['name' => $names[$buyerId] ?? null, 'username' => null],
            replyToMid: $this->id($message['context']['id'] ?? null),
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
