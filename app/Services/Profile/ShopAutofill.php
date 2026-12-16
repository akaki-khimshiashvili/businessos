<?php

namespace App\Services\Profile;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\ProfileDraft;
use App\Models\Shop;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Channels\MetaClient;
use Illuminate\Database\Eloquent\Collection;

/**
 * What Shop details needs to fill itself in from the shop's Instagram, Facebook and website: what is connected, what
 * can be connected and the AI's draft, in the shape of the page's form.
 */
class ShopAutofill
{
    private const PROVIDERS = [ChannelProvider::Instagram, ChannelProvider::Facebook];

    public function __construct(private MetaClient $meta, private FetchAllowance $allowance) {}

    /**
     * @return array{connections: list<array{provider: string, name: string}>, configured: array<string, bool>, websiteUrl: string|null, fetches: array{left: int, limit: int}, draft: array{status: string, error: string|null, sources: list<array{provider: string, name: string|null, posts: int}>, key: string, data: array<string, mixed>|null}|null}
     */
    public function props(Shop $shop): array
    {
        $draft = ProfileDraft::current();

        return [
            'connections' => array_values($this->connections()->map(fn (ChannelConnection $connection): array => ['provider' => $connection->provider->value, 'name' => $connection->name])->all()),
            'configured' => [
                'instagram' => $this->meta->isConfigured(ChannelProvider::Instagram),
                'facebook' => $this->meta->isConfigured(ChannelProvider::Facebook),
            ],
            'websiteUrl' => $shop->websiteUrl(),
            'fetches' => $this->allowance->props($shop),
            'draft' => $draft === null || ! $draft->isOpen() ? null : [
                'status' => $draft->status,
                'error' => $draft->error,
                'sources' => $draft->sources ?? [],
                'key' => md5($draft->id.'|'.$draft->updated_at->toIso8601String().'|'.json_encode($draft->data)),
                'data' => $draft->status === ProfileDraft::READY && $shop->isShop() ? $this->formData($shop, $draft->data ?? []) : null,
            ],
        ];
    }

    public function hasAccount(): bool
    {
        return $this->connections()->isNotEmpty();
    }

    /**
     * @return Collection<int, ChannelConnection>
     */
    private function connections(): Collection
    {
        return ChannelConnection::query()
            ->whereIn('provider', self::PROVIDERS)
            ->where('status', ChannelConnection::STATUS_ACTIVE)
            ->oldest('id')->get();
    }

    /**
     * @param  array<string, mixed>  $data  See BusinessProfileDrafter::sanitizeShop()
     * @return array{facts: array<string, string|null>, returnPolicy: string|null, city: string|null, address: string|null, phone: string|null, faq: list<array{question: string, answer: string}>, aiIntro: string|null}
     */
    private function formData(Shop $shop, array $data): array
    {
        // A number the form would refuse is left out, and it is written the way the form shows numbers.
        $phone = PhoneNormalizer::normalizeMobile($data['phone'] ?? null, $shop->country);
        $formatted = $phone === null ? null : PhoneNormalizer::format($phone);

        return [
            'facts' => $data['facts'] ?? [],
            'returnPolicy' => $data['return_policy'] ?? null,
            'city' => $data['city'] ?? null,
            'address' => $data['address'] ?? null,
            'phone' => $formatted !== null && $shop->isGeorgian() ? substr($formatted, 5) : $formatted,
            'faq' => $data['faq'] ?? [],
            'aiIntro' => $data['ai_intro'] ?? null,
        ];
    }
}
