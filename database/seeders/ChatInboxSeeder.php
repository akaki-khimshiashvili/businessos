<?php

namespace Database\Seeders;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Models\User;
use App\Services\Chat\ChatAnalyzer;
use App\Services\Chat\LeadCapture;
use App\Services\Chat\SampleChats;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Seeder;

/**
 * Fills the demo inbox by running the sample chats through the analyzer, so every tab has something in it.
 * Safe to run again: it does nothing when the shop already has chats.
 */
class ChatInboxSeeder extends Seeder
{
    public function run(Shop $shop, User $owner): void
    {
        app(CurrentShop::class)->runAs($shop, function () use ($owner): void {
            if (ChatConversation::query()->exists()) {
                return;
            }

            $analyzer = app(ChatAnalyzer::class);

            foreach (array_reverse(SampleChats::all()) as $index => $sample) {
                $analysis = $analyzer->analyze($sample['transcript']);
                $channel = OrderChannel::from($sample['channel']);
                // Same as pasting in the app: whoever wrote is kept as a customer or potential customer.
                $customer = app(LeadCapture::class)->capture($channel, $analysis->buyerName, $analysis->phone, $analysis->city, $analysis->address);

                $conversation = ChatConversation::create([
                    'customer_id' => $customer?->id,
                    'created_by' => $owner->id,
                    'channel' => OrderChannel::from($sample['channel']),
                    // The oldest one is already handled, so the "Done" view is not empty either.
                    'status' => $index === 0 ? ChatStatus::Done : ChatStatus::Open,
                    'intent' => $analysis->intent,
                    'tags' => array_map(fn (ChatIntent $tag): string => $tag->value, $analysis->tags),
                    'confidence' => $analysis->confidence,
                    'analyzer' => $analyzer->name(),
                    'buyer_name' => $analysis->buyerName,
                    'language' => $analysis->language,
                    'transcript' => $sample['transcript'],
                    'messages' => $analysis->messages,
                    'extracted' => $analysis->extracted(),
                ]);

                // Spread over the last few hours so the list reads like a real morning.
                $at = now()->subMinutes(($index + 1) * 37);
                $conversation->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
            }
        });
    }
}
