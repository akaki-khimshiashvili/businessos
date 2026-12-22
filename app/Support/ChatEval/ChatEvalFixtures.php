<?php

namespace App\Support\ChatEval;

use App\Enums\AppointmentKind;
use App\Enums\ChannelProvider;
use App\Enums\TimeOffReason;
use App\Models\Appointment;
use App\Models\ChannelConnection;
use App\Models\Customer;
use App\Models\Doctor;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Scopes\ShopScope;
use App\Models\Service;
use App\Models\Shop;
use App\Models\SlotHold;
use App\Models\TimeOff;
use App\Models\User;
use App\Services\Account\ShopData;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The businesses a chat evaluation talks to, made fresh for the run in the dev database and named "EVAL ...". One per
 * business key ("clinic", "appointments:auto", "shop", "responder"), made when a scenario first needs it. Their bookings
 * (and a shop's orders and stock) are put back between scenarios so every scenario starts from the same calendar.
 *
 * The frozen calendar the scenarios rely on: today is a Tuesday; appointments businesses are open Monday to Saturday
 * 10:00-19:00 (clinic 10:00-18:00), closed Sunday, closed on the Friday three days ahead (a holiday), the shortest
 * notice is 2 hours, slots every 30 minutes, at most 2 upcoming bookings per patient, cancelling needs 12 hours.
 */
final class ChatEvalFixtures
{
    public const PREFIX = 'EVAL ';

    /** @var array<string, array{shop: Shop, connection: ChannelConnection}> */
    private array $made = [];

    public function __construct(private CurrentShop $currentShop, private CarbonImmutable $now) {}

    /**
     * Every business key a scenario may name.
     *
     * @return list<string>
     */
    public static function businesses(): array
    {
        return [
            'clinic', 'shop', 'responder',
            ...array_map(fn (AppointmentKind $kind): string => 'appointments:'.$kind->value, AppointmentKind::cases()),
            ...array_map(fn (AppointmentKind $kind): string => 'appointments:ka-'.$kind->value, AppointmentKind::cases()),
        ];
    }

    /**
     * @return array{shop: Shop, connection: ChannelConnection}
     */
    public function for(string $business): array
    {
        return $this->made[$business] ??= match (true) {
            $business === 'clinic' => $this->clinic(),
            $business === 'shop' => $this->shop(),
            $business === 'responder' => $this->responder(),
            str_starts_with($business, 'appointments:ka-') => $this->appointments(AppointmentKind::from(substr($business, 16)), georgian: true),
            str_starts_with($business, 'appointments:') => $this->appointments(AppointmentKind::from(substr($business, 13))),
            default => throw new \InvalidArgumentException("Unknown business {$business}"),
        };
    }

    /**
     * Back to the starting calendar: no bookings, holds, customers or orders, a shop's stock as made.
     */
    public function reset(string $business): void
    {
        $shop = $this->for($business)['shop'];

        foreach ([SlotHold::class, Appointment::class, Order::class, Customer::class] as $model) {
            $model::withoutGlobalScopes()->where('shop_id', $shop->id)->delete();
        }

        if ($business === 'shop') {
            $this->currentShop->runAs($shop, function (): void {
                foreach (Product::query()->with('variants')->get() as $product) {
                    foreach ($product->variants as $variant) {
                        $variant->update(['stock_qty' => $this->stockOf($product->name, (string) $variant->size)]);
                    }
                }
            });
        }
    }

    /**
     * Deletes every business and owner a run (or an earlier crashed run) made.
     */
    public static function cleanUp(): int
    {
        $count = 0;

        foreach (Shop::withoutGlobalScopes()->where('name', 'like', self::PREFIX.'%')->get() as $shop) {
            app(ShopData::class)->erase($shop);
            $count++;
        }

        User::query()->where('email', 'like', 'eval-%@businessos.test')->delete();

        return $count;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{shop: Shop, connection: ChannelConnection}
     */
    private function create(string $name, string $type, array $settings): array
    {
        $factory = Shop::factory();
        $factory = match ($type) {
            'clinic' => $factory->clinic(),
            'responder' => $factory->responder(),
            'shop' => $factory,
            default => $factory->appointments(AppointmentKind::from($type)),
        };
        $shop = $factory->create([
            'name' => self::PREFIX.$name,
            'phone' => '+995322123456',
            'booking_slug' => $type === 'shop' || $type === 'responder' ? null : 'eval-'.Str::lower(Str::random(8)),
            'booking_page_enabled' => $type !== 'shop' && $type !== 'responder',
            'address' => 'რუსთაველის გამზირი 12, თბილისი',
            'city' => 'თბილისი',
            'settings' => [...$settings, 'ai_replies' => true, 'ai_setup_done' => true, 'ai_replies_per_month' => 100000],
        ]);
        User::factory()->owner($shop)->create(['email' => 'eval-'.Str::lower(Str::random(10)).'@businessos.test']);
        $connection = ChannelConnection::withoutGlobalScope(ShopScope::class)->create([
            'shop_id' => $shop->id,
            'provider' => ChannelProvider::Instagram,
            'external_id' => "eval-instagram-{$shop->id}",
            'name' => $shop->name,
            'username' => 'eval.'.$shop->id,
            'status' => ChannelConnection::STATUS_ACTIVE,
            'is_demo' => true,
        ]);

        return ['shop' => $shop, 'connection' => $connection];
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingSettings(string $closes): array
    {
        return ['booking' => [
            'enabled' => true,
            'hours' => array_map(fn (int $day): array => ['weekday' => $day, 'start' => '10:00', 'end' => $closes], range(1, 6)),
            'days_ahead' => 30,
            'min_notice_minutes' => 120,
            'slot_step_minutes' => 30,
            'buffer_minutes' => 0,
            'confirmation' => 'auto',
            'assignment' => 'least_busy',
            'max_upcoming_per_patient' => 2,
            'cancel_notice_hours' => 12,
            'sms_enabled' => false,
        ]];
    }

    /**
     * @param  list<array{name: string, category: string, price: int, minutes: int}>  $services  Prices in tetri
     * @param  list<array{0: string, 1: string}>  $team  Name and role
     * @param  list<string>  $knowledge  Knowledge entries as "title|body"
     */
    private function fillBookings(Shop $shop, array $services, array $team, array $knowledge): void
    {
        $this->currentShop->runAs($shop, function () use ($shop, $services, $team, $knowledge): void {
            $made = [];

            foreach ($services as $service) {
                $made[] = Service::query()->create([
                    'name' => $service['name'],
                    'category' => $service['category'],
                    'price' => $service['price'],
                    'duration_minutes' => $service['minutes'],
                ]);
            }

            foreach ($team as $position => [$name, $role]) {
                $doctor = Doctor::query()->create(['name' => $name, 'specialty' => $role, 'color' => Doctor::COLORS[$position % count(Doctor::COLORS)], 'position' => $position]);
                $doctor->services()->sync(array_map(fn (Service $service): int => $service->id, $made));
            }

            $friday = $this->now->setTimezone($shop->timezone())->addDays(3)->toDateString();
            TimeOff::query()->create([
                'doctor_id' => null,
                'reason' => TimeOffReason::Holiday,
                'note' => 'Holiday',
                'starts_at' => CarbonImmutable::parse($friday.' 00:00', $shop->timezone())->setTimezone((string) config('app.timezone')),
                'ends_at' => CarbonImmutable::parse($friday.' 00:00', $shop->timezone())->addDay()->setTimezone((string) config('app.timezone')),
            ]);

            foreach ($knowledge as $entry) {
                [$title, $body] = explode('|', $entry, 2);
                KnowledgeEntry::query()->create(['title' => $title, 'body' => $body]);
            }
        });
    }

    /**
     * @return array{shop: Shop, connection: ChannelConnection}
     */
    private function clinic(): array
    {
        $made = $this->create('Clinic', 'clinic', $this->bookingSettings('18:00'));
        $this->fillBookings($made['shop'], [
            ['name' => 'კონსულტაცია', 'category' => 'თერაპია', 'price' => 5000, 'minutes' => 30],
            ['name' => 'კბილის გაწმენდა', 'category' => 'სტომატოლოგია', 'price' => 8000, 'minutes' => 45],
            ['name' => 'კბილის ამოღება', 'category' => 'სტომატოლოგია', 'price' => 12000, 'minutes' => 60],
            ['name' => 'ექოსკოპია', 'category' => 'დიაგნოსტიკა', 'price' => 6000, 'minutes' => 30],
            ['name' => 'გულის ეკგ', 'category' => 'კარდიოლოგია', 'price' => 4000, 'minutes' => 20],
            ['name' => 'კანის გასინჯვა', 'category' => 'დერმატოლოგია', 'price' => 7000, 'minutes' => 30],
        ], [['ნინო გელაშვილი', 'სტომატოლოგი'], ['გიორგი ბერიძე', 'კარდიოლოგი'], ['მარიამ კაპანაძე', 'დერმატოლოგი']], [
            'სამუშაო საათები|ვმუშაობთ ორშაბათიდან შაბათამდე 10:00-დან 18:00-მდე. კვირა დასვენების დღეა.',
        ]);

        return $made;
    }

    /**
     * @return array{shop: Shop, connection: ChannelConnection}
     */
    private function appointments(AppointmentKind $kind, bool $georgian = false): array
    {
        $made = $this->create(($georgian ? 'ka-' : '').$kind->value, $kind->value, [...$this->bookingSettings('19:00'), 'appointment_kind' => $kind->value]);
        $translate = fn (string $text): string => $georgian ? trans($text, [], 'ka') : $text;
        $services = array_map(fn (array $service): array => ['name' => $translate($service['name']), 'category' => $translate($service['category']), 'price' => $service['price'] * 100, 'minutes' => $service['duration']], $kind->exampleServices());

        if ($kind === AppointmentKind::Auto && ! $georgian) {
            $services[] = ['name' => 'Oil change', 'category' => 'Service', 'price' => 4000, 'minutes' => 30];
            $services[] = ['name' => 'Tyre swap', 'category' => 'Service', 'price' => 3000, 'minutes' => 45];
        }

        if ($georgian) {
            $this->fillBookings($made['shop'], $services, [['ნიკა ბერიძე', 'უფროსი სპეციალისტი'], ['თამარ კაპანაძე', 'სპეციალისტი']], [
                'სამუშაო საათები და მისამართი|ვმუშაობთ ორშაბათიდან შაბათამდე 10:00-დან 19:00-მდე. კვირა დასვენების დღეა. მისამართია ჭავჭავაძის გამზირი 37, მეორე სართული.',
                'გადახდა და გაუქმება|გადახდა შეგიძლიათ ნაღდი ფულით ან ბარათით. ჩაწერის გაუქმება ან გადატანა გთხოვთ მინიმუმ 12 საათით ადრე გვაცნობოთ.',
            ]);

            return $made;
        }

        $this->fillBookings($made['shop'], $services, [['Nika Beridze', 'Senior specialist'], ['Tamar Kapanadze', 'Specialist']], [
            'Opening hours and address|We are open Monday to Saturday, 10:00 to 19:00, closed on Sunday. Find us at Chavchavadze Ave 37, second floor.',
            'Payment and cancelling|You can pay by cash or card. Please tell us at least 12 hours ahead if you need to cancel or move your appointment.',
        ]);

        return $made;
    }

    /**
     * @return array{shop: Shop, connection: ChannelConnection}
     */
    private function responder(): array
    {
        $made = $this->create('Responder', 'responder', []);
        $this->currentShop->runAs($made['shop'], function (): void {
            foreach ([
                'სახის წმენდა' => 'ღრმა წმენდა და დამატენიანებელი ნიღაბი. ფასი 90 ₾.',
                'ქალის შეჭრა და მოწყობა' => 'შეჭრა, დაბანა და ვარცხნილობა. ფასი 60 ₾-დან.',
                'მანიკური გელ-ლაქით' => 'მანიკური და გელ-ლაქი ერთ პროცედურაში. ფასი 50 ₾.',
                'სამუშაო საათები' => 'ვმუშაობთ ორშაბათიდან შაბათის ჩათვლით 10:00-დან 20:00 საათამდე, კვირა დასვენების დღეა.',
                'მისამართი' => 'სტუდია მდებარეობს რუსთაველის გამზირი 12-ში, მეორე სართულზე.',
                'ჩაწერის გაუქმება' => 'ჩაწერის გაუქმება ან გადატანა გთხოვთ მინიმუმ 24 საათით ადრე გვაცნობოთ ჩვენს გუნდს.',
            ] as $title => $body) {
                KnowledgeEntry::query()->create(['title' => $title, 'body' => $body]);
            }
        });

        return $made;
    }

    /**
     * Name, sku, price in GEL, sizes with their stock.
     *
     * @var list<array{0: string, 1: string, 2: int, 3: array<string, int>}>
     */
    private const PRODUCTS = [
        ['თეთრი კეტები', 'SN-121', 149, ['37' => 5, '38' => 0, '39' => 2, '40' => 3]],
        ['ბამბის მაისური', 'TS-201', 25, ['S' => 4, 'M' => 6, 'L' => 0, 'XL' => 3]],
        ['მაღალწელიანი ჯინსი', 'JN-401', 89, ['26' => 2, '28' => 4, '30' => 5]],
        ['ტყავის ჩანთა', 'BG-111', 139, ['' => 1]],
        ['საზაფხულო კაბა', 'DR-101', 69, ['S' => 3, 'M' => 2, 'L' => 5]],
    ];

    private function stockOf(string $product, string $size): int
    {
        foreach (self::PRODUCTS as [$name, , , $sizes]) {
            if ($name === $product) {
                return $sizes[$size] ?? 0;
            }
        }

        return 0;
    }

    /**
     * @return array{shop: Shop, connection: ChannelConnection}
     */
    private function shop(): array
    {
        $made = $this->create('Shop', 'shop', [
            'about' => 'ქალთა და ბავშვთა ტანსაცმლის მაღაზია თბილისში.',
            'opening_hours' => 'ყოველდღე 10:00-20:00',
            'return_policy' => 'დაბრუნება შესაძლებელია 14 დღის განმავლობაში, თუ ნივთი გამოუყენებელია და ეტიკეტი აქვს.',
            'accepts_returns' => true,
            'authenticity' => 'ყველა ნივთი ორიგინალია.',
            'payment_methods' => ['cod'],
            'delivery_fee' => 500,
            'delivery_zones' => [['name' => 'თბილისი', 'fee' => 500], ['name' => 'ბათუმი', 'fee' => 800]],
            'delivery_time_city' => 'თბილისში 1-2 სამუშაო დღე',
            'delivery_time_elsewhere' => 'რეგიონებში 2-4 სამუშაო დღე',
            'faq' => [['question' => 'გაქვთ ფიზიკური მაღაზია?', 'answer' => 'დიახ, რუსთაველის 10, თბილისი.']],
        ]);

        $this->currentShop->runAs($made['shop'], function (): void {
            foreach (self::PRODUCTS as [$name, $sku, $price, $sizes]) {
                $product = Product::query()->create(['name' => $name, 'sku' => $sku, 'cost_price' => (int) ($price * 50), 'sell_price' => $price * 100, 'is_active' => true]);

                foreach ($sizes as $size => $stock) {
                    ProductVariant::query()->create(['product_id' => $product->id, 'size' => $size === '' ? null : (string) $size, 'color' => null, 'stock_qty' => $stock]);
                }
            }
        });

        return $made;
    }
}
