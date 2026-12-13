<?php

namespace App\Services\Catalog;

use App\Enums\OrderStatus;
use App\Jobs\TellBuyersItIsBack;
use App\Models\ChatConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\StockRequest;
use App\Models\User;
use App\Notifications\BackInStockNotification;
use App\Services\Channels\ChannelReplySender;
use App\Services\Channels\MetaApiException;
use App\Support\Daytime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Buyers waiting for a sold-out size or color, from asking to being told it is back.
 *
 * 1. The buyer asks for a sold-out size: they go on the list, and the assistant asks whether they want a reminder
 *    when it is back (and for their phone number, so the shop can reach them even where Meta does not allow a message).
 * 2. It is back: the assistant writes to every waiting buyer it may ("It is back, would you like to order it?"). Meta lets
 *    a page message someone by itself only within 24 hours of their last message, and only chats the assistant is
 *    answering are its to write in. Never at night: what comes back late is handled in the morning.
 * 3. The team hears how many were told and who is left: within 7 days of the buyer's last message a person can still
 *    send the same message with one tap (Meta's human agent reply); after that, only a call.
 */
class StockRequests
{
    /** Marks the assistant's "it is back" message in the chat. */
    public const TAG = 'back_in_stock';

    /** "No" in the buyer's answer to the reminder question (checked first: "არ მინდა" also contains "მინდა"). */
    private const NO_WORDS = ['არა', 'არ მინდა', 'არ არის საჭირო', 'ara', 'ar minda', 'no', 'nope', 'no thanks', 'нет', 'не надо', 'не нужно'];

    /** "Yes" in the buyer's answer to the reminder question. */
    private const YES_WORDS = ['კი', 'დიახ', 'ჰო', 'ხო', 'კარგი', 'მინდა', 'აუცილებლად', 'ki', 'diax', 'diah', 'ho', 'xo', 'kargi', 'minda',
        'yes', 'yeah', 'yep', 'sure', 'ok', 'okay', 'please', 'да', 'ага', 'хорошо', 'давайте', 'конечно'];

    public function __construct(private ChannelReplySender $sender) {}

    /**
     * Notes every sold-out size or color the buyer wants in this chat (from the order worked out so far).
     */
    public function record(ChatConversation $conversation): void
    {
        foreach ($conversation->extracted['items'] ?? [] as $item) {
            $variant = $this->variantFor($conversation->shop_id, $item);

            if ($variant === null || $variant->stock_qty > 0) {
                continue;
            }

            $request = StockRequest::withoutGlobalScope(ShopScope::class)->firstOrNew([
                'chat_conversation_id' => $conversation->id,
                'product_variant_id' => $variant->id,
            ]);

            // Still waiting from before: only who they are may have become known.
            if ($request->exists && $request->restocked_at === null) {
                $request->fill(['customer_id' => $conversation->customer_id ?? $request->customer_id])->save();

                continue;
            }

            // New, or asked again after it came back and sold out again: they are waiting again, from the start.
            $request->fill([
                'shop_id' => $conversation->shop_id,
                'product_id' => $variant->product_id,
                'customer_id' => $conversation->customer_id,
                'offered_at' => null,
                'wants_reminder' => null,
                'restocked_at' => null,
                'checked_at' => null,
                'told_at' => null,
                'told_by' => null,
            ])->save();
        }
    }

    /**
     * The line the assistant adds to its reply the first time a buyer wants something sold out: would they like a
     * reminder when it is back? Null when there is nothing new to ask about.
     *
     * @return array{text: string, requests: list<int>}|null
     */
    public function reminderOffer(ChatConversation $conversation): ?array
    {
        $requests = StockRequest::query()
            ->where('chat_conversation_id', $conversation->id)
            ->whereNull('offered_at')
            ->whereNull('restocked_at')
            ->with(['product', 'variant'])
            ->get()
            ->filter(fn (StockRequest $request): bool => $request->product !== null && $request->variant !== null && $request->variant->stock_qty <= 0 && $request->product->is_active);

        if ($requests->isEmpty()) {
            return null;
        }

        $items = $requests->map(fn (StockRequest $request): string => $this->itemName($request->product, $request->variant))->unique()->implode(', ');

        return [
            'text' => __('Would you like a reminder when :item is back in stock? Reply “yes” and leave your phone number, so we can reach you.', ['item' => $items], $conversation->buyerLocale()),
            'requests' => $requests->pluck('id')->values()->all(),
        ];
    }

    /**
     * The reminder question went out.
     *
     * @param  list<int>  $requestIds
     */
    public function markOffered(array $requestIds): void
    {
        StockRequest::query()->whereIn('id', $requestIds)->whereNull('offered_at')->update(['offered_at' => now()]);
    }

    /**
     * Reads the buyer's answer to the reminder question from what they wrote after it: "yes", a phone number, or "no".
     */
    public function readReminderAnswer(ChatConversation $conversation): void
    {
        // Runs when a chat is saved, also outside the shop's context (an incoming message): found by the chat itself.
        $asked = StockRequest::withoutGlobalScope(ShopScope::class)
            ->where('chat_conversation_id', $conversation->id)
            ->whereNotNull('offered_at')
            ->whereNull('wants_reminder')
            ->get();

        if ($asked->isEmpty()) {
            return;
        }

        $since = $asked->min('offered_at');
        $answer = collect($conversation->messages)
            ->filter(fn (array $message): bool => ! $message['fromShop'] && isset($message['at']) && Carbon::parse($message['at'])->gt($since))
            ->map(fn (array $message): string => mb_strtolower(trim($message['text'])))
            ->implode("\n");

        $wants = match (true) {
            $answer === '' => null,
            self::says($answer, self::NO_WORDS) => false,
            self::says($answer, self::YES_WORDS) || preg_match('/\d[\d\s\-]{7,}\d/u', $answer) === 1 => true,
            default => null,
        };

        if ($wants !== null) {
            StockRequest::withoutGlobalScope(ShopScope::class)->whereIn('id', $asked->pluck('id'))->update(['wants_reminder' => $wants]);
        }
    }

    /**
     * A sold-out size or color is back: the waiting buyers are marked and, in the daytime, told straight away (at night,
     * the scheduled round does it in the morning, see TellRestockedBuyers).
     */
    public function restocked(ProductVariant $variant): void
    {
        $updated = StockRequest::withoutGlobalScope(ShopScope::class)
            ->where('product_variant_id', $variant->id)
            ->whereNull('restocked_at')
            ->update(['restocked_at' => now()]);

        if ($updated > 0 && Daytime::contains()) {
            TellBuyersItIsBack::dispatch($variant->id)->afterCommit();
        }
    }

    /**
     * Sizes that came back and have buyers to deal with (across all shops): ones not looked at yet, and ones left untold
     * whose chat the assistant may be able to write in now.
     *
     * @return list<int>
     */
    public function variantsToTell(): array
    {
        return StockRequest::withoutGlobalScope(ShopScope::class)
            ->whereNotNull('restocked_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('checked_at')
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('told_at')
                    ->whereHas('conversation', fn (Builder $conversation) => $conversation
                        ->withoutGlobalScope(ShopScope::class)
                        ->where('handler', ChatConversation::HANDLER_AI)
                        ->where(fn (Builder $open) => $open
                            ->where('last_buyer_message_at', '>', now()->subHours(ChatConversation::REPLY_WINDOW_HOURS))
                            ->orWhere('ad_started_at', '>', now()->subDays(ChatConversation::AD_WINDOW_DAYS))))))
            ->distinct()
            ->pluck('product_variant_id')
            ->all();
    }

    /**
     * Writes to the buyers who were waiting for this size (as the assistant, where allowed), then tells the team how many
     * were told and how many still need a message from them. Buyers left untold earlier (the assistant was off, say) are
     * written to as soon as it may, without telling the team again. Only in the daytime; runs in the shop's context.
     */
    public function tellWaitingBuyers(ProductVariant $variant): void
    {
        if (! Daytime::contains()) {
            return;
        }

        $product = Product::query()->find($variant->product_id);
        $shop = Shop::query()->find($variant->shop_id);

        $pending = StockRequest::query()
            ->where('product_variant_id', $variant->id)
            ->whereNotNull('restocked_at')
            ->whereNull('told_at')
            ->with(['conversation.channelConnection'])
            ->get();

        if ($pending->isEmpty()) {
            return;
        }

        // Hidden again, or sold out again before this ran: nothing to offer (a later restock starts a new round).
        if ($product === null || $shop === null || ! $product->is_active || $variant->stock_qty <= 0) {
            StockRequest::query()->whereIn('id', $pending->pluck('id'))->update(['checked_at' => now()]);

            return;
        }

        // Buyers who said "no thanks", or who ordered it anyway since asking, are left alone.
        $wanted = $pending->reject(fn (StockRequest $request): bool => $request->wants_reminder === false || $this->alreadyBought($request));
        [$waiting, $missed] = $wanted->partition(fn (StockRequest $request): bool => $request->checked_at === null);
        $told = $waiting->filter(fn (StockRequest $request): bool => $this->tellAutomatically($shop, $request, $product, $variant))->count();
        // Not when someone from the team wrote to them since it came back: they have most likely told them already.
        $missed->reject(fn (StockRequest $request): bool => $this->personWroteSince($request))
            ->each(fn (StockRequest $request): bool => $this->tellAutomatically($shop, $request, $product, $variant));

        StockRequest::query()->whereIn('id', $pending->pluck('id'))->whereNull('checked_at')->update(['checked_at' => now()]);

        if ($waiting->isNotEmpty()) {
            Notification::send($shop->recipients(), new BackInStockNotification($variant, $product->name, $waiting->count(), $told));
        }
    }

    /**
     * A person from the team sends the "it is back" message to one waiting buyer.
     *
     * @throws MetaApiException When the chat can no longer be answered from here, or Meta refuses
     */
    public function tellByPerson(StockRequest $request, User $person): void
    {
        $conversation = $request->conversation()->with('channelConnection')->firstOrFail();
        $product = $request->product()->firstOrFail();
        $variant = $request->variant()->firstOrFail();

        $this->sender->send($conversation, $this->message($conversation, $product, $variant), $person);

        $request->forceFill(['told_at' => now(), 'told_by' => $person->id])->save();
    }

    /**
     * Whether a person can still send the message from here: the buyer wrote within Meta's human agent window (7 days).
     */
    public function personCanTell(StockRequest $request): bool
    {
        return $request->conversation?->canReplyInApp(byPerson: true) === true;
    }

    /**
     * "Good news! Black dress (M) is back in stock", in the buyer's language.
     */
    public function message(ChatConversation $conversation, Product $product, ProductVariant $variant): string
    {
        return __('Good news! :item is back in stock 🎉 Would you like to order it? Reply here and we will set it aside for you.', ['item' => $this->itemName($product, $variant)], $conversation->buyerLocale());
    }

    /**
     * The waiting buyers as the team sees them (product page and the "Waiting for restock" list).
     *
     * waiting: still sold out; told: they got the "it is back" message; queued: back, and the assistant is about to send
     * it (the next daytime round); send: back, the assistant may not write to them but the team can send it from here;
     * call: back, but Meta no longer lets the shop write to them; skipped: back, but they said no thanks or ordered it.
     *
     * @param  EloquentCollection<int, StockRequest>  $requests  With variant, conversation.channelConnection, customer and teller
     * @return list<array<string, mixed>>
     */
    public function present(EloquentCollection $requests): array
    {
        $shop = Shop::query()->find($requests->first()?->shop_id);

        return $requests->map(fn (StockRequest $waiting): array => [
            'id' => $waiting->id,
            'productId' => $waiting->product_id,
            'buyer' => $waiting->customer->name ?? $waiting->conversation->buyer_name ?? __('Buyer'),
            'customerId' => $waiting->customer_id,
            'channel' => $waiting->conversation?->channel->value,
            'variant' => implode(' · ', array_filter([$waiting->variant?->size, $waiting->variant?->color])),
            'askedAt' => $waiting->created_at->locale(app()->getLocale())->diffForHumans(),
            'back' => $waiting->restocked_at !== null,
            'wantsReminder' => $waiting->wants_reminder,
            'status' => match (true) {
                $waiting->restocked_at === null => 'waiting',
                $waiting->told_at !== null => 'told',
                $waiting->wants_reminder === false => 'skipped',
                $shop !== null && $waiting->variant?->stock_qty > 0 && $this->assistantCanTell($shop, $waiting->conversation) => 'queued',
                $this->personCanTell($waiting) => 'send',
                default => 'call',
            },
            'toldByAssistant' => $waiting->told_at !== null && $waiting->told_by === null,
            'toldBy' => $waiting->told_at === null ? null : ($waiting->teller->name ?? __('AI assistant')),
            'phone' => $waiting->customer->phone ?? $waiting->conversation->extracted['phone'] ?? null,
            'chatUrl' => route('inbox.show', $waiting->chat_conversation_id),
        ])->values()->all();
    }

    /**
     * The relations present() reads.
     *
     * @return list<string>
     */
    public static function presentWith(): array
    {
        return ['variant', 'conversation', 'conversation.channelConnection', 'customer:id,name,phone', 'teller:id,name'];
    }

    /**
     * Whether the assistant may write to this buyer by itself: the shop has it on, the chat is the assistant's (nobody from
     * the team is talking to them, the buyer is not blocked) and Meta's 24-hour window is open.
     */
    private function assistantCanTell(Shop $shop, ?ChatConversation $conversation): bool
    {
        return $conversation !== null && $shop->aiRepliesEnabled() && $conversation->isAnsweredByAi()
            && $conversation->canReplyInApp() && $conversation->dmWindowOpen() && ! $conversation->personWroteRecently();
    }

    private function personWroteSince(StockRequest $request): bool
    {
        return collect($request->conversation?->messages ?? [])->contains(fn (array $message): bool => $message['fromShop']
            && ($message['byAssistant'] ?? false) !== true
            && isset($message['at']) && Carbon::parse($message['at'])->gte($request->restocked_at));
    }

    /**
     * The assistant writes to the buyer when the rules allow (see assistantCanTell).
     */
    private function tellAutomatically(Shop $shop, StockRequest $request, Product $product, ProductVariant $variant): bool
    {
        $conversation = $request->conversation;

        if (! $this->assistantCanTell($shop, $conversation)) {
            return false;
        }

        try {
            $this->sender->send($conversation, $this->message($conversation, $product, $variant), sender: null, byAssistant: true, assistantTag: self::TAG);
        } catch (MetaApiException $exception) {
            // Left for the team: the notification counts them as still waiting for a message.
            Log::info('Back-in-stock message not sent', ['conversation' => $conversation->id, 'error' => $exception->getMessage()]);

            return false;
        }

        $request->forceFill(['told_at' => now(), 'told_by' => null])->save();

        return true;
    }

    /**
     * "Black dress (M, black)".
     */
    private function itemName(Product $product, ProductVariant $variant): string
    {
        $details = implode(', ', array_filter([$variant->size, $variant->color], fn (?string $value): bool => $value !== null && trim($value) !== ''));

        return $details === '' ? $product->name : $product->name.' ('.$details.')';
    }

    /**
     * Whether the text has one of the words (as a whole word or phrase).
     *
     * @param  list<string>  $words
     */
    private static function says(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($word, '/').'(?![\p{L}])/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The buyer ordered this size anyway since asking (another sold-out wait, a phone call): no need to tell them.
     */
    private function alreadyBought(StockRequest $request): bool
    {
        if ($request->customer_id === null) {
            return false;
        }

        return Order::query()
            ->where('customer_id', $request->customer_id)
            ->where('created_at', '>=', $request->created_at)
            ->whereNotIn('status', OrderStatus::notSold())
            ->whereHas('items', fn ($items) => $items->where('variant_id', $request->product_variant_id))
            ->exists();
    }

    /**
     * The catalog size/color an order line points to: the product's only variant, or the one with that size and color.
     *
     * @param  array<string, mixed>  $item
     */
    private function variantFor(int $shopId, array $item): ?ProductVariant
    {
        if (! is_numeric($item['productId'] ?? null)) {
            return null;
        }

        $variants = ProductVariant::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $shopId)
            ->where('product_id', (int) $item['productId'])
            ->get();

        if ($variants->count() === 1) {
            return $variants->first();
        }

        $same = fn (?string $catalog, mixed $asked): bool => $asked === null || $asked === '' || mb_strtolower(trim((string) $catalog)) === mb_strtolower(trim((string) $asked));
        $matching = $variants->filter(fn (ProductVariant $variant): bool => $same($variant->size, $item['size'] ?? null) && $same($variant->color, $item['color'] ?? null));

        // "M" of a product that comes in two colors is not one variant: nothing to note until the buyer says which.
        return $matching->count() === 1 ? $matching->first() : null;
    }
}
