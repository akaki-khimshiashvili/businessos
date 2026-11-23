<?php

namespace App\Http\Controllers;

use App\Enums\ChatStatus;
use App\Enums\Courier;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Http\Requests\Orders\SaveOrderRequest;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Chat\SampleChats;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The order list, the order page, and creating or changing orders.
 * Status, payment and tracking changes go through OrderStatusController.
 */
class OrderController extends Controller
{
    public const PER_PAGE = 20;

    private const PERIODS = ['today', 'week', 'month'];

    private const PAYMENT_FILTERS = ['awaiting', 'with_courier', 'settled'];

    public function __construct(private CurrentShop $currentShop, private OrderPresenter $presenter) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Order::class);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'all', ...OrderStatus::values()])],
            'period' => ['nullable', Rule::in(self::PERIODS)],
            'courier' => ['nullable', Rule::enum(Courier::class)],
            'payment' => ['nullable', Rule::in(self::PAYMENT_FILTERS)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $status = $filters['status'] ?? 'active';
        $search = trim($filters['q'] ?? '');

        // Everything but the status: the tiles count within the other filters.
        $base = fn (): Builder => $this->filtered(Order::query(), $filters, $search);

        /** @var array<string, int> $counts */
        $counts = $base()->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();
        $counts['active'] = array_sum(array_intersect_key($counts, array_flip(array_map(fn (OrderStatus $open): string => $open->value, OrderStatus::open()))));
        $counts['all'] = array_sum(array_intersect_key($counts, array_flip(OrderStatus::values())));
        // Open orders paid by transfer or link whose money has not arrived: the ones to chase.
        $counts['awaiting'] = $base()
            ->whereIn('status', OrderStatus::open())
            ->where('payment_type', '!=', PaymentType::Cod)
            ->where('payment_status', PaymentStatus::Unpaid)
            ->count();

        $orders = $base()
            ->when($status === 'active', fn (Builder $query) => $query->whereIn('status', OrderStatus::open()))
            ->when(! in_array($status, ['active', 'all'], true), fn (Builder $query) => $query->where('status', $status))
            ->with(['customer', 'items'])
            ->latest()
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Orders/Index', [
            'filters' => [
                'status' => $status,
                'period' => $filters['period'] ?? null,
                'courier' => $filters['courier'] ?? null,
                'payment' => $filters['payment'] ?? null,
                'q' => $search,
            ],
            'counts' => $counts,
            'hasAnyOrders' => $counts['all'] > 0 || Order::query()->exists(),
            'total' => $orders->total(),
            'list' => Inertia::scroll($orders->through(fn (Order $order): array => $this->presenter->listItem($order))),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        Gate::authorize('create', Order::class);

        $chat = $request->integer('chat') > 0 ? ChatConversation::query()->with(['customer', 'order'])->find($request->integer('chat')) : null;

        if ($chat?->order !== null) {
            Inertia::flash('success', __('An order was already made from this chat.'));

            return redirect()->route('orders.show', $chat->order);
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

    public function store(SaveOrderRequest $request, OrderService $orders): RedirectResponse
    {
        $chat = $request->filled('chat_conversation_id') ? ChatConversation::query()->find($request->integer('chat_conversation_id')) : null;

        $order = $orders->create(
            $this->currentShop->get() ?? abort(404),
            $request->orderInput(),
            $request->user(),
            $request->boolean('confirm'),
            $chat,
        );

        Inertia::flash('success', $order->status === OrderStatus::Confirmed ? __('Order #:number saved and confirmed.', ['number' => $order->number]) : __('Order #:number saved.', ['number' => $order->number]));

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
                ChatConversation::query()->whereKey($order->chat_conversation_id)->update(['status' => ChatStatus::Open]);
            }

            $order->delete();
        });

        Inertia::flash('success', __('Order #:number deleted.', ['number' => $order->number]));

        return redirect()->route('orders.index');
    }

    /**
     * @param  Builder<Order>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    private function filtered(Builder $query, array $filters, string $search): Builder
    {
        $now = now();

        return $query
            ->search($search)
            ->when(($filters['period'] ?? null) !== null, fn (Builder $query) => $query->where('created_at', '>=', match ($filters['period']) {
                'today' => $now->copy()->startOfDay(),
                'week' => $now->copy()->subDays(6)->startOfDay(),
                default => $now->copy()->subDays(29)->startOfDay(),
            }))
            ->when(($filters['courier'] ?? null) !== null, fn (Builder $query) => $query->where('courier', $filters['courier']))
            ->when(($filters['payment'] ?? null) !== null, fn (Builder $query) => match ($filters['payment']) {
                // Transfers and payment links still to arrive.
                'awaiting' => $query->where('payment_type', '!=', PaymentType::Cod)->where('payment_status', PaymentStatus::Unpaid),
                'with_courier' => $query->where('payment_status', PaymentStatus::CodCollectedByCourier),
                default => $query->whereIn('payment_status', [PaymentStatus::Paid, PaymentStatus::CodReceived]),
            });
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
                ->get(['id', 'name', 'sku', 'sell_price'])
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'price' => $product->sell_price,
                    'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                        'id' => $variant->id,
                        'size' => $variant->size,
                        'color' => $variant->color,
                        'stock' => $variant->stock_qty,
                    ])->all(),
                ])->all(),
            'defaultDeliveryFee' => Money::toInput(isset($shop?->settings['delivery_fee']) ? (int) $shop->settings['delivery_fee'] : null),
            'samples' => array_map(fn (array $sample): array => [...$sample, 'label' => __($sample['label'])], SampleChats::all()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankDraft(?Customer $customer): array
    {
        $shop = $this->currentShop->get();

        return [
            'customer' => $customer !== null ? $this->customerDraft($customer) : null,
            'channel' => $customer?->source_channel->value ?? OrderChannel::Instagram->value,
            'items' => [],
            'deliveryFee' => Money::toInput(isset($shop?->settings['delivery_fee']) ? (int) $shop->settings['delivery_fee'] : null),
            'discount' => '',
            'paymentType' => PaymentType::Cod->value,
            'paid' => false,
            'courier' => Courier::Trackings->value,
            'city' => $customer->city ?? '',
            'address' => $customer->address ?? '',
            'note' => '',
        ];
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
                'unitPrice' => Money::toInput($product->sell_price),
            ];
        }

        $customer = $chat->customer;
        $draft = $this->blankDraft($customer);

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
            'city' => $extracted['city'] ?? $customer->city ?? '',
            'address' => $extracted['address'] ?? $customer->address ?? '',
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
