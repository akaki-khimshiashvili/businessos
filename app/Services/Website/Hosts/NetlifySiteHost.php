<?php

namespace App\Services\Website\Hosts;

use App\Models\ShopWebsite;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use ZipArchive;

/**
 * Netlify (free plan): every shop gets its own site at {name}.netlify.app, uploaded as a zip through Netlify's API
 * with a personal access token (NETLIFY_AUTH_TOKEN).
 *
 * On the free plan each published version costs credits (about 20 a month), which is why a change to the products does
 * not publish by itself: the site reads them live from this app. The upload carries them as they were then, with their
 * photos, so the site is complete when this app cannot be reached.
 */
class NetlifySiteHost implements SiteHost
{
    private const API = 'https://api.netlify.com/api/v1';

    /**
     * How every shop site is set up: no "Powered by Netlify" badge (free-plan sites made since August 2026 get it by
     * default) and no Netlify toolbar over the shop's pages. These are the shop's pages, not ours or Netlify's.
     */
    private const SITE_SETTINGS = ['built_with_badge_enabled' => false, 'hud_enabled' => false];

    public function __construct(private string $token) {}

    public function key(): string
    {
        return 'netlify';
    }

    public function addressFor(string $subdomain): string
    {
        return 'https://'.$subdomain.'.netlify.app';
    }

    public function needsFiles(): bool
    {
        return true;
    }

    public function reserve(ShopWebsite $website, string $subdomain): ?string
    {
        $settings = ['name' => $subdomain, ...self::SITE_SETTINGS];
        $response = $this->send(fn (PendingRequest $http): Response => $website->host_site_id !== null && $website->host === $this->key()
            ? $http->patch(self::API.'/sites/'.$website->host_site_id, $settings)
            : $http->post(self::API.'/sites', $settings));

        // Netlify answers 422 when another account (or another shop here) already has the name.
        if ($response->status() === 422) {
            throw SiteHostException::nameTaken();
        }

        if ($response->failed() || ! is_string($response->json('id'))) {
            throw SiteHostException::unavailable('Netlify '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        return $response->json('id');
    }

    public function deploy(ShopWebsite $website, array $files): string
    {
        $siteId = $website->host_site_id ?? $this->reserve($website, $website->subdomain);
        $this->applySettings($siteId);
        $zip = $this->zip($files);

        try {
            // The upload carries the photos, so it gets longer than the other calls.
            $response = $this->send(fn (PendingRequest $http): Response => $http
                ->timeout(150)
                ->withBody((string) file_get_contents($zip), 'application/zip')
                ->post(self::API.'/sites/'.$siteId.'/deploys'));
        } finally {
            @unlink($zip);
        }

        if ($response->failed() || ! is_string($response->json('id'))) {
            throw SiteHostException::unavailable('Netlify deploy '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        $this->waitUntilReady((string) $response->json('id'), (string) $response->json('state'));

        return $this->addressFor($website->subdomain);
    }

    /**
     * Puts the site settings in place again before every upload: sites created before a setting existed (or changed in
     * Netlify's dashboard) are brought back in line. A refusal does not stop publishing; it is only logged.
     */
    private function applySettings(string $siteId): void
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http->patch(self::API.'/sites/'.$siteId, self::SITE_SETTINGS));

        if ($response->failed()) {
            Log::warning('Netlify site settings not applied', ['site' => $siteId, 'status' => $response->status()]);
        }
    }

    /**
     * A zip upload is unpacked by Netlify after it answers; a few seconds later it is live (or failed).
     */
    private function waitUntilReady(string $deployId, string $state): void
    {
        for ($attempt = 0; $attempt < 15 && ! in_array($state, ['ready', 'error'], true); $attempt++) {
            usleep(2_000_000);
            $state = (string) $this->send(fn (PendingRequest $http): Response => $http->get(self::API.'/deploys/'.$deployId))->json('state');
        }

        if ($state === 'error') {
            throw SiteHostException::unavailable('Netlify could not publish deploy '.$deployId);
        }
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            return $call(Http::withToken($this->token)->acceptJson()->timeout(60));
        } catch (ConnectionException $exception) {
            throw SiteHostException::unavailable($exception->getMessage());
        }
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'site');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString(ltrim($name, '/'), $contents);
        }

        $zip->close();

        return $path;
    }
}
