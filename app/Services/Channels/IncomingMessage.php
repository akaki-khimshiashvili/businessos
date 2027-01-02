<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use Illuminate\Support\Carbon;

/**
 * One message from a webhook, already sorted out: which account, which buyer, who wrote it, and what came with it.
 */
final readonly class IncomingMessage
{
    /**
     * @param  string  $accountId  Page id / Instagram account id the message belongs to
     * @param  string  $buyerId  The buyer's id on that account (whoever wrote it)
     * @param  bool  $fromShop  An "echo": the shop wrote it (from the Meta apps, or from here)
     * @param  string|null  $attachment  image | video | audio | file | sticker: the first media, for labels
     * @param  list<array{type: string, url: string}>  $media  Pictures, videos, voice notes and files that came with it
     * @param  array{kind: string, url?: string|null, title?: string|null, mediaId?: string|null, postId?: string|null, permalink?: string|null, adId?: string|null}|null  $context
     *                                                                                                                                                                               What it answers: a story, a shared post or reel, an ad, a post it comments on
     * @param  string|null  $commentId  Set for a comment under a post (answered with a private reply)
     * @param  array{name: string|null, username: string|null}|null  $profile  Who wrote it, when the webhook says so (comments do)
     * @param  string|null  $replyToMid  The earlier message this one is a reply to (quoted in the messenger)
     */
    public function __construct(
        public ChannelProvider $provider,
        public string $accountId,
        public string $buyerId,
        public string $mid,
        public string $text,
        public bool $fromShop,
        public Carbon $sentAt,
        public ?string $attachment = null,
        public array $media = [],
        public ?array $context = null,
        public ?string $commentId = null,
        public ?array $profile = null,
        public ?string $replyToMid = null,
    ) {}

    public function isComment(): bool
    {
        return $this->commentId !== null;
    }

    /**
     * The line Meta itself puts in a Messenger thread after a private reply to a comment ("You are responding to a user
     * comment to a post on your Page. View comment.(link)"). It arrives as the Page's own message, but nobody wrote it.
     * Known by the link to the comment it ends with, since Meta may write the words in the Page's language.
     */
    public function isMetaCommentNotice(): bool
    {
        return $this->fromShop
            && $this->provider === ChannelProvider::Facebook
            && preg_match('~\(https://(?:[a-z-]+\.)?facebook\.com/\S*[?&]comment_id=\d+[^\s)]*\)\s*$~', $this->text) === 1;
    }
}
