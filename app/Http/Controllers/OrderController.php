<?php

namespace App\Http\Controllers;

use App\Enums\ChatStatus;
use App\Enums\Courier;
use App\Enums\HandoffReason;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Events\OrderUpdated;
use App\Http\Requests\Orders\SaveOrderRequest;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\OnwayAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Account\SetupGuide;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Catalog\PromotionPricer;
use App\Services\Delivery\DeliveryException;
use App\Services\Delivery\DeliveryService;
use App\Services\Delivery\DeliveryServices;
use App\Services\Onway\OnwayShipper;
use App\Services\Orders\OrderConfirmationMessage;
use App\Services\Orders\OrderListFilters;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The order list, the order page, and creating or changing orders.
 * Status, payment and tracking changes go through OrderStatusController.
 */
class OrderController extends Controller
{
    public const PER_PAGE = 20;

    public function __construct(private CurrentShop $currentShop, private OrderPresenter $presenter, private PromotionPricer $pricer) {}

    public function index(Request $request): Response|RedirectResponse
    {
        // Staff land here after signing in; those without orders start where they may work instead.
        if (Gate::denies('viewAny', Order::class) && $this->currentShop->check()) {
            return redirect()->route($this->currentShop->homeRoute());
        }

        Gate::authorize('viewAny', Order::class);

        $filters = $request->validate(OrderListFilters::rules());

        $status = $filters['status'] ?? 'active';
        $search = trim($filters['q'] ?? '');

        // Everything but the status: the tiles count within the other filters.
        $base = fn (): Builder => OrderListFilters::apply(Order::query(), $filters);

        /** @var array<string, int> $counts */
        $counts = $base()->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();
        $counts['all'] = array_sum(array_intersect_key($counts, array_flip(OrderStatus::values())));
        // Delivered and paid orders leave the list for "history"; delivered ones still waiting for money stay active.
        $counts['history'] = OrderListFilters::applyStatus($base(), 'history')->count();
        $counts['delivered'] = ($counts['delivered'] ?? 0) - $counts['history'];
        $counts['active'] = array_sum(array_intersect_key($counts, array_flip(array_map(fn (OrderStatus $open): string => $open->value, OrderStatus::open())))) + $counts['delivered'];
        // Open orders paid by transfer or link whose money has not arrived: the ones to chase.
        $counts['awaiting'] = $base()
            ->whereIn('status', OrderStatus::open())
            ->where('payment_type', '!=', PaymentType::Cod)
            ->where('payment_status', PaymentStatus::Unpaid)
            ->count();

        $orders = OrderListFilters::applyStatus($base(), $status)
            ->with(['customer', 'items'])
            ->tap(fn (Builder $query) => OrderListFilters::applySort($query, $filters['sort'] ?? null, $filters['dir'] ?? null))
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Orders/Index', [
            'filters' => [
                'status' => $status,
                'period' => $filters['period'] ?? null,
                'courier' => $filters['courier'] ?? null,
                'payment' => $filters['payment'] ?? null,
                'q' => $search,
                'sort' => $filters['sort'] ?? 'date',
                'dir' => $filters['dir'] ?? 'desc',
            ],
            'counts' => $counts,
            'hasAnyOrders' => $counts['all'] > 0 || Order::query()->exists(),
            // The first-steps card for whoever sets the shop up, until every step is done or they hide it.
            'setup' => $this->setupCard($request),
            // Live: the page refreshes its list when an order comes in or changes (see lib/liveOrders).
            'total' => Inertia::live(
                fn (): int => $orders->total(),
                on: OrderUpdated::BROADCAST_NAME,
                channel: new PrivateChannel(OrderUpdated::channelName($this->currentShop->id() ?? 0)),
            ),
            'list' => Inertia::scroll($orders->through(fn (Order $order): array => $this->presenter->listItem($order))),
        ]);
    }

    /**
     * How far the shop's setup is, for the card on the orders page; null when it is done, hidden or not this person's job.
     *
     * @return array{done: int, total: int, next: string|null}|null
     */
    private function setupCard(Request $request): ?array
    {
        $shop = $this->currentShop->get();
        $guide = app(SetupGuide::class);

        if ($shop === null || ! ($request->user()?->can('update', $shop) ?? false)) {
            return null;
        }

        return $guide->progress($shop);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        Gate::authorize('create', Order::class);

        $chat = $request->integer('chat') > 0 ? ChatConversation::query()->with(['customer', 'order'])->find($request->integer('chat')) : null;

        // Reading a buyer's chat to prefill the order needs the chat permission; without it the form opens blank.
        if ($chat !== null && ! ($request->user()?->can('view', $chat) ?? false)) {
            $chat = null;
        }

        $madeNow = $chat?->currentOrder();

        if ($madeNow !== null) {
            Inertia::flash('success', __('An order was already made from this chat.'));

            return redirect()->route('orders.show', $madeNow);
        }

        $customer = $chat === null && $request->integer('customer') > 0 ? Customer::query()->find($request->integer('customer')) : null;

        return Inertia::render('Orders/Edit', [
            'order' => null,
            'draft' => $chat !== null ? $this->draftFromChat($chat) : $this->blankDraft($customer),
            'fromChat' => $chat === null ? null : [
                'id' => $chat->id,
                'buyerName' => $chat->buyer_name ?? $chat->customer?->name,
                'channel' => $chat->channel->value,
            ],
            ...$this->formOptions(),
        ]);
    }

    public function store(SaveOrderRequest $request, OrderService $orders, OrderConfirmationMessage $confirmation): RedirectResponse
    {
        $chat = $request->filled('chat_conversation_id') ? ChatConversation::query()->find($request->integer('chat_conversation_id')) : null;

        // Linking an order to a chat (and sending the confirmation into it) needs the chat permission.
        if ($chat !== null) {
            Gate::authorize('view', $chat);
        }

        $input = $request->orderInput();
        $service = $request->deliveryService();

        // A failed send must never leave an order that claims the service: the courier is set once the service accepts it.
        if ($service !== null) {
            $input['courier'] = null;
        }

        $order = $orders->create(
            $this->currentShop->get() ?? abort(404),
            $input,
            $request->user(),
            $request->boolean('confirm'),
            $chat,
        );

        $told = $order->status === OrderStatus::Confirmed ? $confirmation->send($order) : null;

        if ($service !== null) {
            return $this->sendWithDeliveryService($service, $order, $request, $told);
        }

        Inertia::flash('success', match (true) {
            $told === true => __('Order #:number confirmed. The buyer got the details in their chat.', ['number' => $order->number]),
            $order->status === OrderStatus::Confirmed => __('Order #:number saved and confirmed.', ['number' => $order->number]),
            default => __('Order #:number saved.', ['number' => $order->number]),
        });

        if ($told === false) {
            Inertia::flash('error', __('The buyer could not be messaged automatically. Please tell them yourself.'));
        }

        return redirect()->route('orders.show', $order);
    }

    /**
     * Hands a just-saved order to the delivery service chosen on the form. The order is kept either way; a refusal only
     * says why, and that it can be sent again from the order page.
     */
    private function sendWithDeliveryService(DeliveryService $service, Order $order, SaveOrderRequest $request, ?bool $told): RedirectResponse
    {
        $label = __($service->courier()->label());

        try {
            $order = $service->send($order, $request->user(), $request->deliveryInput());
        } catch (DeliveryException|ValidationException $exception) {
            $reason = $exception instanceof ValidationException ? (string) collect($exception->errors())->flatten()->first() : $exception->getMessage();

            if ($exception instanceof DeliveryException) {
                Log::warning('Delivery service failed', ['service' => $service->courier()->value, 'shop' => $order->shop_id, 'order' => $order->id, 'error' => $reason]);
            }

            Inertia::flash('error', __('Order #:number was saved, but :service did not take it: :reason You can send it again from the order page.', ['number' => $order->number, 'service' => $label, 'reason' => $reason]));

            return redirect()->route('orders.show', $order);
        }

        Inertia::flash('success', __('Order #:number was saved and sent with :service. Tracking number :tracking.', ['number' => $order->number, 'service' => $label, 'tracking' => $order->tracking_number]));

        if ($told === false) {
            Inertia::flash('error', __('The buyer could not be messaged automatically. Please tell them yourself.'));
        }

        return redirect()->route('orders.show', $order);
    }

    public function show(Request $request, Order $order): Response
    {
        Gate::authorize('view', $order);

        $order->load(['customer', 'items', 'events.actor', 'creator']);
        $shop = $this->currentShop->get() ?? abort(404);

        return Inertia::render('Orders/Show', [
            'order' => $this->presenter->detail($order, $shop, $request->user()?->can('viewFinancials', $shop) ?? false),
            'canEdit' => $order->status->isEditable() && ($request->user()?->can('update', $order) ?? false),
            'canDelete' => $request->user()?->can('delete', $order) ?? false,
            'hasPaymentDetails' => trim((string) ($shop->settings['payment_details'] ?? '')) !== '',
            'canEditShop' => $request->user()?->can('update', $shop) ?? false,
            'onway' => [
                ...$this->onwayOptions(),
                // The known parcel weight (kg, as Onway bills it); null when a product has no weight, then the owner picks it.
                'parcelWeight' => OnwayShipper::parcelWeightFor($order),
                'unweightedItems' => OnwayShipper::unweightedItems($order),
            ],
        ]);
    }

    public function edit(Order $order): Response|RedirectResponse
    {
        Gate::authorize('update', $order);

        if (! $order->status->isEditable()) {
            Inertia::flash('error', __('This order has gone to the courier and can no longer be changed.'));

            return redirect()->route('orders.show', $order);
        }

        $order->load(['customer', 'items.variant']);

        return Inertia::render('Orders/Edit', [
            'order' => ['id' => $order->id, 'number' => $order->number, 'status' => $order->status->value],
            'draft' => $this->draftFromOrder($order),
            'fromChat' => null,
            ...$this->formOptions(),
        ]);
    }

    public function update(SaveOrderRequest $request, Order $order, OrderService $orders): RedirectResponse
    {
        $orders->update($order, $request->orderInput(), $request->user());

        Inertia::flash('success', __('Saved.'));

        return redirect()->route('orders.show', $order);
    }

    public function destroy(Order $order): RedirectResponse
    {
        Gate::authorize('delete', $order);

        DB::transaction(function () use ($order): void {
            // The chat it was made from goes back to waiting for an order.
            if ($order->chat_conversation_id !== null) {
                $chat = ChatConversation::query()->find($order->chat_conversation_id);

                if ($chat !== null) {
                    $chat->status = ChatStatus::Open;

                    // Sorting out the deleted order is the team's job, not the assistant's.
                    if ($chat->isAnsweredByAi() && $this->currentShop->get()?->aiRepliesEnabled() === true) {
                        $chat->handOff(HandoffReason::TakenOver);
                    }

                    $chat->save();
                }
            }

            $order->delete();
        });

        Inertia::flash('success', __('Order #:number deleted.', ['number' => $order->number]));

        return redirect()->route('orders.index');
    }

    /**
     * Choices the order form needs: the catalog (searched on the phone, so no request per keystroke) and the option lists.
     *
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        $shop = $this->currentShop->get();

        return [
            'products' => Product::query()
                ->where('is_active', true)
                ->with('variants:id,product_id,size,color,stock_qty')
                ->orderBy('name')
                ->limit(1000)
                ->get(['id', 'name', 'name_en', 'sku', 'weight_kg', 'sell_price'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    // Found by the name the owner typed too, when the shop renamed it into Georgian.
                    'nameEn' => $product->name_en,
                    'sku' => $product->sku,
                    // Kilograms per piece ("0.3"), for the Onway.ge parcel weight.
                    'weightKg' => $product->weight_kg === null ? null : rtrim(rtrim($product->weight_kg, '0'), '.'),
                    // The price now: a running sale lowers it (multi-buy deals are worked out on orders from chats).
                    'price' => $this->pricer->unitPrice($product),
                    'regularPrice' => $product->sell_price,
                    'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                        'id' => $variant->id,
                        'size' => $variant->size,
                        'color' => $variant->color,
                        'stock' => $variant->stock_qty,
                    ])->all(),
                ])->all(),
            'deliveryServices' => array_map(fn (DeliveryService $service): array => [
                'courier' => $service->courier()->value,
                'label' => $service->courier()->label(),
                'connected' => true,
                'sendsOnCreate' => $service->sendsOnCreate(),
                'options' => $service->formOptions(),
            ], app(DeliveryServices::class)->available()),
            'defaultDeliveryFee' => Money::toInput($shop?->defaultDeliveryFee()),
            // Prices by city or district: the form sets the fee when the city matches one.
            'deliveryZones' => array_map(fn (array $zone): array => ['name' => $zone['name'], 'fee' => Money::toInput($zone['fee'])], $shop?->deliveryZones() ?? []),
        ];
    }

    /**
     * @return array{connected: bool}
     */
    private function onwayOptions(): array
    {
        return ['connected' => OnwayAccount::query()->where('status', OnwayAccount::STATUS_ACTIVE)->exists()];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankDraft(?Customer $customer): array
    {
        $shop = $this->currentShop->get();

        return [
            'customer' => $customer !== null ? $this->customerDraft($customer) : null,
            'channel' => $customer?->source_channel->value ?? $this->lastManualChannel()->value,
            'items' => [],
            'deliveryFee' => Money::toInput($shop?->deliveryFeeFor($customer?->city)),
            'discount' => '',
            'paymentType' => PaymentType::Cod->value,
            'paid' => false,
            'courier' => match (true) {
                ! DeliveryServices::enabled() => null,
                app(DeliveryServices::class)->for(Courier::Onway)?->isAvailable() === true => Courier::Onway->value,
                default => Courier::Manual->value,
            },
            'city' => $customer->city ?? '',
            'address' => $customer->address ?? '',
            'note' => '',
        ];
    }

    /**
     * Where this shop's most recent order (not a Shopify one) came from, so typed-in orders default to the shop's usual channel.
     */
    private function lastManualChannel(): OrderChannel
    {
        $channel = Order::query()->where('channel', '!=', OrderChannel::Shopify)->latest('id')->value('channel');

        return $channel instanceof OrderChannel ? $channel : OrderChannel::Instagram;
    }

    /**
     * The order form filled in from what the chat said. Items are matched to the exact size/color when the chat names it.
     *
     * @return array<string, mixed>
     */
    private function draftFromChat(ChatConversation $chat): array
    {
        $extracted = $chat->extracted;
        $productIds = array_values(array_filter(array_column($extracted['items'], 'productId')));
        $products = Product::query()->with('variants')->whereKey($productIds)->get()->keyBy('id');

        $items = [];

        foreach ($extracted['items'] as $item) {
            $product = $item['productId'] !== null ? $products->get($item['productId']) : null;

            if ($product === null) {
                $items[] = ['productId' => null, 'variantId' => null, 'name' => $item['name'], 'qty' => max(1, $item['quantity']), 'unitPrice' => ''];

                continue;
            }

            $matching = $product->variants->filter(fn (ProductVariant $variant): bool => ($item['size'] === null || mb_strtolower((string) $variant->size) === mb_strtolower($item['size']))
                && ($item['color'] === null || mb_strtolower((string) $variant->color) === mb_strtolower($item['color'])));

            $items[] = [
                'productId' => $product->id,
                'variantId' => $matching->count() === 1 ? $matching->first()?->id : ($product->variants->count() === 1 ? $product->variants->first()?->id : null),
                'name' => $product->name,
                'qty' => max(1, $item['quantity']),
                'unitPrice' => Money::toInput($this->pricer->unitPrice($product)),
            ];
        }

        $customer = $chat->customer;
        $draft = $this->blankDraft($customer);
        // Collected in person: no courier, no delivery fee (every courier delivery pays it), no address.
        $pickup = ($extracted['delivery'] ?? null) === 'pickup';
        $city = $pickup ? null : ($extracted['city'] ?? $customer->city ?? null);
        $sales = $this->salesForDraft($extracted['items'], $pickup, $city);
        $items = [...$items, ...$sales['gifts']];

        return [
            ...$draft,
            'customer' => $customer !== null ? $this->customerDraft($customer) : [
                'id' => null,
                'name' => $chat->buyer_name ?? '',
                'phone' => $this->phoneInput($extracted['phone']),
                'instagram' => '',
                'isRisky' => false,
                'refusedCount' => 0,
            ],
            'channel' => $chat->channel->value,
            'items' => $items,
            // How the buyer told the AI assistant they will pay.
            'paymentType' => PaymentType::tryFrom((string) ($extracted['payment'] ?? ''))->value ?? $draft['paymentType'],
            'city' => $pickup ? '' : ($extracted['city'] ?? $customer->city ?? ''),
            'address' => $pickup ? '' : ($extracted['address'] ?? $customer->address ?? ''),
            'discount' => $sales['discount'],
            'deliveryFee' => Money::toInput($this->currentShop->get()?->deliveryFeeFor($city)),
            ...($sales['freeDelivery'] ? ['deliveryFee' => '0'] : []),
            'note' => $sales['note'],
            ...($pickup ? ['courier' => null, 'deliveryFee' => '0', 'note' => trim(__('The buyer collects it in person.').'
'.$sales['note'])] : []),
        ];
    }

    /**
     * What the running sales do to an order from a chat (item prices are already sale prices): the multi-buy and order
     * discount, free delivery, free gifts as extra items, and a note naming the sales.
     *
     * @param  list<array{productId: int|null, quantity: int}>  $chatItems
     * @return array{discount: string, freeDelivery: bool, gifts: list<array<string, mixed>>, note: string}
     */
    private function salesForDraft(array $chatItems, bool $pickup, ?string $city = null): array
    {
        $shop = $this->currentShop->get() ?? abort(404);
        $quote = $this->pricer->quote(array_map(fn (array $item): array => ['productId' => $item['productId'], 'quantity' => max(1, $item['quantity'])], $chatItems), $shop, delivery: $pickup ? 'pickup' : 'courier', city: $city);

        $gifts = array_map(fn (Product $gift): array => [
            'productId' => $gift->id,
            'variantId' => $gift->variants()->count() === 1 ? $gift->variants()->value('id') : null,
            'name' => $gift->name,
            'qty' => 1,
            'unitPrice' => '0',
        ], $quote['gifts']);

        return [
            'discount' => $quote['discount'] > 0 ? Money::toInput($quote['discount']) : '',
            'freeDelivery' => ! $pickup && $quote['deliveryFee'] === 0,
            'gifts' => $gifts,
            'note' => $quote['deals'] === [] ? '' : __('Sales: :names', ['names' => implode(', ', $quote['deals'])]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function draftFromOrder(Order $order): array
    {
        return [
            'customer' => $order->customer !== null ? $this->customerDraft($order->customer) : null,
            'channel' => $order->channel->value,
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'productId' => $item->variant?->product_id,
                'variantId' => $item->variant_id,
                'name' => $item->product_name,
                'qty' => $item->qty,
                'unitPrice' => Money::toInput($item->unit_price),
            ])->all(),
            'deliveryFee' => Money::toInput($order->delivery_fee),
            'discount' => $order->discount > 0 ? Money::toInput($order->discount) : '',
            'paymentType' => $order->payment_type->value,
            'paid' => $order->payment_status->isSettled(),
            'courier' => $order->courier?->value,
            'city' => $order->city ?? '',
            'address' => $order->delivery_address ?? '',
            'note' => $order->note ?? '',
        ];
    }

    /**
     * @return array{id: int|null, name: string, phone: string, instagram: string, isRisky: bool, refusedCount: int}
     */
    private function customerDraft(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $this->phoneInput($customer->phone),
            'instagram' => $customer->instagram_handle ?? '',
            'isRisky' => $customer->isRisky(),
            'refusedCount' => $customer->refused_count,
            'isBlacklisted' => $customer->isBlacklisted(),
            'blacklistReason' => $customer->blacklist_reason,
        ];
    }

    /**
     * "+995555123456" → "555 12 34 56", shown after the fixed +995 prefix in the form.
     */
    private function phoneInput(?string $phone): string
    {
        return $phone !== null ? substr((string) PhoneNormalizer::format($phone), 5) : '';
    }
}
