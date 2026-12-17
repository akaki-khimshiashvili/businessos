<?php

namespace App\Services\Assistant;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Enums\OrderChannel;
use App\Http\Controllers\ChatPhotoController;
use App\Models\AiUsage;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\Booking\ClinicNotifier;
use App\Services\Booking\SilentClinicNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The owner talks to their own AI assistant as if they were a buyer, to see what it says after they filled in their
 * details.
 *
 * It is the production assistant: the same ChatAssistant, instructions, catalog or knowledge, and the same
 * AssistantMessage around its reply. The difference is that nothing happens: each turn runs in a database transaction
 * that is rolled back (no chat in the inbox, no order, no booked visit), nothing is sent and nobody is notified. The
 * conversation itself lives in the cache for a day. Messages are capped per shop per day and do not use the plan's AI
 * replies.
 *
 * @phpstan-type TestMessage array{fromShop: bool, text: string, at: string, byAssistant?: bool, photos?: list<string>, debug?: array<string, mixed>}
 * @phpstan-type TestState array{messages: list<TestMessage>, extracted: array<string, mixed>, handoff: string|null}
 */
class TestBot
{
    /** How long a test conversation is kept after its last message. */
    private const KEEP_HOURS = 24;

    public function dailyLimit(): int
    {
        return (int) config('businessos.assistant.test_messages_per_day');
    }

    /**
     * How many messages the shop can still send today (the day is the shop's own).
     */
    public function left(Shop $shop): int
    {
        return max(0, $this->dailyLimit() - (int) Cache::get($this->counterKey($shop), 0));
    }

    /**
     * @return list<TestMessage>
     */
    public function messages(Shop $shop, User $user): array
    {
        return $this->state($shop, $user)['messages'];
    }

    public function reset(Shop $shop, User $user): void
    {
        Cache::forget($this->stateKey($shop, $user));
    }

    /**
     * Sends one message as the buyer and keeps the assistant's answer. False when today's messages are used up.
     */
    public function send(Shop $shop, User $user, string $text): bool
    {
        if (! $this->takeOne($shop)) {
            return false;
        }

        try {
            Cache::lock($this->stateKey($shop, $user).':turn', 120)->block(5, function () use ($shop, $user, $text): void {
                $state = $this->state($shop, $user);
                $state['messages'][] = ['fromShop' => false, 'text' => $text, 'at' => now()->toIso8601String()];

                Cache::put($this->stateKey($shop, $user), $this->answered($shop, $state), now()->addHours(self::KEEP_HOURS));
            });
        } catch (\Throwable $exception) {
            // Nothing was answered, so it does not count against the day.
            Cache::decrement($this->counterKey($shop));

            throw $exception;
        }

        return true;
    }

    /**
     * @param  TestState  $state
     * @return TestState
     */
    private function answered(Shop $shop, array $state): array
    {
        $started = hrtime(true);
        $calls = collect();

        app()->instance(ClinicNotifier::class, app(SilentClinicNotifier::class));
        DB::beginTransaction();

        try {
            $conversation = $this->conversation($shop, $state);
            $lastUsageId = (int) AiUsage::query()->max('id');

            $decision = app(ChatAssistant::class)->decide($conversation);
            $text = app(AssistantMessage::class)->compose($conversation, $shop, $decision);
            $photos = Product::query()->whereIn('id', $decision->photos)->whereNotNull('image_path')->get()
                ->map(fn (Product $product): string => ChatPhotoController::url($product))->values()->all();

            $calls = AiUsage::query()->where('id', '>', $lastUsageId)->where('chat_conversation_id', $conversation->id)->get();
        } finally {
            DB::rollBack();
            app()->forgetInstance(ClinicNotifier::class);
        }

        // The Claude calls did happen and cost money: their record is kept, without the chat that no longer exists.
        foreach ($calls as $call) {
            AiUsage::query()->create([...$call->except(['id']), 'chat_conversation_id' => null]);
        }

        if ($decision->order !== null) {
            $state['extracted'] = [...$decision->order, 'source' => 'assistant'];
        }

        $state['messages'][] = array_filter([
            'fromShop' => true,
            'byAssistant' => true,
            'text' => $text,
            'at' => now()->toIso8601String(),
            'photos' => $photos,
            'debug' => [
                'seconds' => round((hrtime(true) - $started) / 1e9, 1),
                'handoff' => $decision->handoff?->value,
                'order' => $decision->order,
                'usedAi' => $calls->isNotEmpty(),
            ],
        ], fn (mixed $value): bool => $value !== []);

        // As in a real chat, a finished order stays known to the assistant. After any other handover the test simply
        // goes on, so the owner can keep asking.
        $state['handoff'] = $decision->handoff === HandoffReason::OrderReady ? HandoffReason::OrderReady->value : $state['handoff'];

        return $state;
    }

    /**
     * The test conversation as the assistant expects one. It exists only inside the transaction.
     *
     * @param  TestState  $state
     */
    private function conversation(Shop $shop, array $state): ChatConversation
    {
        $messages = array_map(fn (array $message): array => [
            'author' => $message['fromShop'] ? $shop->name : null,
            'fromShop' => $message['fromShop'],
            'text' => $message['text'],
            'time' => null,
            'at' => $message['at'],
            ...(($message['byAssistant'] ?? false) ? ['byAssistant' => true] : []),
        ], $state['messages']);

        return ChatConversation::withoutEvents(fn (): ChatConversation => ChatConversation::query()->create([
            'shop_id' => $shop->id,
            'channel' => OrderChannel::Instagram,
            'status' => ChatStatus::Open,
            'intent' => ChatIntent::Info,
            'tags' => [],
            'confidence' => 0,
            'analyzer' => 'test',
            'language' => $shop->buyerLanguage(),
            'transcript' => collect($messages)->pluck('text')->implode("\n"),
            'messages' => $messages,
            'request_from' => 0,
            'extracted' => $state['extracted'],
            'handoff_reason' => $state['handoff'],
            'last_message_at' => now(),
        ])->refresh());
    }

    /**
     * @return TestState
     */
    private function state(Shop $shop, User $user): array
    {
        return Cache::get($this->stateKey($shop, $user), [
            'messages' => [],
            'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => []],
            'handoff' => null,
        ]);
    }

    /**
     * Counts one message against today, atomically, so parallel requests cannot go over the limit.
     */
    private function takeOne(Shop $shop): bool
    {
        $key = $this->counterKey($shop);
        Cache::add($key, 0, now()->addDays(2));

        if ((int) Cache::increment($key) > $this->dailyLimit()) {
            Cache::decrement($key);

            return false;
        }

        return true;
    }

    private function counterKey(Shop $shop): string
    {
        return "test-bot:sent:{$shop->id}:".now($shop->timezone())->toDateString();
    }

    private function stateKey(Shop $shop, User $user): string
    {
        return "test-bot:chat:{$shop->id}:{$user->id}";
    }
}
