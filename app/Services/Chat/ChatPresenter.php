<?php

namespace App\Services\Chat;

use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\ConsentAnswer;
use App\Models\Appointment;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Services\Assistant\ChatConsentGate;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Booking\ClinicTime;
use App\Services\Catalog\PromotionPricer;
use App\Support\Countries;
use App\Support\Money;
use App\Support\ShopTime;
use App\Support\Tenancy\CurrentShop;
use App\Support\Terms;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Turns a stored chat analysis into what the inbox shows.
 *
 * Stock, prices, the summary and the template reply (the rule-based assistant's answer) are worked out on every view, not stored,
 * so they follow the live catalog and the viewer's language. The reply is written in the buyer's language.
 */
class ChatPresenter
{
    /** @var Collection<int, Product>|null Catalog rows for a whole list page, loaded once by preload(). */
    private ?Collection $products = null;

    /** What a message answers, for labels (translation keys). */
    public const CONTEXT_LABELS = [
        'story_reply' => 'Replied to your story',
        'story_mention' => 'Mentioned you in a story',
        'post_share' => 'Shared your post',
        'reel_share' => 'Shared your reel',
        'ad' => 'Came from your ad',
        'post' => 'Came from your post',
        'comment' => 'Commented on your post',
    ];

    public function __construct(private CurrentShop $currentShop, private PromotionPricer $pricer) {}

    /**
     * Clothes and shoes are bought by fit, so replies talk about sizes and body measurements.
     * Other shops get neutral wording with their own option names ("volume", "weight", "model").
     */
    private function sellsByFit(): bool
    {
        return $this->currentShop->get()?->type()->sellsByFit() ?? false;
    }

    /**
     * What the shop calls a product's first or second option, lowercased for the middle of a sentence.
     */
    private function optionName(int $index, string $lang): string
    {
        $labels = $this->currentShop->get()?->optionLabels($lang) ?? [__('Option', [], $lang), __('Color', [], $lang)];

        return mb_strtolower($labels[$index]);
    }

    /**
     * Loads every product the given chats mention in one query, so a list page does not query per card.
     *
     * @param  iterable<ChatConversation>  $conversations
     */
    public function preload(iterable $conversations): void
    {
        $ids = [];

        foreach ($conversations as $conversation) {
            array_push($ids, ...array_filter(array_column($conversation->extracted['items'], 'productId')));
        }

        $this->products = Product::query()->with('variants')->whereIn('id', array_unique($ids))->get()->keyBy('id');
    }

    /**
     * A card in the inbox. Open orders say what is still missing; open questions carry their answer,
     * so most of them can be answered straight from the list.
     *
     * @return array<string, mixed>
     */
    public function listItem(ChatConversation $conversation): array
    {
        $buyerMessages = array_values(array_filter($conversation->messages, fn (array $message): bool => ! $message['fromShop']));
        $lastBuyerText = $buyerMessages === [] ? '' : $this->previewText($buyerMessages[array_key_last($buyerMessages)]);
        $isOpen = $conversation->status === ChatStatus::Open;
        $section = $conversation->section($this->aiEnabled());

        $card = [
            'id' => $conversation->id,
            'channel' => $conversation->channel->value,
            'status' => $conversation->status->value,
            'intent' => $conversation->intent->value,
            'section' => $section,
            'tags' => $conversation->tags,
            'buyerName' => $conversation->buyer_name ?? $conversation->customer->name ?? null,
            'preview' => mb_strimwidth(preg_replace('/\s+/u', ' ', $lastBuyerText) ?? '', 0, 140, '…'),
            'summary' => $this->summary($conversation, $conversation->extracted['items']),
            'itemsCount' => count($conversation->extracted['items']),
            'hasContact' => $conversation->extracted['phone'] !== null,
            'isRisky' => $conversation->customer?->isRisky() ?? false,
            // Already bought before: worth knowing before answering.
            'isKnownCustomer' => $conversation->customer !== null && ! $conversation->customer->isLead(),
            // Hot or warm lead, or already a customer (see Customer::leadStatus); null when neither.
            'leadStatus' => $conversation->customer?->leadStatus(),
            // Last activity: for an imported thread, when the latest message came in.
            'createdAt' => ($conversation->last_message_at ?? $conversation->created_at)->locale(app()->getLocale())->diffForHumans(),
            'isImported' => $conversation->isImported(),
            // Who is answering: the assistant, or a person (and why it was passed to one).
            'handler' => $conversation->isAnsweredByAi() && $this->aiEnabled() ? 'ai' : 'person',
            // Who from the team has taken it ("Nino is answering"); null when anyone may.
            'claim' => $this->claim($conversation),
            // The owner blocked this buyer from AI replies; a long AI chat may need a look ("Might need help").
            'blocked' => $conversation->isBlockedFromAi(),
            'needsReview' => $section === 'review',
            'aiReplies' => $conversation->ai_replies,
            // A person has the chat and can hand it back to the assistant ("Let AI answer").
            'canResumeAi' => $conversation->canResumeAi($this->aiEnabled()),
            'handoff' => $conversation->handoff_reason === null ? null : [
                'reason' => $conversation->handoff_reason->value,
                'label' => __($conversation->handoff_reason->label()),
                'at' => $conversation->handoff_at?->locale(app()->getLocale())->diffForHumans(),
            ],
            'missing' => null,
            'total' => null,
        ];

        // The topic decides what the card shows, whichever pile it is in.
        $topicSection = $conversation->intent->section();

        if ($isOpen && $topicSection === 'orders') {
            $items = $this->itemsWithStock($conversation->extracted['items']);
            $card['missing'] = $this->missing($conversation, $items);
            $card['total'] = $this->total($items);
        }

        return $card;
    }

    /**
     * What to answer now and what is still missing for an order: the suggested reply the team sees,
     * and what the AI assistant sends on its own.
     *
     * @return array{reply: string, missing: list<string>}
     */
    public function draft(ChatConversation $conversation): array
    {
        $this->preload([$conversation]);
        $items = $this->itemsWithStock($conversation->extracted['items']);
        $missing = $conversation->intent === ChatIntent::Order ? $this->missing($conversation, $items) : [];

        return ['reply' => $this->reply($conversation, $items, $missing), 'missing' => $missing];
    }

    /**
     * @return array{name: string, mine: bool, since: string}|null
     */
    private function claim(ChatConversation $conversation): ?array
    {
        $claimer = $conversation->status === ChatStatus::Open && $conversation->isClaimed() ? $conversation->loadMissing('claimer:id,name')->claimer : null;

        return $claimer === null ? null : [
            'name' => $claimer->name,
            'mine' => $claimer->id === auth()->id(),
            'since' => $conversation->claimed_at->locale(app()->getLocale())->diffForHumans(),
        ];
    }

    private function aiEnabled(): bool
    {
        return $this->currentShop->get()?->aiRepliesEnabled() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(ChatConversation $conversation): array
    {
        $items = $this->itemsWithStock($conversation->extracted['items']);
        $missing = $conversation->intent === ChatIntent::Order ? $this->missing($conversation, $items) : [];
        $customer = $conversation->customer;

        return [
            ...$this->listItem($conversation),
            'confidence' => $conversation->confidence,
            'analyzer' => $conversation->analyzer,
            'language' => $conversation->language,
            'messages' => $this->messages($conversation),
            // Earlier messages of an imported thread are history; the current request starts here.
            'requestFrom' => $conversation->request_from,
            'reach' => $this->reach($conversation),
            'phone' => PhoneNormalizer::format($conversation->extracted['phone']),
            'phoneE164' => $conversation->extracted['phone'],
            'city' => $conversation->extracted['city'],
            'address' => $conversation->extracted['address'],
            'items' => $items,
            'total' => $this->total($items),
            'missing' => $missing,
            'customer' => $customer === null ? null : [
                'id' => $customer->id,
                'name' => $customer->name,
                'isRisky' => $customer->isRisky(),
                'refusedCount' => $customer->refused_count,
                'isLead' => $customer->isLead(),
                'leadLevel' => $customer->lead_level?->value,
                'leadReason' => $customer->lead_reason,
                // How many chats this person has sent: "returning" buyers are worth a closer look.
                'chatsCount' => $customer->conversations()->count(),
            ],
            // The order made from this request (needs `order` loaded). An order from an earlier request of the thread
            // does not count: the buyer is asking about something new.
            'order' => $conversation->relationLoaded('order') && ($order = $conversation->currentOrder()) !== null
                ? ['id' => $order->id, 'number' => $order->number, 'status' => $order->status->value]
                : null,
            'transcript' => $conversation->transcript,
            // A clinic only: whether the patient lets the AI read their messages.
            'consent' => $this->currentShop->get()?->isClinic() === true && $conversation->isImported() ? $this->consent($conversation) : null,
            // A clinic's visits booked from this chat (by the assistant or the team).
            'appointments' => $this->appointments($conversation),
            'date' => ShopTime::local($conversation->created_at)->locale(app()->getLocale())->translatedFormat('j F, H:i'),
        ];
    }

    /**
     * The patient's answer about the AI; "none" when they have not answered the current question.
     *
     * @return array{answer: string, label: string, date: string|null}
     */
    public function consent(ChatConversation $conversation): array
    {
        return $this->consentAnswer($conversation->ai_consent, $conversation->ai_consent_version, $conversation->ai_consent_at);
    }

    /**
     * @return array{answer: string, label: string, date: string|null}
     */
    public function consentAnswer(?ConsentAnswer $answer, ?string $version, ?CarbonInterface $answeredAt): array
    {
        // A yes to an older version of the question is no longer a yes.
        $answer = $answer === ConsentAnswer::Granted && $version !== ChatConsentGate::version() ? null : $answer;

        return [
            'answer' => $answer->value ?? 'none',
            'label' => __($answer?->label() ?? 'No answer about AI yet'),
            'date' => $answer !== null && $answeredAt !== null
                ? ShopTime::local($answeredAt)->locale(app()->getLocale())->translatedFormat('j M Y, H:i')
                : null,
        ];
    }

    /**
     * @return list<array{id: int, date: string, time: string, serviceName: string|null, doctorName: string|null, status: string}>
     */
    private function appointments(ChatConversation $conversation): array
    {
        $shop = app(CurrentShop::class)->get();

        if ($shop === null || ! $shop->hasBookings()) {
            return [];
        }

        return Appointment::query()
            ->with('doctor')
            ->where('chat_conversation_id', $conversation->id)
            ->latest('starts_at')
            ->limit(5)
            ->get()
            ->map(function (Appointment $visit) use ($shop): array {
                $at = ClinicTime::local($shop, $visit->starts_at)->locale(app()->getLocale());

                return [
                    'id' => $visit->id,
                    'date' => $at->translatedFormat('j F'),
                    'time' => $at->format('H:i'),
                    'serviceName' => $visit->service_name,
                    'doctorName' => $visit->doctor?->name,
                    'status' => __($visit->status->label()),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Messages with a readable time: just the clock today, the day and clock before that.
     *
     * @return list<array<string, mixed>>
     */
    private function messages(ChatConversation $conversation): array
    {
        $locale = app()->getLocale();

        $productNames = $this->productNames($conversation);

        return array_map(function (array $message) use ($locale, $conversation, $productNames): array {
            if (isset($message['at'])) {
                $at = ShopTime::local(Carbon::parse($message['at']))->locale($locale);
                $message['time'] = $at->isSameDay(ShopTime::now()) ? $at->format('H:i') : $at->translatedFormat($at->isCurrentYear() ? 'j M, H:i' : 'j M Y, H:i');
            }

            // Saved photos and files open through short-lived private links; never the stored path itself.
            $message['media'] = array_map(fn (array $media): array => [
                'id' => $media['id'],
                'type' => $media['type'],
                'url' => $media['path'] !== null ? $this->mediaUrl($conversation, $media['id']) : null,
            ], $message['media'] ?? []);

            if (isset($message['context'])) {
                $context = $message['context'];
                $message['context'] = [
                    'kind' => $context['kind'],
                    'title' => $context['title'] ?? null,
                    'caption' => $context['caption'] ?? null,
                    'permalink' => $context['permalink'] ?? null,
                    'imageUrl' => isset($context['imagePath']) ? $this->mediaUrl($conversation, 'context-'.$message['mid']) : null,
                ];
            }

            if (isset($message['replyTo'])) {
                $quoted = $conversation->quotedBy($message);
                $message['quote'] = [
                    'fromShop' => $quoted !== null ? (bool) $quoted['fromShop'] : null,
                    'text' => $quoted !== null ? mb_strimwidth($this->previewText($quoted), 0, 200, '…') : null,
                ];
                unset($message['replyTo']);
            }

            // A photo the assistant sent has no words: it shows which product it was.
            $sentPhoto = ($message['fromShop'] ?? false) && ($message['byAssistant'] ?? false) && ($message['text'] ?? '') === '' && isset($message['productIds']);

            if ($sentPhoto) {
                $message['text'] = implode(', ', array_filter(array_map(fn (int $id): ?string => $productNames[$id] ?? null, $message['productIds'])));
            }

            // What the photo or post was recognised as.
            $message['recognised'] = ! $sentPhoto && isset($message['productIds'])
                ? ['by' => $message['matchedBy'] ?? 'post', 'names' => array_values(array_filter(array_map(fn (int $id): ?string => $productNames[$id] ?? null, $message['productIds'])))]
                : null;

            unset($message['productIds'], $message['matchedBy']);

            return $message;
        }, $conversation->messages);
    }

    /**
     * A message in one line for the list: its words, or what it is when it has none (a photo, a story reply…).
     *
     * @param  array<string, mixed>  $message
     */
    private function previewText(array $message): string
    {
        if (($message['text'] ?? '') !== '') {
            return ($message['comment'] ?? false) ? '💬 '.$message['text'] : $message['text'];
        }

        return match (true) {
            isset($message['context']['kind']) => '↩︎ '.__(self::CONTEXT_LABELS[$message['context']['kind']] ?? 'Message'),
            ($message['attachment'] ?? null) === 'image' => '📷 '.__('Photo'),
            ($message['attachment'] ?? null) === 'video' => '🎬 '.__('Video'),
            ($message['attachment'] ?? null) === 'audio' => '🎙 '.__('Voice message'),
            default => '📎 '.__('File'),
        };
    }

    /**
     * @return array<int, string>
     */
    private function productNames(ChatConversation $conversation): array
    {
        $ids = collect($conversation->messages)->pluck('productIds')->flatten()->filter()->unique()->all();

        return $ids === [] ? [] : Product::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    private function mediaUrl(ChatConversation $conversation, string $mediaId): string
    {
        return URL::temporarySignedRoute('inbox.media', now()->addMinutes(30), ['conversation' => $conversation->id, 'media' => $mediaId]);
    }

    /**
     * How the reply gets to the buyer: sent from here (imported, within Meta's window), or copied into their app.
     *
     * @return array{canSend: bool, viaComment: bool, humanAgent: bool, pasted: bool, account: string|null, windowClosed: bool, disconnected: bool, isDemo: bool, whatsapp: bool}
     */
    private function reach(ChatConversation $conversation): array
    {
        $connection = $conversation->isImported() && $conversation->relationLoaded('channelConnection') ? $conversation->channelConnection : null;
        // The person reading this page is the one who would send.
        $canSend = $connection !== null && $conversation->canReplyInApp(byPerson: true);
        $viaComment = $canSend && ! $conversation->dmWindowOpen() && $conversation->answerableComment() !== null;

        return [
            'canSend' => $canSend,
            // Answered as a private reply to their comment (they have not written a direct message in the last 24 hours).
            'viaComment' => $viaComment,
            // Past the 24-hour window but within 7 days: sent as a human agent reply.
            'humanAgent' => $canSend && ! $viaComment && ! $conversation->dmWindowOpen(),
            // Pasted in by hand: not linked to an Instagram or Facebook conversation, so there is nothing to send into.
            'pasted' => ! $conversation->isImported(),
            'account' => $connection?->name,
            // Imported, but the buyer's last message is older than Meta allows replies to.
            'windowClosed' => $connection !== null && $connection->isActive() && ! $canSend,
            // Imported from an account that was disconnected or needs logging in again.
            'disconnected' => $conversation->isImported() && ($connection === null || ! $connection->isActive()),
            'isDemo' => $connection !== null && $connection->is_demo,
            // WhatsApp only allows (free) replies within 24 hours; after that, answer in the WhatsApp Business app.
            'whatsapp' => $conversation->isWhatsapp(),
        ];
    }

    /**
     * @param  list<array{productId: int|null, name: string, size: string|null, color: string|null, quantity: int}>  $items
     * @return list<array<string, mixed>>
     */
    private function itemsWithStock(array $items): array
    {
        $ids = array_values(array_filter(array_column($items, 'productId')));
        /** @var Collection<int, Product> $products */
        $products = $this->products ?? Product::query()->with('variants')->whereIn('id', $ids)->get()->keyBy('id');

        return array_map(function (array $item) use ($products): array {
            $product = $item['productId'] !== null ? $products->get($item['productId']) : null;

            if ($product === null) {
                return [...$item, 'price' => null, 'stock' => 'missing', 'available' => null, 'sizesInStock' => [], 'hasSizes' => false, 'hasColors' => false];
            }

            $sizesInStock = $product->variants->where('stock_qty', '>', 0)->pluck('size')->filter()->unique()->values()->all();
            $hasSizes = $product->variants->pluck('size')->filter()->isNotEmpty();
            $hasColors = $product->variants->pluck('color')->filter()->unique()->count() > 1;

            $candidates = $product->variants->filter(fn ($variant): bool => ($item['size'] === null || mb_strtolower((string) $variant->size) === mb_strtolower($item['size']))
                && ($item['color'] === null || mb_strtolower((string) $variant->color) === mb_strtolower($item['color'])));

            $available = (int) $candidates->sum('stock_qty');
            $pinned = (! $hasSizes || $item['size'] !== null) && (! $hasColors || $item['color'] !== null);

            $stock = match (true) {
                $available === 0 => 'out',
                ! $pinned => 'choose',
                $available < $item['quantity'] => 'low',
                default => 'in',
            };

            return [
                ...$item,
                'name' => $product->name,
                // What the buyer pays now (a running sale lowers it).
                'price' => $this->pricer->unitPrice($product),
                'stock' => $stock,
                'available' => $available,
                'sizesInStock' => $sizesInStock,
                'hasSizes' => $hasSizes,
                'hasColors' => $hasColors,
            ];
        }, $items);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function total(array $items): ?int
    {
        $priced = array_filter($items, fn (array $item): bool => $item['price'] !== null);

        return $priced === [] ? null : array_sum(array_map(fn (array $item): int => $item['price'] * $item['quantity'], $priced));
    }

    /**
     * What is still needed before the order can be sent.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    private function missing(ChatConversation $conversation, array $items): array
    {
        $missing = [];

        if ($items === []) {
            $missing[] = 'product';
        }

        if (collect($items)->contains(fn (array $item): bool => $item['hasSizes'] && $item['size'] === null)) {
            $missing[] = 'size';
        }

        if (collect($items)->contains(fn (array $item): bool => $item['hasColors'] && $item['color'] === null)) {
            $missing[] = 'color';
        }

        if ($conversation->extracted['phone'] === null) {
            $missing[] = 'phone';
        }

        if ($conversation->extracted['address'] === null) {
            $missing[] = 'address';
        }

        return $missing;
    }

    /**
     * One line for the owner, in the viewer's language.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function summary(ChatConversation $conversation, array $items): string
    {
        $shop = $this->currentShop->get();
        $fallback = match (true) {
            $shop?->hasBookings() === true => Terms::forShop($shop)->t('The patient'),
            $shop?->isShop() === false => __('The customer'),
            default => __('The buyer'),
        };
        $name = $conversation->buyer_name ?? $conversation->customer->name ?? $fallback;
        $products = implode(', ', array_map(fn (array $item): string => $this->itemLabel($item), $items));
        $replace = ['name' => $name, 'items' => $products];

        return match ($conversation->intent) {
            ChatIntent::Order => $items === [] ? __(':name wants to place an order.', $replace) : __(':name wants to order :items.', $replace),
            ChatIntent::Size => $items === [] ? __(':name asks about sizes.', $replace) : __(':name asks about sizes of :items.', $replace),
            ChatIntent::Price => $items === [] ? __(':name asks about prices.', $replace) : __(':name asks the price of :items.', $replace),
            ChatIntent::Stock => $items === [] ? __(':name asks what is available.', $replace) : __(':name asks if :items is available.', $replace),
            ChatIntent::Delivery => __(':name asks about delivery.', $replace),
            ChatIntent::Return => $items === [] ? __(':name wants to return or exchange an item.', $replace) : __(':name wants to return or exchange :items.', $replace),
            ChatIntent::Info => __(':name has a question.', $replace),
        };
    }

    /**
     * A ready-to-send reply in the buyer's language. The owner reviews and edits it before sending.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $missing
     */
    private function reply(ChatConversation $conversation, array $items, array $missing): string
    {
        $lang = $conversation->language;
        $tr = fn (string $key, array $replace = []): string => __($key, $replace, $lang);
        $lines = [$this->greeting($conversation->buyer_name, $tr)];

        // The template replies are about products: a clinic or responder gets the neutral one.
        if ($this->currentShop->get()?->isShop() === false) {
            return implode("\n", [...$lines, $tr('Thank you for your message! How can we help you?')]);
        }

        $topics = array_values(array_unique([$conversation->intent, ...array_map(fn (string $tag): ChatIntent => ChatIntent::from($tag), $conversation->tags)], SORT_REGULAR));

        // An order reply already covers price and stock.
        if ($conversation->intent === ChatIntent::Order) {
            $topics = [ChatIntent::Order];
        }

        foreach ($topics as $topic) {
            array_push($lines, ...$this->replyLines($topic, $conversation, $items, $missing, $tr, $lang));
        }

        return implode("\n", array_values(array_unique(array_filter($lines))));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $missing
     * @param  callable(string, array<string, string>=): string  $tr
     * @return list<string>
     */
    private function replyLines(ChatIntent $topic, ChatConversation $conversation, array $items, array $missing, callable $tr, string $lang): array
    {
        $lines = [];

        switch ($topic) {
            case ChatIntent::Order:
                foreach ($items as $item) {
                    if ($item['stock'] === 'out') {
                        $lines[] = $tr(':item is out of stock right now.', ['item' => $this->itemLabel($item)]);

                        if ($item['sizesInStock'] !== []) {
                            $lines[] = $this->sellsByFit()
                                ? $tr('Available sizes: :sizes.', ['sizes' => implode(', ', $item['sizesInStock'])])
                                : $tr('Available :option: :values.', ['option' => $this->optionName(0, $lang), 'values' => implode(', ', $item['sizesInStock'])]);
                        }
                    }
                }

                if ($missing !== []) {
                    $asks = array_map(fn (string $field): string => match ($field) {
                        'size' => $tr('the :option', ['option' => $this->optionName(0, $lang)]),
                        'color' => $tr('the :option', ['option' => $this->optionName(1, $lang)]),
                        default => $tr(match ($field) {
                            'product' => 'which item you want',
                            'phone' => 'your phone number',
                            default => 'the delivery address',
                        }),
                    }, $missing);

                    $lines[] = $tr('Thank you for your order! To finish it, please send :missing.', ['missing' => implode(', ', $asks)]);

                    break;
                }

                $total = $this->total($items);
                $lines[] = $tr('Thank you for your order! :items, total :total.', [
                    'items' => implode(', ', array_map(fn (array $item): string => $this->itemLabel($item, true), $items)),
                    'total' => $total !== null ? Money::format($total, $lang) : '—',
                ]);
                $address = trim(implode(', ', array_filter([$conversation->extracted['address'], $conversation->extracted['city']])));
                $lines[] = $tr('We will deliver it to :address and confirm the delivery time shortly.', ['address' => $address]);

                break;

            case ChatIntent::Size:
                $byFit = $this->sellsByFit();

                if ($items === []) {
                    $lines[] = $byFit
                        ? $tr('Which item are you asking about? Send a photo or its name and we will tell you the sizes.')
                        : $tr('Which item are you asking about? Send a photo or its name and we will tell you what we have.');

                    break;
                }

                foreach ($items as $item) {
                    $values = implode(', ', $item['sizesInStock']);

                    $lines[] = match (true) {
                        ! $item['hasSizes'] => $byFit ? $tr(':item comes in one size.', ['item' => $item['name']]) : $tr(':item comes in one option.', ['item' => $item['name']]),
                        $item['sizesInStock'] === [] => $tr(':item is out of stock right now.', ['item' => $item['name']]),
                        $byFit => $tr(':item comes in sizes :sizes.', ['item' => $item['name'], 'sizes' => $values]),
                        default => $tr(':item comes in :option :values.', ['item' => $item['name'], 'option' => $this->optionName(0, $lang), 'values' => $values]),
                    };
                }

                // Measurements only help with clothes and shoes.
                if ($byFit) {
                    $lines[] = $tr('Tell us your usual size, height and weight and we will help you choose.');
                }

                break;

            case ChatIntent::Price:
                if ($items === []) {
                    $lines[] = $tr('Which item are you asking about? Send a photo and we will tell you the price.');

                    break;
                }

                foreach ($items as $item) {
                    if ($item['price'] !== null) {
                        $lines[] = $tr(':item costs :price.', ['item' => $item['name'], 'price' => Money::format($item['price'], $lang)]);
                    }
                }

                break;

            case ChatIntent::Stock:
                if ($items === []) {
                    $lines[] = $tr('Which item are you looking for? Send a photo and we will check.');

                    break;
                }

                foreach ($items as $item) {
                    $lines[] = match (true) {
                        $item['stock'] === 'out' || $item['stock'] === 'missing' => $tr('Sorry, :item is out of stock right now. We can message you when it is back.', ['item' => $this->itemLabel($item)]),
                        $item['hasSizes'] && $item['size'] === null => $this->sellsByFit()
                            ? $tr('Yes, :item is available in sizes :sizes.', ['item' => $item['name'], 'sizes' => implode(', ', $item['sizesInStock'])])
                            : $tr('Yes, :item is available: :values.', ['item' => $item['name'], 'values' => implode(', ', $item['sizesInStock'])]),
                        default => $tr('Yes, :item is available.', ['item' => $this->itemLabel($item)]),
                    };
                }

                break;

            case ChatIntent::Delivery:
                $city = $conversation->extracted['city'];
                $lines[] = $city !== null
                    ? $tr('Yes, we deliver to :city. We will tell you the delivery price and time.', ['city' => $city])
                    : $tr('We deliver all over :country. Tell us your city and we will tell you the delivery price and time.', ['country' => Countries::name($this->currentShop->get()?->country ?? Countries::GEORGIA, $lang)]);

                break;

            case ChatIntent::Return:
                $lines[] = $tr('We are sorry about that! Please send a photo of the item and your order number, and we will arrange a return or exchange.');

                break;

            case ChatIntent::Info:
                $lines[] = $tr('Thank you for your message! How can we help you?');

                break;
        }

        return $lines;
    }

    /**
     * @param  callable(string, array<string, string>=): string  $tr
     */
    private function greeting(?string $buyerName, callable $tr): string
    {
        // Greet by first name, but not by an Instagram handle ("nino.b_92").
        $firstName = $buyerName !== null && preg_match('/^[\p{L}\-]+(\s|$)/u', $buyerName) === 1 && preg_match('/[._\d]/', $buyerName) !== 1
            ? explode(' ', $buyerName)[0]
            : null;

        return $firstName !== null ? $tr('Hello, :name!', ['name' => $firstName]) : $tr('Hello!');
    }

    /**
     * "შავი საღამოს კაბა (M, შავი)", with "× 2" when asked for.
     *
     * @param  array<string, mixed>  $item
     */
    private function itemLabel(array $item, bool $withQuantity = false): string
    {
        $details = array_filter([$item['size'], $item['color']]);
        $label = $item['name'].($details === [] ? '' : ' ('.implode(', ', $details).')');

        return $withQuantity && $item['quantity'] > 1 ? $label.' × '.$item['quantity'] : $label;
    }
}
