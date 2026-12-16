<?php

namespace App\Services\Profile;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\ProfileDraft;
use App\Models\Shop;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use App\Support\Net\PublicUrlGuard;
use RuntimeException;

/**
 * Reads the connected Instagram account and Facebook Page (and the website) of a clinic, AI responder or online shop and
 * stores an AI-drafted profile for the owner to review. Runs inside the shop (see ImportBusinessProfile). Demo
 * connections never reach Meta: they give a fixed demo profile.
 */
class ProfileImporter
{
    public function __construct(
        private MetaClient $meta,
        private BusinessProfileDrafter $drafter,
        private WebsiteCrawler $crawler,
        private PublicUrlGuard $guard,
        private FetchAllowance $allowance,
    ) {}

    /**
     * Fills the shop's draft: status ready with the data, or failed with the reason.
     */
    public function run(Shop $shop): void
    {
        $draft = ProfileDraft::current() ?? ProfileDraft::begin();

        try {
            if ($this->allowance->left($shop) === 0) {
                throw new RuntimeException($this->allowance->usedUpMessage());
            }

            $result = $this->read($shop);
            $draft->update(['status' => ProfileDraft::READY, 'sources' => $result['sources'], 'data' => $result['data'], 'error' => null]);
            $this->allowance->record($shop);
        } catch (RuntimeException $exception) {
            $draft->update(['status' => ProfileDraft::FAILED, 'data' => null, 'error' => mb_substr($exception->getMessage(), 0, 500)]);
        }
    }

    /**
     * @return array{sources: list<array{provider: string, name: string|null, posts: int}>, data: array<string, mixed>}
     *
     * @throws RuntimeException
     */
    private function read(Shop $shop): array
    {
        if (! $this->drafter->available()) {
            throw new RuntimeException('AI is not set up on this server yet (no Anthropic key), so the accounts cannot be read.');
        }

        $profiles = [];
        $captions = [];
        $sources = [];
        $problem = null;

        $connections = ChannelConnection::query()
            ->whereIn('provider', [ChannelProvider::Instagram, ChannelProvider::Facebook])
            ->where('status', ChannelConnection::STATUS_ACTIVE)
            ->oldest('id')->get();

        foreach ($connections as $connection) {
            try {
                [$profile, $posts] = $connection->is_demo ? ($shop->isShop() ? $this->demoShop($connection) : $this->demo($connection)) : [$this->meta->businessProfile($connection), $this->meta->recentCaptions($connection)];
            } catch (MetaApiException $exception) {
                if ($exception->isExpiredLogin()) {
                    $connection->markLoginExpired($exception->getMessage());
                }

                $problem = $exception->getMessage();

                continue;
            }

            $profiles[] = ['account' => $connection->provider->value, ...$profile];
            array_push($captions, ...$posts);
            $sources[] = ['provider' => $connection->provider->value, 'name' => $profile['name'] ?? $connection->name, 'posts' => count($posts)];
        }

        $pages = [];
        $site = $this->websiteAddress($shop, $profiles);

        if ($site !== null) {
            $pages = $this->crawler->crawl($site);
            $sources[] = ['provider' => 'website', 'name' => $site, 'posts' => count($pages)];
        }

        if ($profiles === [] && $pages === []) {
            throw new RuntimeException($problem !== null
                ? 'Meta did not let the app read the account: '.$problem
                : 'There is nothing to read yet. Connect Instagram or Facebook, or enter your website.');
        }

        return ['sources' => $sources, 'data' => $this->drafter->draft($profiles, $captions, $shop, $pages)];
    }

    /**
     * The website to read: the one the owner saved, else the one the account's profile lists (kept as the shop's website).
     *
     * @param  list<array<string, string|null>>  $profiles
     */
    private function websiteAddress(Shop $shop, array $profiles): ?string
    {
        if ($shop->websiteUrl() !== null) {
            return $shop->websiteUrl();
        }

        foreach ($profiles as $profile) {
            $url = $this->guard->normalize($profile['website'] ?? null);

            if ($url !== null) {
                $shop->update(['settings' => [...($shop->settings ?? []), 'website_url' => $url]]);

                return $url;
            }
        }

        return null;
    }

    /**
     * A made-up clothing shop, so a shop's demo connection can be tried without a real account.
     *
     * @return array{0: array<string, string|null>, 1: list<string>}
     */
    private function demoShop(ChannelConnection $connection): array
    {
        return [
            [
                'name' => 'Nino Boutique',
                'username' => $connection->username ?? 'nino.boutique.tbilisi',
                'bio' => 'ქალის ტანსაცმელი და აქსესუარები თურქეთიდან. შეკვეთა ჩატში, მიტანა მთელ საქართველოში.',
                'category' => 'Clothing Store',
                'website' => null,
                'phone' => '+995 555 12 34 56',
                'email' => null,
                'address' => 'ჭავჭავაძის გამზ. 37, თბილისი',
                'hours' => 'ყოველდღე 11:00-20:00',
            ],
            [
                'თბილისში მიტანა მეორე დღეს, რეგიონებში 2-3 სამუშაო დღეში.',
                'გაცვლა 14 დღის განმავლობაში, თუ ნივთი არ არის ნახმარი და ეტიკეტი ადევს.',
                'S არის 36, M არის 38, L არის 40. კაბები პატარაა, აიღეთ ერთი ზომით დიდი.',
                'საჩუქრად შეფუთვა უფასოა, უბრალოდ მოგვწერეთ შეკვეთისას.',
                'საბითუმოდ ვყიდით 10 ცალიდან.',
            ],
        ];
    }

    /**
     * A made-up beauty studio, so a demo connection can be tried without a real account.
     *
     * @return array{0: array<string, string|null>, 1: list<string>}
     */
    private function demo(ChannelConnection $connection): array
    {
        return [
            [
                'name' => 'Glow Studio',
                'username' => $connection->username ?? 'glow.studio.tbilisi',
                'bio' => 'სილამაზის სტუდია თბილისში 💅 მანიკური, პედიკური, წარბები. ჩაწერა ჩატში.',
                'category' => 'Beauty Salon',
                'website' => null,
                'phone' => '+995 555 12 34 56',
                'email' => null,
                'address' => 'რუსთაველის გამზ. 24, თბილისი',
                'hours' => 'ორშაბათი-შაბათი 10:00-20:00',
            ],
            [
                'კლასიკური მანიკური 35 ლარი, გელ-ლაქით 50 ლარი. ჩაწერა ჩატში ან ტელეფონით.',
                'პედიკური გელ-ლაქით 70 ლარიდან. ყველა ინსტრუმენტი სტერილიზებულია.',
                'წარბების კორექცია და შეღებვა — 30 ლარი. გვეწვიეთ რუსთაველზე, შესასვლელი ეზოდან.',
                'სამუშაო საათები: ორშაბათი-შაბათი 10:00-20:00, კვირა დასვენება. გაუქმება მინიმუმ 3 საათით ადრე.',
                'ბავშვებისთვის მანიკური 20 ლარი. გადახდა ნაღდით ან ბარათით.',
            ],
        ];
    }
}
