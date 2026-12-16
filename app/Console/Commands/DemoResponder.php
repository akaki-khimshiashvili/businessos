<?php

namespace App\Console\Commands;

use App\Enums\BusinessType;
use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\KnowledgeEntry;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Scopes\ShopScope;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use App\Services\Auth\RegistrationService;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A ready AI responder to try that side of the app with: the owner account, services, AI knowledge and AI replies on.
 * Signed up the way anyone signs up. Running it again adds only what is missing and keeps the password unless a new
 * one is given.
 */
#[Signature('demo:responder {--password= : The owner\'s password (made up and printed when left out)}')]
#[Description('Create the demo AI responder "Glow Studio" (owner responder@businessos.test) with services and AI knowledge')]
class DemoResponder extends Command
{
    private const EMAIL = 'responder@businessos.test';

    private const NAME = 'Glow Studio';

    /**
     * Category, name, price in GEL (null: on request), "from", description.
     *
     * @var list<array{0: string, 1: string, 2: int|null, 3: bool, 4: string}>
     */
    private const SERVICES = [
        ['სახე', 'სახის წმენდა', 90, false, 'ღრმა წმენდა და დამატენიანებელი ნიღაბი. ფასი 90 ₾.'],
        ['სახე', 'ანტი-ეიჯ პროცედურა', 150, true, 'ფასი 150 ₾-დან, კანის მდგომარეობის მიხედვით.'],
        ['თმა', 'ქალის შეჭრა და მოწყობა', 60, true, 'შეჭრა, დაბანა და ვარცხნილობა. ფასი 60 ₾-დან.'],
        ['თმა', 'შეღებვა', 120, true, 'ფასი 120 ₾-დან, თმის სიგრძისა და საღებავის მიხედვით.'],
        ['ფრჩხილები', 'მანიკური გელ-ლაქით', 50, false, 'მანიკური და გელ-ლაქი ერთ პროცედურაში. ფასი 50 ₾.'],
        ['კონსულტაცია', 'სილამაზის კონსულტაცია', null, false, 'ფასი დგინდება საუბრის შემდეგ.'],
    ];

    /** @var array<string, string> */
    private const KNOWLEDGE = [
        'სამუშაო საათები' => 'ვმუშაობთ ორშაბათიდან შაბათის ჩათვლით 10:00-დან 20:00 საათამდე, კვირა დასვენების დღეა.',
        'მისამართი და როგორ მოგვაგნოთ' => 'სტუდია მდებარეობს რუსთაველის გამზირი 12-ში, მეორე სართულზე. შესასვლელი ეზოდანაა.',
        'გადახდა' => 'გადახდა შეგიძლიათ ნაღდით ან ბარათით, პროცედურის შემდეგ ადგილზე.',
        'ჩაწერის გაუქმება' => 'ჩაწერის გაუქმება ან გადატანა გთხოვთ მინიმუმ 24 საათით ადრე გვაცნობოთ ჩვენს გუნდს.',
        'პარკინგი' => 'სტუდიის წინ უფასო პარკინგია. ეზოში ადგილები შეზღუდულია.',
        'ხშირი კითხვები' => 'პირველი ვიზიტისთვის განსაკუთრებული მომზადება საჭირო არ არის. ალერგიის შესახებ სპეციალისტს წინასწარ შეატყობინეთ. პროცედურების ფასები მითითებულია სერვისების სიაში.',
    ];

    /**
     * Demo posts: caption and the colour of the picture made for it.
     *
     * @var list<array{0: string, 1: array{0: int, 1: int, 2: int}}>
     */
    private const POSTS = [
        ['ახალი პროცედურა ✨ სახის ღრმა წმენდა და დამატენიანებელი ნიღაბი. ჩაწერა პირადში!', [214, 150, 160]],
        ['გელ-ლაქით მანიკური 💅 ფასი 50 ₾. მოგვწერეთ და დაგიჯავშნით დროს.', [150, 130, 190]],
        ['ვმუშაობთ ორშაბათიდან შაბათამდე 10:00-20:00. გელოდებით რუსთაველის 12-ში 🌿', [120, 170, 150]],
    ];

    public function handle(RegistrationService $registration, CurrentShop $currentShop): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('demo:responder makes a test account and does not run in production.');

            return self::FAILURE;
        }

        $password = $this->option('password') !== null ? (string) $this->option('password') : null;

        if ($password !== null && mb_strlen($password) < 8) {
            $this->components->error('The password needs at least 8 characters.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', self::EMAIL)->first();

        if ($user === null) {
            $password ??= Str::password(14, symbols: false);
            ['user' => $user, 'shop' => $shop] = $registration->registerOwner([
                'name' => 'ნინო ბერიძე',
                'email' => self::EMAIL,
                'password' => $password,
                'shop_name' => self::NAME,
                'business_type' => BusinessType::Responder->value,
                'locale' => 'ka',
            ]);
        } else {
            $shop = $user->shops()->where('business_type', BusinessType::Responder)->oldest('shops.id')->first();

            if (! $shop instanceof Shop) {
                $this->components->error(self::EMAIL.' exists but owns no AI responder. Delete that account first.');

                return self::FAILURE;
            }

            if ($password !== null) {
                $user->update(['password' => $password]);
            }
        }

        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
        $this->fill($shop, $currentShop);
        $this->connectDemoAccounts($shop);
        $this->seedPosts($shop, $currentShop);

        $this->components->info("Demo AI responder “{$shop->name}” is ready (business #{$shop->id}).");
        $this->components->twoColumnDetail('Email', self::EMAIL);
        $this->components->twoColumnDetail('Password', $password ?? 'unchanged (pass --password to set a new one)');
        $this->components->twoColumnDetail('Try a chat', "php artisan channels:simulate {$shop->id} --from=mariam --text=\"რა ღირს სახის წმენდა?\"");

        return self::SUCCESS;
    }

    private function fill(Shop $shop, CurrentShop $currentShop): void
    {
        // An ended trial would leave the assistant silent: a demo starts it again.
        if ($shop->trialHasEnded()) {
            $shop->startTrial();
        }

        $shop->update([
            'city' => $shop->city ?? 'თბილისი',
            'address' => $shop->address ?? 'რუსთაველის გამზ. 12',
            'phone' => $shop->phone ?? '+995555123457',
            'settings' => [...($shop->settings ?? []), 'ai_replies' => true, 'ai_setup_done' => true],
        ]);

        $currentShop->runAs($shop, function (): void {
            foreach (self::SERVICES as [$category, $name, $price, $from, $description]) {
                Service::query()->firstOrCreate(['name' => $name], [
                    'category' => $category,
                    'price' => $price === null ? null : $price * 100,
                    'price_from' => $from,
                    'description' => $description,
                ]);
            }

            foreach (self::KNOWLEDGE as $title => $body) {
                KnowledgeEntry::query()->firstOrCreate(['title' => $title], ['body' => $body]);
            }
        });
    }

    /**
     * A demo Instagram and Facebook page with a few customer chats and a comment under a post, delivered exactly as a
     * webhook would (and answered by the AI when it is on).
     */
    private function connectDemoAccounts(Shop $shop): void
    {
        $alreadyThere = ChannelConnection::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->where('is_demo', true)->exists();

        if ($alreadyThere) {
            return;
        }

        $chats = [
            ['instagram', 'mariam.k', 'გამარჯობა, რა ღირს სახის წმენდა?', false],
            ['instagram', 'nika_g', 'სად მდებარეობთ და რომელ საათებამდე მუშაობთ?', false],
            ['instagram', 'ana.beridze', 'შეიძლება დღეს ჩაწერა 18:00-ზე?', false],
            ['facebook', 'Tamar Lomidze', 'Hello, do you do gel manicure? How much is it?', false],
            ['facebook', 'Giorgi Maisuradze', 'პარკინგი გაქვთ?', false],
        ];

        foreach ($chats as [$provider, $from, $text]) {
            Artisan::call('channels:simulate', ['shop' => $shop->id, '--provider' => $provider, '--from' => $from, '--text' => $text]);
        }

        Artisan::call('channels:simulate', ['shop' => $shop->id, '--provider' => 'instagram', '--from' => 'luka.m', '--text' => 'რა ფასია? 😍', '--comment' => true, '--caption' => 'ახალი მანიკური გელ-ლაქით ✨']);
    }

    /**
     * A few published posts on the demo Instagram account (the demo feed shows what was posted from here), so the
     * posts list and their numbers can be tried. Marked by an external id, so running again adds nothing.
     */
    private function seedPosts(Shop $shop, CurrentShop $currentShop): void
    {
        $currentShop->runAs($shop, function () use ($shop): void {
            $connection = ChannelConnection::query()->where('is_demo', true)->where('provider', ChannelProvider::Instagram)->first();

            if ($connection === null || PostTarget::query()->where('external_id', 'like', 'demo-responder:%')->exists() || ! function_exists('imagecreatetruecolor')) {
                return;
            }

            foreach (self::POSTS as $index => [$caption, $colour]) {
                $image = imagecreatetruecolor(1080, 1350);
                imagefill($image, 0, 0, imagecolorallocate($image, ...$colour));
                ob_start();
                imagejpeg($image, null, 85);
                $jpeg = (string) ob_get_clean();

                $path = "posts/{$shop->id}/demo-responder-".($index + 1).'.jpg';
                Storage::disk(config('filesystems.default'))->put($path, $jpeg, ['visibility' => 'private']);
                $at = now()->subDays(($index + 1) * 3);

                $post = new Post(['shop_id' => $shop->id, 'caption' => $caption, 'media' => [['path' => $path, 'width' => 1080, 'height' => 1350]], 'status' => Post::PUBLISHED, 'published_at' => $at]);
                $post->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

                PostTarget::query()->create([
                    'post_id' => $post->id,
                    'channel_connection_id' => $connection->id,
                    'provider' => ChannelProvider::Instagram,
                    'account_name' => $connection->username ? '@'.$connection->username : $connection->name,
                    'status' => PostTarget::PUBLISHED,
                    'external_id' => 'demo-responder:'.($index + 1),
                    'published_at' => $at,
                ]);
            }
        });
    }
}
