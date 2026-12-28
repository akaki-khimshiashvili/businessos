<?php

namespace App\Services\Chat;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\NewChatNotification;
use App\Services\Leads\ShopLeads;
use Illuminate\Support\Facades\Notification;

/**
 * Takes in one buyer chat: reads it, keeps the buyer as a customer or lead, saves it and tells the team.
 * Used by "Paste a chat" today and by channel integrations later.
 */
class ChatIntake
{
    public function __construct(private ChatAnalyzer $analyzer, private LeadCapture $leads, private ShopLeads $shopLeads) {}

    /**
     * @param  User|null  $receivedBy  Who pasted it; null when it arrived on its own. They are not notified about their own paste.
     */
    public function receive(Shop $shop, string $transcript, OrderChannel $channel, ?User $receivedBy = null): ChatConversation
    {
        $transcript = trim($transcript);
        $analysis = $this->analyzer->analyze($transcript);

        // Whoever wrote is kept as a customer or potential customer, even if they only asked a question.
        $customer = $this->leads->capture($channel, $analysis->buyerName, $analysis->phone, $analysis->city, $analysis->address);

        $conversation = ChatConversation::create([
            'customer_id' => $customer?->id,
            'created_by' => $receivedBy?->id,
            'channel' => $channel,
            'status' => ChatStatus::Open,
            'intent' => $analysis->intent,
            'tags' => array_map(fn (ChatIntent $tag): string => $tag->value, $analysis->tags),
            'confidence' => $analysis->confidence,
            'analyzer' => $this->analyzer->name(),
            'buyer_name' => $analysis->buyerName,
            'language' => $analysis->language,
            'transcript' => $transcript,
            'messages' => $analysis->messages,
            'request_started_at' => now(),
            'last_message_at' => now(),
            'extracted' => $analysis->extracted(),
        ]);

        if ($shop->isShop()) {
            $this->shopLeads->readChat($conversation);
        }

        Notification::send(
            $shop->recipients(exceptUserId: $receivedBy?->id),
            new NewChatNotification($conversation, $this->preview($conversation)),
        );

        return $conversation;
    }

    /**
     * The buyer's last message, on one line.
     */
    private function preview(ChatConversation $conversation): string
    {
        $buyerMessages = array_values(array_filter($conversation->messages, fn (array $message): bool => ! $message['fromShop']));
        $text = $buyerMessages === [] ? '' : (string) $buyerMessages[array_key_last($buyerMessages)]['text'];

        return mb_strimwidth(preg_replace('/\s+/u', ' ', $text) ?? '', 0, 100, '…');
    }
}
