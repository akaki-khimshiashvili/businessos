<?php

namespace App\Services\Assistant;

use App\Models\ChatConversation;

/**
 * Decides how the shop's AI assistant answers the buyer's latest message in an imported chat.
 *
 * The app ships with RuleBasedChatAssistant (the analyzer + reply templates, no API cost). A Claude-backed assistant
 * implements this same contract and is bound in AppServiceProvider instead; the rest of the flow (when to answer,
 * sending, handing off, notifying) stays the same.
 *
 * Runs inside the chat's shop, so it may read the catalog.
 */
interface ChatAssistant
{
    public function decide(ChatConversation $conversation): AssistantDecision;
}
