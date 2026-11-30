<?php

namespace App\Jobs;

use App\Models\Scopes\ShopScope;
use App\Models\ShopWebsite;
use App\Services\Website\WebsitePublisher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Puts a shop's website online in the background (Netlify takes a few seconds to unpack an upload).
 * One at a time per website; a failure is shown on the Website page with a "Try again".
 */
class PublishWebsite implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 300;

    public function __construct(public int $websiteId, public ?int $userId = null) {}

    public function uniqueId(): string
    {
        return (string) $this->websiteId;
    }

    public function handle(WebsitePublisher $publisher): void
    {
        $website = ShopWebsite::withoutGlobalScope(ShopScope::class)->find($this->websiteId);

        if ($website !== null) {
            $publisher->publish($website, $this->userId);
        }
    }

    public function failed(): void
    {
        ShopWebsite::withoutGlobalScope(ShopScope::class)->whereKey($this->websiteId)->where('status', ShopWebsite::PUBLISHING)
            ->update(['status' => ShopWebsite::FAILED, 'error' => __('Publishing stopped half-way. Try again.')]);
    }
}
