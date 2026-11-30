<?php

namespace App\Services\Website\Hosts;

use App\Models\ShopWebsite;

/**
 * The website as pages of this app (/s/{name}): used when no outside host is set up, and for trying things locally.
 * Nothing to upload: the pages are drawn from the catalog on every visit.
 */
class LocalSiteHost implements SiteHost
{
    public function key(): string
    {
        return 'local';
    }

    public function addressFor(string $subdomain): string
    {
        return route('storefront.local', ['subdomain' => $subdomain]);
    }

    public function reserve(ShopWebsite $website, string $subdomain): ?string
    {
        return null;
    }

    public function deploy(ShopWebsite $website, array $files): string
    {
        return $this->addressFor($website->subdomain);
    }

    public function needsFiles(): bool
    {
        return false;
    }
}
