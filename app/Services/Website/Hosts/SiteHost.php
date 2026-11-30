<?php

namespace App\Services\Website\Hosts;

use App\Models\ShopWebsite;

/**
 * Where shop websites are hosted. The pages are the same everywhere; hosts differ in the address they give
 * (ninos-butiki.netlify.app, or a page of this app) and in how files get there.
 */
interface SiteHost
{
    /** Stored on the website: netlify | local. */
    public function key(): string;

    /** The public address a name gets on this host. */
    public function addressFor(string $subdomain): string;

    /**
     * Claims the name on the host (or renames the site already there) and returns the host's id for the site.
     *
     * @throws SiteHostException when the name is taken or the host refuses
     */
    public function reserve(ShopWebsite $website, string $subdomain): ?string;

    /**
     * Puts the files online and returns the public address.
     *
     * @param  array<string, string>  $files  path on the site => contents
     *
     * @throws SiteHostException
     */
    public function deploy(ShopWebsite $website, array $files): string;

    /** Whether the host serves files we upload (false: this app draws the pages itself). */
    public function needsFiles(): bool;
}
