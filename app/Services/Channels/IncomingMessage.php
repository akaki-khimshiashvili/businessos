<?php

namespace App\Services\Channels;

use App\Enums\ChannelProvider;
use Illuminate\Support\Carbon;

/**
 * One message from a webhook, already sorted out: which account, which buyer, and who wrote it.
 */
final readonly class IncomingMessage
{
    /**
     * @param  string  $accountId  Page id / Instagram account id the message belongs to
     * @param  string  $buyerId  The buyer's id on that account (whoever wrote it)
     * @param  bool  $fromShop  An "echo": the shop wrote it (from the Meta apps, or from here)
     * @param  string|null  $attachment  image | video | audio | file | sticker, when the message carries one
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
    ) {}
}
