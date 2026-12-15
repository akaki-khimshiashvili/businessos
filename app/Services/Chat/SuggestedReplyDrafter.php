<?php

namespace App\Services\Chat;

use App\Enums\ChatIntent;
use App\Enums\HandoffReason;
use App\Models\ChatConversation;
use App\Services\Assistant\ChatAssistant;
use App\Support\Tenancy\CurrentShop;

/**
 * The reply suggested when someone from the team presses "AI suggestion": the assistant reads the actual conversation
 * with the live catalog and drafts what to write to the buyer now. Nothing is sent; the person checks and edits it.
 */
class SuggestedReplyDrafter
{
    public function __construct(
        private ChatAssistant $assistant,
        private ChatPresenter $presenter,
        private CurrentShop $currentShop,
    ) {}

    /**
     * The assistant's answer, unless it would only pass the chat on ("a colleague will help you"), which makes no sense
     * coming from the colleague. An order falls back to the order summary or the details still missing.
     */
    public function suggest(ChatConversation $conversation): ?string
    {
        $decision = $this->assistant->decide($conversation);
        $reply = trim((string) $decision->reply);

        // A clinic's booking request is handed over with a reply that is just as good coming from a colleague.
        $usable = [null, HandoffReason::OrderReady, ...($this->currentShop->get()?->isShop() === false ? [HandoffReason::Requested] : [])];

        if ($reply !== '' && in_array($decision->handoff, $usable, true)) {
            return $reply;
        }

        if ($conversation->intent === ChatIntent::Order) {
            $reply = trim($this->presenter->draft($conversation)['reply']);

            return $reply !== '' ? $reply : null;
        }

        return null;
    }
}
