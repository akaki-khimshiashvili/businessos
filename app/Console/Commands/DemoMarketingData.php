<?php

namespace App\Console\Commands;

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\Courier;
use App\Enums\CustomerStage;
use App\Enums\ExpenseCategory;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\PromotionType;
use App\Enums\ShopRole;
use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Shop;
use App\Models\ShopifyStore;
use App\Services\Ads\AdSync;
use App\Services\Ads\DemoAds;
use App\Services\Orders\OrderService;
use App\Services\Posts\PostStats;
use App\Services\Shopify\ShopifySync;
use App\Support\Money;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fills a shop with 60 days of believable marketing history, so the marketing advisor has something to analyse:
 * orders from different channels at different times, chats (many from ads), sales that did and did not lift sales,
 * posts with demo numbers and ad spend.
 *
 * Everything is made directly (never through the order or stock services) and nothing touches product stock, which may
 * be synced with a live Shopify store; pushing to Shopify is switched off while it runs.
 *
 * Marking, so --fresh removes only what this command made: orders have source_message_id "demo-marketing:N", chats
 * external_thread_id "demo-marketing:N", customers notes "[demo-marketing]", the demo Instagram account external_id
 * "demo-marketing-ig-{shop}", its posts' targets external_id "demo-marketing:N", promotions and expenses a note ending
 * in "[demo-marketing]".
 */
#[Signature('demo:marketing {shop : The shop id} {--fresh : Remove the demo marketing data made before first}')]
#[Description('Fill a shop with 60 days of demo marketing history (orders, chats, sales, posts, ads) for the advisor')]
class DemoMarketingData extends Command
{
    private const MARKER = '[demo-marketing]';

    private const DAYS = 60;

    private const BASE_ORDERS = 118;

    private const CHATS = 110;

    private const CITIES = ['თბილისი' => 60, 'ბათუმი' => 15, 'ქუთაისი' => 10, 'რუსთავი' => 8, 'ზუგდიდი' => 7];

    private const INTENTS = ['price' => 30, 'size' => 20, 'delivery' => 20, 'order' => 15, 'stock' => 10, 'info' => 5];

    private const FIRST_NAMES = ['ნინო', 'მარიამ', 'ანა', 'თამარ', 'ელენე', 'ნათია', 'სალომე', 'ქეთევან', 'გიორგი', 'ლევან', 'დავით', 'ნიკა', 'ლუკა', 'თეონა', 'ეკა', 'მაკა', 'ირაკლი', 'სანდრო'];

    private const LAST_NAMES = ['ბერიძე', 'კაპანაძე', 'გელაშვილი', 'მაისურაძე', 'ლომიძე', 'ჯავახიშვილი', 'ხარაიშვილი', 'წიკლაური', 'ქავთარაძე', 'მამულაშვილი', 'ცერცვაძე', 'ნოზაძე'];

    private const STREETS = ['ჭავჭავაძის გამზ.', 'რუსთაველის გამზ.', 'პეკინის ქ.', 'წერეთლის გამზ.', 'ვაჟა-ფშაველას გამზ.', 'გორგასლის ქ.', 'აღმაშენებლის გამზ.', 'ყაზბეგის გამზ.'];

    /**
     * What buyers write first, by topic, and what the shop answers.
     *
     * @var array<string, array{0: list<string>, 1: string}>
     */
    private const TALK = [
        'price' => [['გამარჯობა, რა ღირს ეს?', 'რა ფასია? გაქვთ ფასდაკლება?', 'ფასი მითხარით, გთხოვთ'], 'გამარჯობა! ფასი პოსტშია მითითებული, მოგვწერეთ თუ რამე გაინტერესებთ.'],
        'size' => [['რა ზომები გაქვთ?', 'L ზომა თუ გაქვთ?', 'ზომების ცხრილი თუ არის?'], 'გამარჯობა! ზომებს ახლავე გადაგიმოწმებთ და მოგწერთ.'],
        'delivery' => [['მიტანა თუ არის რეგიონში?', 'რამდენ დღეში მოაქვთ?', 'მიტანა რა ღირს?'], 'თბილისში 1–2 დღეში, რეგიონებში 2–4 დღეში, თანხას კურიერთან იხდით.'],
        'order' => [['მინდა შევუკვეთო', 'შემიძლია შეკვეთა დავტოვო?', 'ამას ვიღებ, როგორ ვიყიდო?'], 'მადლობა! მომწერეთ სახელი, ტელეფონი და მისამართი და გავაფორმებთ.'],
        'stock' => [['გაქვთ მარაგში?', 'კიდევ არის ეს ფერი?', 'როდის გექნებათ?'], 'გამარჯობა! ახლავე გადავამოწმებთ და გაცნობებთ.'],
        'info' => [['გამარჯობა, სად იყიდება?', 'მუშაობთ დღეს?', 'მისამართი სად გაქვთ?'], 'გამარჯობა! ონლაინ ვმუშაობთ, შეკვეთა ჩატშიც შეგიძლიათ.'],
    ];

    private CarbonImmutable $freeDeliveryFrom;

    /** @var array<string, array{from: CarbonImmutable, to: CarbonImmutable}> */
    private array $windows = [];

    /** @var list<Product> */
    private array $popular = [];

    /** @var list<int> */
    private array $popularWeights = [];

    /** @var list<Product> */
    private array $blackFridayProducts = [];

    public function handle(OrderService $orders, AdSync $adSync, PostStats $postStats): int
    {
        $shop = Shop::query()->find((int) $this->argument('shop'));

        if ($shop === null) {
            $this->components->error('There is no shop with that id.');

            return self::FAILURE;
        }

        return app(CurrentShop::class)->runAs($shop, fn (): int => ShopifySync::receiving(function () use ($shop, $orders, $adSync, $postStats): int {
            if ($this->option('fresh')) {
                $this->removeDemoData($shop);
            } elseif (Order::query()->where('source_message_id', 'like', 'demo-marketing:%')->exists()) {
                $this->components->error('This shop already has demo marketing data. Run again with --fresh to replace it.');

                return self::FAILURE;
            }

            $products = Product::query()
                ->where('is_active', true)
                ->whereHas('variants')
                ->with('variants')
                ->orderByRaw('image_path is null')
                ->orderBy('id')
                ->limit(14)
                ->get();

            if ($products->count() < 6) {
                $this->components->error('The shop needs at least 6 active products with sizes or colors to make demo history from.');

                return self::FAILURE;
            }

            $now = CarbonImmutable::now();
            $created = DB::transaction(fn (): array => $this->generate($shop, $products, $now, $orders, $adSync, $postStats));

            $this->components->info('Demo marketing data made for '.$shop->name.':');
            $this->table(['What', 'How many'], collect($created)->map(fn (int $count, string $what): array => [$what, $count])->values()->all());

            return self::SUCCESS;
        }));
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<string, int>
     */
    private function generate(Shop $shop, Collection $products, CarbonImmutable $now, OrderService $orders, AdSync $adSync, PostStats $postStats): array
    {
        $ads = $this->ensureAds($shop, $adSync);

        $reserved = $products->slice(-2)->values();
        $active = $products->slice(0, $products->count() - 2)->values();
        $shopify = ShopifyStore::query()->exists();
        $connection = $this->demoConnection($shop);
        $posts = $this->planPosts($active, $reserved, $now, $connection, $postStats);
        // The ads and the post numbers re-seed the random numbers: start again from a fixed seed, the same for every shop,
        // so the story the demo tells (and its tests) never depends on the shop's id.
        mt_srand(crc32('demo-marketing'));
        $promotions = $this->promotionWindows($now);
        $this->windows = ['blackFriday' => $promotions['blackFriday'], 'winter' => $promotions['winter']];
        $this->freeDeliveryFrom = $promotions['freeDeliveryFrom'];
        $this->blackFridayProducts = [$active[3 % $active->count()], $active[4 % $active->count()], $active[5 % $active->count()]];
        $this->popular = $active->all();
        $this->popularWeights = $active->keys()->map(fn (int $index): int => (int) round(100 / ($index + 1) ** 0.8))->all();
        $specs = $this->orderSpecs($active, $posts, $promotions, $now);

        $customers = collect();
        $orderCount = 0;
        $linkedChats = 0;
        $chatCount = 0;
        $number = 0;

        foreach ($specs as $spec) {
            $customer = $this->customerFor($customers, $spec['at']);
            $channel = $this->orderChannel($shopify);
            $status = $this->statusFor((int) abs($spec['at']->diffInDays($now)));
            $chat = null;

            if (in_array($channel, ['instagram', 'facebook', 'whatsapp'], true) && mt_rand(1, 100) <= 42) {
                $chat = $this->makeChat($shop, $channel, $spec['at']->subMinutes(mt_rand(20, 300)), $customer, $ads, $number, true);
                $linkedChats++;
                $chatCount++;
            }

            $this->makeOrder($shop, $orders, ++$number, $customer, $channel, $status, $spec, $now, $chat);
            $orderCount++;
        }

        while ($chatCount < self::CHATS) {
            $this->makeChat($shop, $this->weighted(['instagram' => 55, 'facebook' => 20, 'whatsapp' => 25]), $this->randomMoment($now), null, $ads, $chatCount + 1000, false);
            $chatCount++;
        }

        $this->refreshCustomers($customers);
        $this->makePromotions($shop, $active, $promotions, $now);
        $this->makeExpenses($now);
        $this->makePosts($shop, $posts, $connection, $now);

        return [
            'Orders' => $orderCount,
            'Chats' => $chatCount,
            'Chats linked to an order' => $linkedChats,
            'Customers' => $customers->count(),
            'Promotions' => 3,
            'Posts' => count($posts),
            'Ad expenses' => 3,
        ];
    }

    /**
     * The shop's ads: demo ads when it has no ad account yet (the same as "Try with demo ads" on the Ads page, without
     * asking for new advice). Returns the external ids of the ads that bring messages, with when each started.
     *
     * @return list<array{id: string, since: CarbonImmutable}>
     */
    private function ensureAds(Shop $shop, AdSync $adSync): array
    {
        $account = AdAccount::query()->first();

        if ($account === null) {
            $account = AdAccount::query()->create([
                'shop_id' => $shop->id,
                'connected_by' => $shop->recipients(ShopRole::Owner)->first()?->id,
                'external_id' => 'demo',
                'name' => __('Demo ads'),
                'currency' => $shop->currency()->value,
                'status' => AdAccount::STATUS_ACTIVE,
                'is_demo' => true,
            ]);
            $adSync->sync($account);
        }

        return Ad::query()->where('ad_account_id', $account->id)->get()
            ->map(fn (Ad $ad): array => ['id' => $ad->external_id, 'since' => CarbonImmutable::instance($ad->started_at ?? now()->subDays(90))])
            ->values()
            ->all();
    }

    private function demoConnection(Shop $shop): ChannelConnection
    {
        return ChannelConnection::query()->firstOrCreate(
            ['provider' => ChannelProvider::Instagram->value, 'external_id' => 'demo-marketing-ig-'.$shop->id],
            ['shop_id' => $shop->id, 'name' => $shop->name, 'username' => 'demo.shop', 'status' => ChannelConnection::STATUS_ACTIVE, 'is_demo' => true],
        );
    }

    /**
     * The twelve posts: which product, format and moment, and the id that makes the demo numbers strong or modest.
     *
     * @param  Collection<int, Product>  $active
     * @param  Collection<int, Product>  $reserved  Products that never get orders
     * @return list<array{at: CarbonImmutable, format: string, product: Product, externalId: string, strong: bool}>
     */
    private function planPosts(Collection $active, Collection $reserved, CarbonImmutable $now, ChannelConnection $connection, PostStats $postStats): array
    {
        $rank = fn (int $index): Product => $active[$index % $active->count()];
        // days ago, hour, minute, format, product, kind (strong reel / likes but no orders / ordinary)
        $plan = [
            [33, 20, 15, 'reel', $rank(2), 'strong'], [31, 11, 0, 'photo', $reserved[0], 'pretty'], [28, 19, 30, 'carousel', $rank(3), 'plain'],
            [26, 13, 0, 'reel', $rank(0), 'plain'], [24, 21, 0, 'photo', $reserved[1], 'pretty'], [20, 21, 30, 'reel', $rank(6), 'strong'],
            [17, 18, 45, 'carousel', $rank(4), 'plain'], [14, 10, 30, 'photo', $rank(3), 'plain'], [12, 20, 45, 'reel', $rank(7), 'strong'],
            [9, 19, 0, 'carousel', $rank(5), 'plain'], [6, 22, 0, 'reel', $rank(1), 'plain'], [3, 12, 15, 'photo', $rank(2), 'plain'],
        ];
        $posts = [];

        foreach ($plan as $index => [$daysAgo, $hour, $minute, $format, $product, $kind]) {
            $externalId = 'demo-marketing:'.($index + 1);

            // The demo numbers come from the id: look for one that fits the story (a reel that reached many people,
            // a photo with many likes).
            for ($salt = 0; $kind !== 'plain' && $salt < 300; $salt++) {
                $stats = $postStats->for($connection, $externalId.($salt > 0 ? ':'.$salt : ''))['stats'];

                if ($kind === 'strong' ? ($stats['reach'] ?? 0) >= 2800 : ($stats['likes'] ?? 0) >= 170) {
                    $externalId .= $salt > 0 ? ':'.$salt : '';
                    break;
                }
            }

            $posts[] = [
                'at' => $now->subDays($daysAgo)->setTime($hour, $minute),
                'format' => $format,
                'product' => $product,
                'externalId' => $externalId,
                'strong' => $kind === 'strong',
            ];
        }

        return $posts;
    }

    /**
     * Black Friday (27 Nov–1 Dec of this year, last year's when it has not come yet), a winter sale of ten days that
     * ended about 20 days ago, and free delivery from 100 lari, running now.
     *
     * @return array{blackFriday: array{from: CarbonImmutable, to: CarbonImmutable}, winter: array{from: CarbonImmutable, to: CarbonImmutable}, freeDeliveryFrom: CarbonImmutable}
     */
    private function promotionWindows(CarbonImmutable $now): array
    {
        $from = CarbonImmutable::create($now->year, 11, 27)->startOfDay();

        if ($from->gt($now)) {
            $from = $from->subYear();
        }

        return [
            'blackFriday' => ['from' => $from, 'to' => $from->addDays(4)->endOfDay()],
            'winter' => ['from' => $now->subDays(29)->startOfDay(), 'to' => $now->subDays(20)->endOfDay()],
            'freeDeliveryFrom' => $now->subDays(14)->startOfDay(),
        ];
    }

    /**
     * When each order happens and which product it is about (null: any, by popularity). Mostly spread over the 60 days
     * (more in the last 20, on Sundays and Mondays, in the evening); plus the orders the Black Friday sale and the
     * strong reels brought.
     *
     * @param  Collection<int, Product>  $active
     * @param  list<array{at: CarbonImmutable, format: string, product: Product, externalId: string, strong: bool}>  $posts
     * @param  array<string, mixed>  $promotions
     * @return list<array{at: CarbonImmutable, product: Product|null}>
     */
    private function orderSpecs(Collection $active, array $posts, array $promotions, CarbonImmutable $now): array
    {
        $specs = [];

        for ($i = 0; $i < self::BASE_ORDERS; $i++) {
            $specs[] = ['at' => $this->randomMoment($now), 'product' => null];
        }

        $blackFriday = $promotions['blackFriday'];

        if ($blackFriday['to']->lt($now) && $blackFriday['from']->gte($now->subDays(self::DAYS - 1))) {
            for ($i = 0; $i < 14; $i++) {
                $at = $blackFriday['from']->addDays(mt_rand(0, 4))->setTime($this->hour(), mt_rand(0, 59));
                $specs[] = ['at' => $at->gt($now) ? $now->subHour() : $at, 'product' => $this->blackFridayProducts[$i % 3]];
            }
        }

        foreach ($posts as $post) {
            if (! $post['strong']) {
                continue;
            }

            for ($i = 0; $i < 4; $i++) {
                $at = $post['at']->addMinutes(mt_rand(120, 5 * 24 * 60));
                $specs[] = ['at' => $at->gt($now) ? $now->subHours(2) : $at, 'product' => $post['product']];
            }
        }

        usort($specs, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $specs;
    }

    /**
     * A moment in the last 60 days: busier lately (the last 20 days), on Sundays and Mondays, and in the evening.
     */
    private function randomMoment(CarbonImmutable $now): CarbonImmutable
    {
        while (true) {
            $daysAgo = mt_rand(0, self::DAYS - 1);
            $day = $now->subDays($daysAgo);
            $weight = ($daysAgo < 20 ? 1.35 : 1.0) * (in_array($day->dayOfWeek, [0, 1], true) ? 1.5 : 1.0);

            if (mt_rand(0, 1000) / 1000 * 2.025 > $weight) {
                continue;
            }

            $at = $day->setTime($this->hour(), mt_rand(0, 59));

            if ($at->lt($now->subMinutes(10))) {
                return $at;
            }
        }
    }

    private function hour(): int
    {
        return (int) $this->weighted(['9' => 2, '10' => 2, '11' => 2, '12' => 3, '13' => 3, '14' => 2, '15' => 2, '16' => 2, '17' => 3, '18' => 3, '19' => 4, '20' => 9, '21' => 10, '22' => 8, '23' => 3]);
    }

    private function orderChannel(bool $hasShopify): string
    {
        $channel = $this->weighted(['instagram' => 45, 'facebook' => 15, 'whatsapp' => 15, 'shopify' => 10, 'phone' => 10, 'other' => 5]);

        return $channel === 'shopify' && ! $hasShopify ? 'instagram' : $channel;
    }

    /**
     * Mostly delivered; a few returned and cancelled; the last days still moving.
     */
    private function statusFor(int $daysAgo): OrderStatus
    {
        if ($daysAgo <= 6) {
            return OrderStatus::from($this->weighted(match (true) {
                $daysAgo === 0 => ['new' => 70, 'confirmed' => 25, 'cancelled' => 5],
                $daysAgo <= 2 => ['new' => 10, 'confirmed' => 30, 'packed' => 30, 'sent' => 25, 'cancelled' => 5],
                default => ['sent' => 45, 'delivered' => 50, 'cancelled' => 5],
            }));
        }

        return OrderStatus::from($this->weighted(['delivered' => 89, 'returned' => 6, 'cancelled' => 5]));
    }

    /**
     * About a quarter of the orders come from a buyer who ordered before; the rest from a new buyer.
     *
     * @param  Collection<int, Customer>  $customers
     */
    private function customerFor(Collection $customers, CarbonImmutable $at): Customer
    {
        if ($customers->isNotEmpty() && mt_rand(1, 100) <= 25) {
            return $customers->random();
        }

        $city = $this->weighted(self::CITIES);
        $phone = '+995599'.str_pad((string) (100000 + $customers->count() * 7 + mt_rand(0, 6)), 6, '0', STR_PAD_LEFT);
        $customer = new Customer([
            'name' => self::FIRST_NAMES[array_rand(self::FIRST_NAMES)].' '.self::LAST_NAMES[array_rand(self::LAST_NAMES)],
            'stage' => CustomerStage::Customer,
            'phone' => $phone,
            'city' => $city,
            'address' => self::STREETS[array_rand(self::STREETS)].' '.mt_rand(1, 120),
            'notes' => self::MARKER,
        ]);
        $customer->forceFill(['created_at' => $at->subHour(), 'updated_at' => $at->subHour()])->save();
        $customers->push($customer);

        return $customer;
    }

    /**
     * @param  list<array{id: string, since: CarbonImmutable}>  $ads
     */
    private function makeChat(Shop $shop, string $channel, CarbonImmutable $at, ?Customer $customer, array $ads, int $seed, bool $linked): ChatConversation
    {
        $intent = $this->weighted(self::INTENTS);
        [$questions, $answer] = self::TALK[$intent];
        $name = $customer->name ?? self::FIRST_NAMES[array_rand(self::FIRST_NAMES)].' '.self::LAST_NAMES[array_rand(self::LAST_NAMES)];
        $question = $questions[array_rand($questions)];
        $eligible = array_values(array_filter($ads, fn (array $ad): bool => $ad['since']->lte($at)));
        $fromAd = $eligible !== [] && mt_rand(1, 100) <= 55 ? $eligible[array_rand($eligible)]['id'] : null;
        $old = $at->lt(CarbonImmutable::now()->subDays(2));

        return ChatConversation::withoutEvents(function () use ($shop, $channel, $at, $customer, $intent, $name, $question, $answer, $fromAd, $old, $seed, $linked): ChatConversation {
            $chat = new ChatConversation([
                'shop_id' => $shop->id,
                'customer_id' => $customer?->id,
                'external_thread_id' => 'demo-marketing:'.($linked ? 'o' : 'c').$seed.':'.mt_rand(1000, 9999),
                'channel' => OrderChannel::from($channel),
                'status' => $old ? ChatStatus::Done : ChatStatus::Open,
                'handler' => ChatConversation::HANDLER_PERSON,
                'intent' => ChatIntent::from($intent),
                'tags' => [],
                'confidence' => 85,
                'analyzer' => 'simulated',
                'buyer_name' => $name,
                'language' => 'ka',
                'transcript' => "{$name}: {$question}\n{$shop->name}: {$answer}",
                'messages' => [
                    ['author' => $name, 'fromShop' => false, 'text' => $question, 'time' => null, 'at' => $at->toIso8601String()],
                    ['author' => $shop->name, 'fromShop' => true, 'text' => $answer, 'time' => null, 'at' => $at->addMinutes(mt_rand(2, 40))->toIso8601String()],
                ],
                'extracted' => ['phone' => null, 'city' => null, 'address' => null, 'items' => []],
                'last_message_at' => $at->addMinutes(30),
                'last_buyer_message_at' => $at,
                'request_started_at' => $at,
            ]);
            $chat->forceFill([
                'ad_external_id' => $fromAd,
                'ad_started_at' => $fromAd !== null ? $at : null,
                'created_at' => $at,
                'updated_at' => $at->addMinutes(30),
            ])->save();

            return $chat;
        });
    }

    /**
     * @param  array{at: CarbonImmutable, product: Product|null}  $spec
     */
    private function makeOrder(Shop $shop, OrderService $orders, int $number, Customer $customer, string $channel, OrderStatus $status, array $spec, CarbonImmutable $now, ?ChatConversation $chat): void
    {
        $createdAt = $spec['at'];
        $lines = collect([[$spec['product'] ?? $this->popularProduct(), mt_rand(1, 100) <= 88 ? 1 : 2]]);

        if ($spec['product'] === null && mt_rand(1, 100) <= 22) {
            $lines->push([$this->popularProduct(), 1]);
        }

        $items = $lines->map(function (array $line) use ($createdAt): array {
            [$product, $qty] = $line;
            $discount = $this->discountAt($createdAt, $product);
            /** @var ProductVariant $variant */
            $variant = $product->variants->random();
            $label = collect([$variant->size, $variant->color])->filter()->implode(' / ');

            return [
                'variant_id' => $variant->id,
                'product_name' => $product->name,
                'variant_label' => $label !== '' ? $label : null,
                'qty' => $qty,
                'unit_price' => (int) round($product->sell_price * (100 - $discount) / 100),
                'unit_cost' => $product->cost_price,
            ];
        });

        $subtotal = (int) $items->sum(fn (array $item): int => $item['qty'] * $item['unit_price']);
        $freeDelivery = $createdAt->gte($this->freeDeliveryFrom) && $subtotal >= 10000;
        $deliveryFee = $freeDelivery ? 0 : ($customer->city === 'თბილისი' ? 600 : 1000);
        $paymentType = PaymentType::from($this->weighted(['cod' => 70, 'bank_transfer' => 20, 'prepaid_link' => 8, 'cash' => 2]));
        $deliveredAt = $status === OrderStatus::Delivered ? min($createdAt->addDays(mt_rand(1, 3))->setTime(mt_rand(11, 19), mt_rand(0, 59)), $now) : null;

        $order = Order::query()->create([
            'shop_id' => $shop->id,
            'number' => $orders->nextNumber($shop),
            'customer_id' => $customer->id,
            'channel' => OrderChannel::from($channel),
            'status' => $status,
            'payment_type' => $paymentType,
            'payment_status' => $this->paymentStatus($status, $paymentType),
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'discount' => 0,
            'total' => $subtotal + $deliveryFee,
            'courier' => Courier::Trackings,
            'tracking_number' => in_array($status, [OrderStatus::Sent, OrderStatus::Delivered, OrderStatus::Returned], true) ? 'TG'.mt_rand(10_000_000, 99_999_999) : null,
            'delivery_address' => $customer->address,
            'city' => $customer->city,
            'source_message_id' => 'demo-marketing:'.$number,
            'chat_conversation_id' => $chat?->id,
            'delivered_at' => $deliveredAt,
        ]);

        $finishedAt = $deliveredAt ?? min($createdAt->addDays(mt_rand(1, 4)), $now);
        $order->forceFill(['created_at' => $createdAt, 'updated_at' => in_array($status, OrderStatus::open(), true) ? $createdAt : $finishedAt])->saveQuietly();

        foreach ($items as $item) {
            $order->items()->create([...$item, 'shop_id' => $shop->id]);
        }

        $order->events()->create(['type' => 'created', 'payload' => ['channel' => $channel], 'actor_id' => null, 'created_at' => $createdAt]);

        if ($status !== OrderStatus::New) {
            $order->events()->create(['type' => 'status_changed', 'payload' => ['to' => $status->value], 'actor_id' => null, 'created_at' => $finishedAt]);
        }
    }

    /**
     * Percent off the price of a product bought at this moment, from the sales running then.
     */
    private function discountAt(CarbonImmutable $at, Product $product): int
    {
        $blackFriday = $this->windows['blackFriday'];
        $winter = $this->windows['winter'];

        return match (true) {
            $at->between($blackFriday['from'], $blackFriday['to']) && collect($this->blackFridayProducts)->contains('id', $product->id) => 20,
            $at->between($winter['from'], $winter['to']) => 15,
            default => 0,
        };
    }

    private function popularProduct(): Product
    {
        return $this->popular[(int) $this->weightedIndex($this->popularWeights)];
    }

    private function paymentStatus(OrderStatus $status, PaymentType $type): PaymentStatus
    {
        if ($type === PaymentType::Cod) {
            return $status === OrderStatus::Delivered ? PaymentStatus::CodReceived : PaymentStatus::Unpaid;
        }

        return in_array($status, [OrderStatus::New, OrderStatus::Cancelled], true) ? PaymentStatus::Unpaid : PaymentStatus::Paid;
    }

    /**
     * Totals and refusals of the demo buyers, from their orders.
     *
     * @param  Collection<int, Customer>  $customers
     */
    private function refreshCustomers(Collection $customers): void
    {
        $totals = Order::query()
            ->whereIn('customer_id', $customers->pluck('id')->all())
            ->selectRaw("customer_id, coalesce(sum(case when status = 'delivered' then total else 0 end), 0) as spent, sum(case when status = 'returned' then 1 else 0 end) as refused")
            ->groupBy('customer_id')
            ->toBase()
            ->get()
            ->keyBy('customer_id');

        foreach ($customers as $customer) {
            $row = $totals->get($customer->id);
            $customer->forceFill(['total_spent' => (int) ($row->spent ?? 0), 'refused_count' => (int) ($row->refused ?? 0)])->saveQuietly();
        }
    }

    /**
     * @param  Collection<int, Product>  $active
     * @param  array<string, mixed>  $windows
     */
    private function makePromotions(Shop $shop, Collection $active, array $windows, CarbonImmutable $now): void
    {
        $blackFriday = Promotion::query()->create([
            'shop_id' => $shop->id,
            'name' => 'შავი პარასკევი',
            'type' => PromotionType::Percent,
            'settings' => ['percent' => 20],
            'all_products' => false,
            'starts_on' => $windows['blackFriday']['from']->toDateString(),
            'ends_on' => $windows['blackFriday']['to']->toDateString(),
            'is_active' => true,
            'note' => self::MARKER,
        ]);
        $blackFriday->products()->sync(collect($this->blackFridayProducts)->pluck('id')->all());

        Promotion::query()->create([
            'shop_id' => $shop->id,
            'name' => 'ზამთრის ფასდაკლება',
            'type' => PromotionType::Percent,
            'settings' => ['percent' => 15],
            'all_products' => true,
            'starts_on' => $windows['winter']['from']->toDateString(),
            'ends_on' => $windows['winter']['to']->toDateString(),
            'is_active' => true,
            'note' => self::MARKER,
        ]);

        Promotion::query()->create([
            'shop_id' => $shop->id,
            'name' => $shop->isGeorgian() ? 'უფასო მიწოდება 100'.$shop->currency()->symbol().'-დან' : 'Free delivery from '.Money::format(10000, 'en', $shop->currency()),
            'type' => PromotionType::FreeDelivery,
            'settings' => ['min_total' => 10000],
            'all_products' => true,
            'starts_on' => $windows['freeDeliveryFrom']->toDateString(),
            'ends_on' => null,
            'is_active' => true,
            'note' => self::MARKER,
        ]);
    }

    private function makeExpenses(CarbonImmutable $now): void
    {
        foreach ([['Instagram boost', 12000, 22], ['Facebook boost', 8000, 11], ['ინფლუენსერთან თანამშრომლობა', 15000, 27]] as [$note, $amount, $daysAgo]) {
            Expense::query()->create([
                'date' => $now->subDays($daysAgo)->toDateString(),
                'category' => ExpenseCategory::Ads,
                'amount' => $amount,
                'note' => $note.' '.self::MARKER,
            ]);
        }
    }

    /**
     * @param  list<array{at: CarbonImmutable, format: string, product: Product, externalId: string, strong: bool}>  $posts
     */
    private function makePosts(Shop $shop, array $posts, ChannelConnection $connection, CarbonImmutable $now): void
    {
        $captions = [
            'reel' => 'ნახეთ როგორ გამოიყურება ცოცხლად ✨ შესაკვეთად მოგვწერეთ პირადში!',
            'carousel' => 'ახალი მოსვლები 🖤 გადაფურცლეთ და აირჩიეთ საყვარელი. ფასი და ზომები — კომენტარებში.',
            'photo' => 'დღის რჩეული 💫 მიტანა მთელ საქართველოში. მოგვწერეთ პირადში!',
        ];

        foreach ($posts as $index => $plan) {
            $product = $plan['product'];
            $path = $product->image_path ?? 'posts/demo-marketing/'.($index + 1).'.jpg';
            $media = match ($plan['format']) {
                'reel' => [['path' => $path, 'width' => 1080, 'height' => 1920, 'type' => 'video']],
                'carousel' => array_fill(0, 3, ['path' => $path, 'width' => 1080, 'height' => 1350]),
                default => [['path' => $path, 'width' => 1080, 'height' => 1350]],
            };

            $post = new Post([
                'shop_id' => $shop->id,
                'product_id' => $product->id,
                'caption' => $product->name."\n".$captions[$plan['format']],
                'media' => $media,
                'status' => Post::PUBLISHED,
                'published_at' => $plan['at'],
            ]);
            $post->forceFill(['created_at' => $plan['at'], 'updated_at' => $plan['at']])->save();

            PostTarget::query()->create([
                'post_id' => $post->id,
                'channel_connection_id' => $connection->id,
                'provider' => ChannelProvider::Instagram,
                'account_name' => '@demo.shop',
                'status' => PostTarget::PUBLISHED,
                'external_id' => $plan['externalId'],
                'permalink' => 'https://www.instagram.com/p/'.$plan['externalId'].'/',
                'published_at' => $plan['at'],
            ]);
        }
    }

    /**
     * Takes away what this command made earlier (see the class description for how it is marked), and the demo ad
     * account when the shop's ad account is a demo one.
     */
    private function removeDemoData(Shop $shop): void
    {
        DB::transaction(function () use ($shop): void {
            Order::query()->where('source_message_id', 'like', 'demo-marketing:%')->delete();
            ChatConversation::query()->where('external_thread_id', 'like', 'demo-marketing:%')->delete();
            Customer::query()->where('notes', self::MARKER)->doesntHave('orders')->delete();

            $postIds = PostTarget::query()->where('external_id', 'like', 'demo-marketing:%')->pluck('post_id');
            PostTarget::query()->whereIn('post_id', $postIds)->delete();
            // A mass delete: the model's own delete would also remove the product photos the demo posts point at.
            Post::query()->whereIn('id', $postIds)->delete();
            ChannelConnection::query()->where('external_id', 'demo-marketing-ig-'.$shop->id)->delete();

            Promotion::query()->where('note', self::MARKER)->delete();
            Expense::query()->where('note', 'like', '% '.self::MARKER)->delete();

            $account = AdAccount::query()->first();

            if ($account !== null && $account->is_demo) {
                app(DemoAds::class)->forget($account);
                $account->delete();
            }
        });
    }

    /**
     * @param  array<string|int, int>  $weights
     */
    private function weighted(array $weights): string
    {
        return (string) array_keys($weights)[$this->weightedIndex(array_values($weights))];
    }

    /**
     * @param  list<int>  $weights
     */
    private function weightedIndex(array $weights): int
    {
        $roll = mt_rand(1, array_sum($weights));

        foreach ($weights as $index => $weight) {
            $roll -= $weight;

            if ($roll <= 0) {
                return $index;
            }
        }

        return 0;
    }
}
