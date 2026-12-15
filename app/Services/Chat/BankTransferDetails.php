<?php

namespace App\Services\Chat;

use App\Enums\HandoffReason;
use App\Enums\PaymentType;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A buyer who pays by bank transfer is always sent the shop's bank details and asked for a screenshot of the payment,
 * in the app's own words: it does not depend on the AI assistant being on, or on what it wrote.
 */
class BankTransferDetails
{
    public const TAG = 'bank_details';

    /** How buyers say they pay by transfer, or ask where to: Georgian, Georgian in Latin letters, English. */
    private const MENTIONS = '/გადარიცხ|გადმორიცხ|გადმოვრიცხ|გადავრიცხ|ჩავრიცხ|ანგარიშის ნომერ|რეკვიზიტ|ბანკით|gada?ri[cx]|gadmo?v?ri[cx]|angarishis nomer|rekvizit|bank transfer|by transfer|account number|\biban\b/iu';

    public function __construct(private ChannelReplySender $sender) {}

    /**
     * Whether a buyer's message is about paying by bank transfer, at a shop that takes it and has its details filled in.
     */
    public function asksFor(string $text, Shop $shop): bool
    {
        return $this->offered($shop) && preg_match(self::MENTIONS, $text) === 1;
    }

    /**
     * Sends the details into the chat unless the buyer already got them since they last asked. Runs inside the shop.
     */
    public function sendIfOwed(ChatConversation $conversation, Shop $shop): void
    {
        if (! $this->offered($shop) || $conversation->isBlockedFromAi()) {
            return;
        }

        Cache::lock('bank-details:'.$conversation->id, 30)->get(function () use ($conversation, $shop): void {
            $conversation->refresh()->load('channelConnection');

            if (! $this->owed($conversation, $shop) || ! $conversation->canReplyInApp()) {
                return;
            }

            $locale = $conversation->buyerLocale();
            $text = implode("\n\n", [
                __('To pay by bank transfer, use these details:', [], $locale)."\n".$shop->paymentDetails(),
                __('Please send a screenshot of the payment here.', [], $locale),
            ]);

            try {
                $this->sender->send($conversation, $text, sender: null, byAssistant: true, assistantTag: self::TAG);
            } catch (MetaApiException $exception) {
                Log::warning('Bank details could not be sent', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);
            }
        });
    }

    private function offered(Shop $shop): bool
    {
        // A clinic or responder takes no orders, so there is nothing to transfer money for.
        return $shop->isShop() && $shop->paymentDetails() !== null && in_array(PaymentType::BankTransfer, $shop->paymentMethods(), true);
    }

    private function owed(ChatConversation $conversation, Shop $shop): bool
    {
        $messages = array_values($conversation->currentMessages());
        $askedAt = null;

        foreach ($messages as $index => $message) {
            if (! $message['fromShop'] && ($message['comment'] ?? false) !== true && $this->asksFor($message['text'], $shop)) {
                $askedAt = $index;
            }
        }

        // Also a finished order the assistant recorded as a transfer, however the buyer worded their choice.
        if ($askedAt === null) {
            if ($conversation->handoff_reason !== HandoffReason::OrderReady || ($conversation->extracted['payment'] ?? null) !== PaymentType::BankTransfer->value) {
                return false;
            }

            $askedAt = 0;
        }

        $details = self::plain((string) $shop->paymentDetails());

        return ! collect(array_slice($messages, $askedAt))
            ->contains(fn (array $message): bool => $message['fromShop'] && str_contains(self::plain($message['text']), $details));
    }

    private static function plain(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', $text);
    }
}
