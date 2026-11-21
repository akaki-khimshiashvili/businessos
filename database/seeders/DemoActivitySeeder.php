<?php

namespace Database\Seeders;

use App\Enums\Courier;
use App\Enums\ExpenseCategory;
use App\Enums\ExpenseFrequency;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Models\User;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Demo history for the demo shop, so the Money screen has something to show:
 * ~6 months of orders (growing, busier on weekends, every status), fixed costs with their past payments,
 * one-off purchases, and one bill left overdue. Does nothing when the shop already has orders.
 */
class DemoActivitySeeder extends Seeder
{
    private const DAYS = 200;

    /**
     * name, category, GEL per payment, frequency, first payment (days ago)
     *
     * @var list<array{0: string, 1: ExpenseCategory, 2: int, 3: ExpenseFrequency, 4: int}>
     */
    private const SCHEDULES = [
        ['საწყობის ქირა', ExpenseCategory::Rent, 650, ExpenseFrequency::Monthly, 199],
        ['ლუკას ხელფასი', ExpenseCategory::Salaries, 1100, ExpenseFrequency::Monthly, 180],
        ['Instagram რეკლამა', ExpenseCategory::Ads, 120, ExpenseFrequency::Weekly, 196],
        ['ბუღალტერი', ExpenseCategory::Other, 150, ExpenseFrequency::Monthly, 192],
        ['ინტერნეტი და ტელეფონი', ExpenseCategory::Utilities, 55, ExpenseFrequency::Monthly, 185],
        ['Canva Pro', ExpenseCategory::Subscriptions, 45, ExpenseFrequency::Monthly, 197],
        ['მცირე ბიზნესის გადასახადი (1%)', ExpenseCategory::Taxes, 180, ExpenseFrequency::Monthly, 188],
        ['დომენი და ჰოსტინგი', ExpenseCategory::Subscriptions, 90, ExpenseFrequency::Yearly, 130],
    ];

    /**
     * @var array<string, int>
     */
    private const CHANNEL_WEIGHTS = ['instagram' => 55, 'facebook' => 18, 'whatsapp' => 15, 'viber' => 6, 'phone' => 6];

    public function run(Shop $shop, User $owner, ?User $staff = null): void
    {
        mt_srand(2026);
        fake()->seed(2026);

        app(CurrentShop::class)->runAs($shop, function () use ($shop, $owner, $staff): void {
            if (Order::query()->exists()) {
                return;
            }

            $now = CarbonImmutable::now();

            DB::transaction(function () use ($shop, $owner, $staff, $now): void {
                $this->seedOrders($shop, [$owner->id, $staff->id ?? $owner->id], $now);
                $this->refreshCustomerTotals();
                $this->seedExpenses($owner, $now);
            });
        });
    }

    /**
     * @param  list<int>  $creators
     */
    private function seedOrders(Shop $shop, array $creators, CarbonImmutable $now): void
    {
        $variants = ProductVariant::query()
            ->with('product:id,name,sell_price,cost_price,is_active')
            ->get()
            ->filter(fn (ProductVariant $variant): bool => $variant->product->is_active)
            ->values();

        $customers = Customer::query()->get(['id', 'city', 'address', 'refused_count']);
        $risky = $customers->where('refused_count', '>=', Customer::RISKY_REFUSALS)->values();
        $regular = $customers->where('refused_count', '<', Customer::RISKY_REFUSALS)->values();
        // A third of buyers come back often: weight them by repeating them in the pool.
        $pool = $regular->concat($regular->take(15))->concat($regular->take(6))->values();

        $number = 0;

        for ($daysAgo = self::DAYS; $daysAgo >= 0; $daysAgo--) {
            $day = $now->subDays($daysAgo)->startOfDay();
            $growth = 1.1 + (self::DAYS - $daysAgo) / self::DAYS * 2.3;
            $weekend = $day->isWeekend() ? 1.4 : 1.0;
            $count = $this->poisson($growth * $weekend);

            for ($i = 0; $i < $count; $i++) {
                $createdAt = $day->setTime(mt_rand(9, 22), mt_rand(0, 59));

                if ($createdAt->gt($now)) {
                    $createdAt = $now->subMinutes(mt_rand(5, 300));
                }

                $status = $this->statusFor($daysAgo);
                $customer = $status === OrderStatus::Returned && $risky->isNotEmpty() && mt_rand(1, 100) <= 70
                    ? $risky->random()
                    : $pool->random();

                $this->createOrder(++$number, $customer, $variants, $status, $createdAt, $now, $creators[$number % count($creators)]);
            }
        }

        $shop->forceFill(['order_seq' => $number])->save();
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     */
    private function createOrder(int $number, Customer $customer, Collection $variants, OrderStatus $status, CarbonImmutable $createdAt, CarbonImmutable $now, int $creatorId): void
    {
        $lines = $variants->random(mt_rand(1, 100) <= 70 ? 1 : mt_rand(2, 3));
        $items = $lines->map(function (ProductVariant $variant): array {
            $label = collect([$variant->size, $variant->color])->filter()->implode(' / ');

            return [
                'variant_id' => $variant->id,
                'product_name' => $variant->product->name,
                'variant_label' => $label !== '' ? $label : null,
                'qty' => mt_rand(1, 100) <= 88 ? 1 : 2,
                'unit_price' => $variant->product->sell_price,
                'unit_cost' => $variant->product->cost_price,
            ];
        });

        $subtotal = (int) $items->sum(fn (array $item): int => $item['qty'] * $item['unit_price']);
        $discount = mt_rand(1, 100) <= 12 ? min($subtotal, mt_rand(1, 3) * 500) : 0;
        $isTbilisi = $customer->city === 'თბილისი' || $customer->city === null;
        $deliveryFee = $isTbilisi ? 600 : 1000;
        $paymentType = $this->weighted(['cod' => 62, 'bank_transfer' => 25, 'prepaid_link' => 10, 'cash' => 3]);
        $deliveredAt = $status === OrderStatus::Delivered ? $this->minDate($createdAt->addDays(mt_rand(1, 3))->setTime(mt_rand(11, 19), mt_rand(0, 59)), $now) : null;

        $order = Order::create([
            'number' => $number,
            'customer_id' => $customer->id,
            'channel' => OrderChannel::from($this->weighted(self::CHANNEL_WEIGHTS)),
            'status' => $status,
            'payment_type' => PaymentType::from($paymentType),
            'payment_status' => $this->paymentStatus($status, PaymentType::from($paymentType), $deliveredAt, $now),
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'discount' => $discount,
            'total' => $subtotal - $discount + $deliveryFee,
            'courier' => mt_rand(1, 100) <= 80 ? Courier::Trackings : Courier::Manual,
            'tracking_number' => in_array($status, [OrderStatus::Sent, OrderStatus::Delivered, OrderStatus::Returned], true) ? 'TG'.mt_rand(10_000_000, 99_999_999) : null,
            'delivery_address' => $customer->address,
            'city' => $customer->city,
            'created_by' => $creatorId,
            'delivered_at' => $deliveredAt,
        ]);

        $finishedAt = $deliveredAt ?? $this->minDate($createdAt->addDays(mt_rand(1, 4)), $now);
        $order->forceFill(['created_at' => $createdAt, 'updated_at' => in_array($status, OrderStatus::open(), true) ? $createdAt : $finishedAt])->saveQuietly();

        foreach ($items as $item) {
            $order->items()->create($item);
        }

        $order->events()->create(['type' => 'created', 'payload' => ['channel' => $order->channel->value], 'actor_id' => $creatorId, 'created_at' => $createdAt]);

        if ($status !== OrderStatus::New) {
            $order->events()->create(['type' => 'status_changed', 'payload' => ['to' => $status->value], 'actor_id' => $creatorId, 'created_at' => $finishedAt]);
        }
    }

    /**
     * Older orders have finished; the last few days are still moving through the pipeline.
     */
    private function statusFor(int $daysAgo): OrderStatus
    {
        if ($daysAgo <= 6) {
            return OrderStatus::from($this->weighted(match (true) {
                $daysAgo === 0 => ['new' => 70, 'confirmed' => 25, 'cancelled' => 5],
                $daysAgo <= 2 => ['new' => 10, 'confirmed' => 30, 'packed' => 30, 'sent' => 25, 'cancelled' => 5],
                default => ['sent' => 45, 'delivered' => 45, 'returned' => 5, 'cancelled' => 5],
            }));
        }

        return OrderStatus::from($this->weighted(['delivered' => 83, 'returned' => 9, 'cancelled' => 8]));
    }

    private function paymentStatus(OrderStatus $status, PaymentType $type, ?CarbonImmutable $deliveredAt, CarbonImmutable $now): PaymentStatus
    {
        if ($type === PaymentType::Cod) {
            if ($status !== OrderStatus::Delivered || $deliveredAt === null) {
                return PaymentStatus::Unpaid;
            }

            // Couriers pay shops weekly: the last ~week of cash is still with them.
            return $deliveredAt->gt($now->subDays(8)) ? PaymentStatus::CodCollectedByCourier : PaymentStatus::CodReceived;
        }

        return in_array($status, [OrderStatus::New, OrderStatus::Cancelled], true) && mt_rand(1, 2) === 1 ? PaymentStatus::Unpaid : PaymentStatus::Paid;
    }

    private function refreshCustomerTotals(): void
    {
        $totals = Order::query()
            ->selectRaw("customer_id, coalesce(sum(case when status = 'delivered' then total else 0 end), 0) as spent, sum(case when status = 'returned' then 1 else 0 end) as refused")
            ->whereNotNull('customer_id')
            ->groupBy('customer_id')
            ->toBase()
            ->get()
            ->keyBy('customer_id');

        Customer::query()->get()->each(function (Customer $customer) use ($totals): void {
            $row = $totals->get($customer->id);
            $customer->forceFill([
                'total_spent' => (int) ($row->spent ?? 0),
                'refused_count' => (int) ($row->refused ?? 0),
            ])->saveQuietly();
        });
    }

    private function seedExpenses(User $owner, CarbonImmutable $now): void
    {
        $today = $now->startOfDay();

        foreach (self::SCHEDULES as $index => [$name, $category, $gel, $frequency, $daysAgo]) {
            $schedule = RecurringExpense::create([
                'name' => $name,
                'category' => $category,
                'amount' => $gel * 100,
                'frequency' => $frequency,
                'starts_on' => $today->subDays($daysAgo)->toDateString(),
                'next_due_on' => $today->toDateString(),
                'is_active' => true,
            ]);

            // Every payment before today was made; amounts wobble a little like real bills do.
            for ($date = $schedule->starts_on; $date->lt($today); $date = $schedule->dateAfter($date)) {
                $schedule->payments()->create([
                    'date' => $date->toDateString(),
                    'category' => $category,
                    'amount' => in_array($category, [ExpenseCategory::Taxes, ExpenseCategory::Utilities], true) ? (int) round($gel * 100 * mt_rand(85, 120) / 100) : $gel * 100,
                    'note' => $name,
                    'created_by' => $owner->id,
                ]);
            }

            $schedule->forceFill(['next_due_on' => $schedule->firstDueOnOrAfter($today)])->save();

            // Leave the internet bill unpaid for a couple of days, to show what "overdue" looks like.
            if ($index === 4) {
                $last = $schedule->payments()->latest('date')->first();
                $last?->delete();
                $schedule->forceFill(['next_due_on' => $last?->date->toDateString() ?? $today->subDays(2)->toDateString()])->save();
            }
        }

        $oneOffs = [
            [ExpenseCategory::Packaging, 'ყუთები და პაკეტები', 14, [80, 220]],
            [ExpenseCategory::Delivery, 'კურიერის დამატებითი გადასახადი', 40, [15, 60]],
            [ExpenseCategory::Ads, 'ინფლუენსერთან თანამშრომლობა', 60, [200, 350]],
            [ExpenseCategory::Other, 'ფოტოსესია ახალი კოლექციისთვის', 75, [250, 400]],
        ];

        foreach ($oneOffs as [$category, $note, $everyDays, [$min, $max]]) {
            for ($daysAgo = self::DAYS - mt_rand(0, $everyDays); $daysAgo > 0; $daysAgo -= $everyDays + mt_rand(-3, 5)) {
                Expense::create([
                    'date' => $today->subDays($daysAgo)->toDateString(),
                    'category' => $category,
                    'amount' => mt_rand($min, $max) * 100,
                    'note' => $note,
                    'created_by' => $owner->id,
                ]);
            }
        }
    }

    /**
     * @param  array<string, int>  $weights
     */
    private function weighted(array $weights): string
    {
        $roll = mt_rand(1, array_sum($weights));

        foreach ($weights as $value => $weight) {
            $roll -= $weight;

            if ($roll <= 0) {
                return (string) $value;
            }
        }

        return (string) array_key_first($weights);
    }

    private function poisson(float $mean): int
    {
        $limit = exp(-$mean);
        $count = 0;
        $product = mt_rand() / mt_getrandmax();

        while ($product > $limit) {
            $count++;
            $product *= mt_rand() / mt_getrandmax();
        }

        return $count;
    }

    private function minDate(CarbonImmutable $a, CarbonImmutable $b): CarbonImmutable
    {
        return $a->lt($b) ? $a : $b;
    }
}
