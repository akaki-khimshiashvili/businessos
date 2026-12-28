<?php

namespace App\Console\Commands;

use App\Enums\ChannelProvider;
use App\Enums\ChatIntent;
use App\Enums\ChatStatus;
use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Leads\ShopLeads;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts sample buyers on a shop's Leads page, in every list and level, from chats read by the real rules. Their chats are
 * on a demo connection, so nothing is ever sent to Meta. --fresh removes what this command made: chats with
 * external_thread_id "demo-leads:N", the people in them and the demo connection.
 */
#[Signature('demo:leads {shop : The shop id} {--fresh : Remove the sample buyers made before first}')]
#[Description('Put sample buyers on the Leads page of a shop')]
class DemoLeads extends Command
{
    private const MARKER = 'demo-leads';

    /**
     * Name, hours since the last message, whether they bought before, refused deliveries, and the chat: "<" starts what
     * the shop wrote. "{product}" is one of the shop's products, which the buyer then chose;
     * "{one}" and "{ask}" are words for what the shop sells (WORDS).
     *
     * @var list<array{string, int, bool, int, list<string>}>
     */
    private const PEOPLE = [
        ['ნინო ბერიძე', 1, false, 0, ['{product} გაქვთ, {one}?', '<დიახ, გვაქვს', 'ავიღებ! რა ანგარიშზე ჩავრიცხო?']],
        ['მარიამ კაპანაძე', 5, false, 0, ['{product} მინდა შევუკვეთო', '<რა მისამართზე?', 'ჭავჭავაძის 12, 599 11 22 33']],
        ['გიორგი მაისურაძე', 3, false, 2, ['{product} ავიღებ, {one}', '<კარგით, ნომერი მომწერეთ', '577 22 33 44']],
        ['ანა გელაშვილი', 2, false, 0, ['ფასი?', '<85 ლარი', 'მიტანა ბათუმში? {ask}']],
        ['თამარ ლომიძე', 8, false, 0, ['gamarjoba {product} ra girs?', '<85 lari', '{ask} mitana?', '<ki, 2 dgeshi']],
        ['ელენე ნოზაძე', 20, false, 0, ['ფასი?', '<85 ლარი']],
        ['ლუკა ჯავახიშვილი', 30, false, 0, ['გამარჯობა', '<გამარჯობა, რით დაგეხმაროთ?']],
        ['სალომე წიკლაური', 4, true, 0, ['კიდევ მინდა შევიძინო, {product}, {one}', '<დიახ, გვაქვს', 'იმავე მისამართზე გამომიგზავნეთ']],
        ['ნათია ქავთარაძე', 10, true, 0, ['ახალი რა გაქვთ? ფასი? {ask}', '<დიახ, ნახეთ პოსტში']],
        ['დავით ცერცვაძე', 72, false, 0, ['{product}, {one}, რა ღირს?', '<120 ლარი', 'მიტანა?', '<8 ლარი', 'ძვირია']],
        ['ქეთევან მამულაშვილი', 96, false, 0, ['{product}, {one}, ავიღებ, ბარათით შეიძლება გადახდა?', '<დიახ', 'ვიფიქრებ და მოგწერთ', '<კარგით']],
    ];

    /** Which one a buyer picks, and what else they ask, by what the shop sells. */
    private const WORDS = [
        'clothing' => ['M ზომა', 'ზომა S გაქვთ?'],
        'shoes' => ['38 ზომა', '39 ზომა გაქვთ?'],
        'cosmetics' => ['50 მლ', 'ორიგინალია?'],
        'jewelry' => ['17 ზომა', 'ვერცხლია?'],
        'electronics' => ['128 გბ', 'გარანტია აქვს?'],
        'food' => ['2 კგ', 'რამდენ კაცზეა?'],
        'home' => ['120 სმ', 'აწყობა შედის?'],
        'other' => ['დიდი', 'რა მასალაა?'],
    ];

    public function handle(CurrentShop $currentShop, ShopLeads $leads): int
    {
        $shop = Shop::query()->find((int) $this->argument('shop'));

        if ($shop === null || ! $shop->isShop()) {
            $this->components->error('There is no online shop with that id.');

            return self::FAILURE;
        }

        return $currentShop->runAs($shop, function () use ($shop, $leads): int {
            $samples = ChatConversation::query()->where('external_thread_id', 'like', self::MARKER.':%');

            if ($samples->exists() && ! $this->option('fresh')) {
                $this->components->error('This shop already has sample leads. Run again with --fresh to replace them.');

                return self::FAILURE;
            }

            $products = Product::query()->where('is_active', true)->orderBy('id')->limit(5)->with('variants')->get(['id', 'name']);

            if ($products->isEmpty()) {
                $this->components->error('The shop needs active products first.');

                return self::FAILURE;
            }

            DB::transaction(function () use ($shop, $leads, $products, $samples): void {
                Customer::query()->whereIn('id', (clone $samples)->select('customer_id'))->get()->each->delete();
                $samples->delete();

                $connection = ChannelConnection::query()->firstOrCreate(
                    ['provider' => ChannelProvider::Instagram->value, 'external_id' => self::MARKER.'-ig-'.$shop->id],
                    ['shop_id' => $shop->id, 'name' => $shop->name, 'username' => 'demo.leads', 'status' => ChannelConnection::STATUS_ACTIVE, 'is_demo' => true],
                );

                foreach (self::PEOPLE as $index => $person) {
                    $this->add($connection, $index + 1, $person, $products[$index % $products->count()], self::WORDS[$shop->type()->value], $leads);
                }
            });

            $this->components->info('Put '.count(self::PEOPLE)." sample leads on the Leads page of {$shop->name}.");

            return self::SUCCESS;
        });
    }

    /**
     * @param  array{string, int, bool, int, list<string>}  $person
     * @param  array{string, string}  $words
     */
    private function add(ChannelConnection $connection, int $number, array $person, Product $product, array $words, ShopLeads $leads): void
    {
        [$name, $hours, $boughtBefore, $refused, $lines] = $person;
        $last = now()->subHours($hours);
        $first = $last->copy()->subMinutes(10 * (count($lines) - 1));
        $chose = str_contains(implode(' ', $lines), '{product}');

        $customer = Customer::query()->create(['name' => $name, 'stage' => CustomerStage::Lead, 'source_channel' => OrderChannel::Instagram, 'last_contacted_at' => $last]);
        $customer->forceFill(['stage' => $boughtBefore ? CustomerStage::Customer : CustomerStage::Lead, 'refused_count' => $refused])->save();

        $messages = array_map(fn (string $line, int $index): array => [
            'author' => str_starts_with($line, '<') ? $connection->name : $name,
            'fromShop' => str_starts_with($line, '<'),
            'text' => str_replace(['{product}', '{one}', '{ask}'], [$product->name, ...$words], ltrim($line, '<')),
            'time' => null,
            'mid' => self::MARKER.":{$number}:{$index}",
            'at' => $first->copy()->addMinutes(10 * $index)->toIso8601String(),
        ], $lines, array_keys($lines));

        $leads->readChat(ChatConversation::query()->create([
            'customer_id' => $customer->id,
            'channel_connection_id' => $connection->id,
            'external_thread_id' => self::MARKER.':'.$number,
            'channel' => OrderChannel::Instagram,
            'status' => ChatStatus::Open,
            'handler' => ChatConversation::HANDLER_PERSON,
            'intent' => ChatIntent::Price,
            'tags' => [],
            'confidence' => 80,
            'analyzer' => 'simulated',
            'buyer_name' => $name,
            'language' => 'ka',
            'transcript' => implode("\n", array_column($messages, 'text')),
            'messages' => $messages,
            'request_started_at' => $first,
            'last_message_at' => $last,
            'last_buyer_message_at' => $last,
            'extracted' => ['phone' => null, 'city' => null, 'address' => str_contains(implode(' ', $lines), 'ჭავჭავაძის') ? 'ჭავჭავაძის 12' : null, 'items' => $chose ? [['productId' => $product->id, 'name' => $product->name, 'size' => $product->variants->value('size') ?? $words[0], 'color' => null, 'quantity' => 1]] : []],
        ]));
    }
}
