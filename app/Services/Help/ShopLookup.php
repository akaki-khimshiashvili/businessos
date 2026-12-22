<?php

namespace App\Services\Help;

use App\Enums\AppointmentStatus;
use App\Enums\BusinessType;
use App\Enums\ChatStatus;
use App\Enums\OrderStatus;
use App\Enums\ShopRole;
use App\Enums\StaffPermission;
use App\Models\Appointment;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopWebsite;
use App\Services\Assistant\AssistantAllowance;
use App\Services\Money\FinanceReport;
use App\Services\Orders\OrderListFilters;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the in-app assistant may look up about the signed-in person's shop. Read only, and never more than the person
 * could open on screen: a tool they have no right to is neither offered nor run. Every query goes through the shop
 * scope, so another shop's data cannot be reached whatever the assistant asks for.
 */
class ShopLookup
{
    private const MAX_ROWS = 10;

    public function __construct(
        private CurrentShop $currentShop,
        private AssistantAllowance $allowance,
        private FinanceReport $finance,
    ) {}

    /**
     * The tools this person gets, as the API takes them.
     *
     * @return list<array<string, mixed>>
     */
    public function tools(): array
    {
        $text = ['type' => 'string'];

        $tools = [
            'shop_status' => $this->tool('shop_status', 'The shop now: plan and trial, AI replies used, connected accounts, website, team, and counts of orders, chats or stock. Use it when the question is about their own account or why something is not working.'),
            'find_orders' => $this->tool('find_orders', 'Look up orders, newest first. All fields are optional.', [
                'search' => [...$text, 'description' => 'Order number like #12, buyer name or phone'],
                'status' => [...$text, 'enum' => OrderStatus::values()],
            ]),
            'find_products' => $this->tool('find_products', 'Look up products with price and stock per size or color.', [
                'search' => [...$text, 'description' => 'Product name or code; leave out for all'],
                'low_stock_only' => ['type' => 'boolean', 'description' => 'Only products that are running low or sold out'],
            ]),
            'find_customers' => $this->tool('find_customers', 'Look up buyers.', ['search' => [...$text, 'description' => 'Name, phone or Instagram name']], ['search']),
            'money_summary' => $this->tool('money_summary', 'Revenue, costs, expenses, profit and order counts for one period.', [
                'period' => [...$text, 'enum' => ['week', 'month', 'year']],
                'periods_back' => ['type' => 'integer', 'description' => '0 for the current period, 1 for the one before, and so on'],
            ], ['period']),
            'find_appointments' => $this->tool('find_appointments', 'Appointments between two days.', [
                'from' => [...$text, 'description' => 'First day, YYYY-MM-DD'],
                'to' => [...$text, 'description' => 'Last day, YYYY-MM-DD'],
            ], ['from', 'to']),
            'list_services' => $this->tool('list_services', $this->shop()->isAppointments() ? 'The business’s services with price and length, and its specialists.' : 'The clinic’s services with price and length, and its doctors.'),
        ];

        return array_values(array_filter($tools, fn (string $name): bool => $this->may($name), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Runs one tool call and answers in JSON.
     *
     * @param  array<string, mixed>  $input
     */
    public function run(string $name, array $input): string
    {
        $result = ! $this->may($name) ? ['error' => 'This person has no access to that.'] : match ($name) {
            'shop_status' => $this->status(),
            'find_orders' => $this->orders($input),
            'find_products' => $this->products($input),
            'find_customers' => $this->customers($input),
            'money_summary' => $this->money($input),
            'find_appointments' => $this->appointments($input),
            'list_services' => $this->services(),
            default => ['error' => 'Unknown tool.'],
        };

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE);
    }

    private function may(string $tool): bool
    {
        $shop = $this->shop();
        $isDoctor = $this->currentShop->role() === ShopRole::Doctor;

        return match ($tool) {
            'shop_status' => ! $isDoctor,
            'find_orders' => $shop->isShop() && $this->currentShop->allows(StaffPermission::Orders),
            'find_products' => $shop->isShop(),
            'find_customers' => $shop->isShop() && $this->currentShop->allows(StaffPermission::Customers),
            'money_summary' => $shop->isShop() && $this->currentShop->allows(StaffPermission::Money),
            'find_appointments' => $shop->hasBookings(),
            'list_services' => $shop->hasBookings() && ! $isDoctor,
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array
    {
        $shop = $this->shop();
        $status = [
            'name' => $shop->name,
            'business' => match ($shop->business_type) {
                BusinessType::Clinic => 'clinic',
                BusinessType::Appointments => 'appointments business (barbershop, salon, studio...; the team are called specialists, customers clients)',
                BusinessType::Responder => 'AI responder (answers customer chats; no orders, products or bookings)',
                BusinessType::Shop => 'online shop',
            },
            'country' => $shop->country,
            'currency' => $shop->currency()->value,
        ];

        if ($this->currentShop->allows(StaffPermission::Chats)) {
            $status['chats_waiting'] = ChatConversation::query()->where('status', ChatStatus::Open)->count();
        }

        if ($this->currentShop->allows(StaffPermission::Orders) && $shop->isShop()) {
            $status['orders_by_status'] = Order::query()->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status')->all();
        }

        if ($shop->isShop()) {
            $status['products_on_sale'] = Product::query()->where('is_active', true)->count();
            $status['products_on_sale_limit'] = $shop->productLimit();
            $status['products_low_or_sold_out'] = $this->lowStock(Product::query()->where('is_active', true))->count();
        }

        // Plan, connected accounts and the team are the owner's screens.
        if ($this->currentShop->isOwner()) {
            $usage = $this->allowance->usage($shop);
            $website = ! $shop->isShop() ? null : ShopWebsite::query()->first();

            $status += [
                'plan' => __($shop->plan()->label()),
                'free_trial' => $shop->isOnTrial() ? ['ends_on' => $shop->trialEndsAt()?->toDateString()] : ($shop->trialHasEnded() ? 'ended' : 'no'),
                'plan_expired' => $shop->hasLapsedPlan(),
                'ai_answers_buyers' => $shop->aiRepliesEnabled(),
                'ai_replies' => ['used' => $usage['used'], 'included' => $usage['allowance'], 'extra_left' => $usage['credits'], 'resets_on' => $usage['resetsOn']],
                'connected_accounts' => ChannelConnection::query()->get()->map(fn (ChannelConnection $connection): array => [
                    'type' => $connection->provider->value,
                    'name' => $connection->name,
                    'works' => $connection->isActive(),
                ])->all(),
                'team_members' => $shop->members()->count(),
                'website' => $website === null ? 'not created' : ['published' => $website->published_at !== null, 'address' => $website->url],
            ];
        }

        return $status;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function orders(array $input): array
    {
        $status = OrderStatus::tryFrom($this->string($input, 'status'));
        $query = OrderListFilters::apply(Order::query(), ['q' => $this->string($input, 'search')])
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status));

        return [
            'found' => (clone $query)->count(),
            'orders' => $query->with(['customer', 'items'])->latest('created_at')->limit(self::MAX_ROWS)->get()->map(fn (Order $order): array => [
                'number' => $order->number,
                'link' => route('orders.show', $order, false),
                'status' => $order->status->value,
                'payment' => $order->payment_status->value,
                'total' => $order->total / 100,
                'buyer' => $order->customer?->name,
                'items' => $order->items->map(fn ($item): string => trim("{$item->qty} × {$item->product_name} {$item->variant_label}"))->all(),
                'courier' => $order->courier?->value,
                'tracking' => $order->tracking_number,
                'city' => $order->city,
                'created' => $order->created_at->timezone($this->shop()->timezone())->format('Y-m-d H:i'),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function products(array $input): array
    {
        $query = Product::query()->search($this->string($input, 'search'));

        if (($input['low_stock_only'] ?? false) === true) {
            $query = $this->lowStock($query->where('is_active', true));
        }

        return [
            'found' => (clone $query)->count(),
            'products' => $query->with('variants')->latest('id')->limit(self::MAX_ROWS)->get()->map(fn (Product $product): array => [
                'name' => $product->name,
                'link' => route('products.edit', $product, false),
                'price' => $product->sell_price / 100,
                'on_sale' => $product->is_active,
                'stock' => $product->variants->map(fn ($variant): array => [
                    'variant' => trim("{$variant->size} {$variant->color}"),
                    'in_stock' => $variant->stock_qty,
                ])->all(),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function customers(array $input): array
    {
        $search = $this->string($input, 'search');

        if ($search === '') {
            return ['error' => 'Give a name, phone or Instagram name.'];
        }

        return [
            'customers' => Customer::query()->search($search)->withCount('orders')->limit(self::MAX_ROWS)->get()->map(fn (Customer $customer): array => [
                'name' => $customer->name,
                'link' => route('customers.show', $customer, false),
                'phone' => $customer->phone,
                'city' => $customer->city,
                'orders' => $customer->getAttribute('orders_count'),
                'refused_deliveries' => $customer->refused_count,
                'blacklisted' => $customer->isBlacklisted(),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function money(array $input): array
    {
        $period = in_array($input['period'] ?? null, ['week', 'month', 'year'], true) ? $input['period'] : 'month';
        $back = max(0, min(60, (int) ($input['periods_back'] ?? 0)));
        [$from, $to] = $this->finance->bounds($period, $back, CarbonImmutable::now($this->shop()->timezone()));
        $summary = $this->finance->summary($from->utc(), $to->utc());

        foreach (['revenue', 'productCost', 'returns', 'expenses', 'profit', 'grossProfit', 'averageOrder'] as $amount) {
            $summary[$amount] /= 100;
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $this->shop()->currency()->value, ...$summary];
    }

    /**
     * A doctor sees their own appointments only, as on their calendar.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function appointments(array $input): array
    {
        $timezone = $this->shop()->timezone();

        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $this->string($input, 'from'), $timezone);
            $to = CarbonImmutable::createFromFormat('!Y-m-d', $this->string($input, 'to'), $timezone);
        } catch (\InvalidArgumentException) {
            return ['error' => 'Dates must be YYYY-MM-DD.'];
        }

        $query = Appointment::query()
            ->whereBetween('starts_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()])
            ->when($this->currentShop->role() === ShopRole::Doctor, fn (Builder $query) => $query->whereIn(
                'doctor_id',
                Doctor::query()->where('user_id', auth()->id())->select('id'),
            ));

        return [
            'found' => (clone $query)->count(),
            'cancelled_among_them' => (clone $query)->where('status', AppointmentStatus::Cancelled)->count(),
            'appointments' => $query->with('doctor')->orderBy('starts_at')->limit(30)->get()->map(fn (Appointment $appointment): array => [
                'at' => $appointment->starts_at->timezone($timezone)->format('Y-m-d H:i'),
                'patient' => $appointment->patient_name,
                'phone' => $appointment->patient_phone,
                'service' => $appointment->service_name,
                'doctor' => $appointment->doctor?->name,
                'status' => $appointment->status->value,
                'link' => route('appointments.show', $appointment, false),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function services(): array
    {
        return [
            'services' => Service::query()->limit(100)->get()->map(fn (Service $service): array => [
                'name' => $service->name,
                'price' => $service->price === null ? 'on request' : $service->price / 100,
                ...($service->includedNames() !== [] ? ['includes' => $service->includedNames()] : []),
                ...($service->isOnSale() ? ['sale_price' => $service->sale_price / 100] : []),
                'minutes' => $service->duration_minutes,
                'offered' => $service->is_active,
            ])->all(),
            'doctors' => Doctor::query()->orderBy('position')->get()->map(fn (Doctor $doctor): array => [
                'name' => $doctor->name,
                'specialty' => $doctor->specialty,
                'active' => $doctor->is_active,
                'bookable_by_ai' => $doctor->accepts_bookings,
            ])->all(),
        ];
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private function lowStock(Builder $query): Builder
    {
        return $query->whereHas('variants', fn (Builder $query) => $query->where('stock_qty', '<=', (int) config('businessos.stock.low_threshold')));
    }

    /**
     * @param  array{type: string, description: string}|array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function tool(string $name, string $description, array $properties = [], array $required = []): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function string(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? mb_substr(trim($input[$key]), 0, 100) : '';
    }

    private function shop(): Shop
    {
        return $this->currentShop->get() ?? throw new \LogicException('The assistant needs a shop.');
    }
}
