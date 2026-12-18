<?php

namespace App\Models;

use App\Enums\WebsiteTemplate;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use App\Services\Website\StorefrontBundle;
use Database\Factories\ShopWebsiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A shop's own website (see the shop_websites migration).
 *
 * @property int $id
 * @property int $shop_id
 * @property string $subdomain
 * @property WebsiteTemplate $template
 * @property array{tagline?: string|null, about?: string|null, show_sold_out?: bool, contacts?: array{instagram?: bool, messenger?: bool, whatsapp?: bool}, follow_name?: bool, look?: array<string, mixed>, hero_photos?: list<array{id: string, product: int|null}>, logo?: array{id: string, tone: string|null}|null, draft?: array<string, mixed>}|null $settings
 * @property string $status
 * @property string $host
 * @property string|null $host_site_id
 * @property string|null $url
 * @property string|null $error
 * @property Carbon|null $published_at
 * @property int|null $published_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'subdomain', 'template', 'settings', 'status', 'host', 'host_site_id', 'url', 'error', 'published_at', 'published_by'])]
class ShopWebsite extends Model
{
    /** @use HasFactory<ShopWebsiteFactory> */
    use BelongsToShop, HasFactory;

    /** Address chosen, never published. */
    public const DRAFT = 'draft';

    public const PUBLISHING = 'publishing';

    public const LIVE = 'live';

    /** The last publish failed; a site published before keeps working. */
    public const FAILED = 'failed';

    /** Taken offline by the owner. */
    public const OFFLINE = 'offline';

    /**
     * What the owner may change on top of the template (Website page → Style), with the values each may take.
     * Mirrors the Look type in resources/js/storefront/themes.ts.
     *
     * @var array<string, list<string|int>|null> null: checked on its own (a color, a font of fonts.json)
     */
    public const LOOK = [
        'accent' => null, // any "#rrggbb"
        'titleFont' => null, // a font of fonts.json (StorefrontBundle::fontIds)
        'titleWeight' => [400, 500, 600, 700, 800],
        'titleCase' => ['normal', 'upper'],
        'titleSpacing' => ['tight', 'normal', 'wide'],
        'bodyFont' => null, // a font of fonts.json
        'textSize' => ['small', 'normal', 'large'],
        'corners' => ['sharp', 'soft', 'round'],
        'photo' => ['3 / 4', '4 / 5', '1 / 1'],
        'cards' => ['bare', 'raised'],
        'hero' => ['editorial', 'kinetic', 'spotlight', 'mosaic', 'showcase', 'statement', 'banner', 'centered'],
        'columns' => [3, 4],
        'theme' => ['auto', 'light', 'dark'],
        // The menu: products in a panel from the top, or the name centred with a menu button.
        'nav' => ['mega', 'centered'],
        // Where the menu slides in from (on phones, and on every screen with the centred bar).
        'menu' => ['left', 'right', 'top'],
        'ctaLabel' => null, // the main button's own words, at most CTA_LABEL_MAX characters
        'ctaStyle' => ['solid', 'outline', 'underline'],
        // Where the main button leads: all products, the newest first, or the items on sale.
        'ctaTarget' => ['shop', 'new', 'sale'],
        // The second button beside it ("On sale"), or none.
        'ctaSecond' => ['sale', 'none'],
    ];

    /** The longest the main button's words may be. */
    public const CTA_LABEL_MAX = 24;

    /** Names that would look official or collide with our own pages. */
    public const RESERVED = ['www', 'app', 'api', 'admin', 'mail', 'shop', 'store', 'businessos', 'netlify', 'support', 'help', 'login', 'test'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'template' => WebsiteTemplate::class,
            'settings' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /**
     * Looks a website up by its address name from a public page, where there is no current shop.
     */
    public static function findPublic(string $subdomain): ?self
    {
        return self::query()->withoutGlobalScope(ShopScope::class)->where('subdomain', mb_strtolower($subdomain))->first();
    }

    /**
     * Whether buyers can see it: published once and not taken offline (a failed re-publish keeps the old one up).
     */
    public function isPublic(): bool
    {
        return $this->published_at !== null && $this->status !== self::OFFLINE;
    }

    public function tagline(): ?string
    {
        return self::text($this->settings['words']['tagline'] ?? $this->settings['tagline'] ?? null);
    }

    public function about(): ?string
    {
        return self::text($this->settings['words']['about'] ?? $this->settings['about'] ?? null);
    }

    public function showsSoldOut(): bool
    {
        return (bool) ($this->settings['show_sold_out'] ?? true);
    }

    /**
     * The owner's touches on top of the template: only the ones set, and only valid values (anything else follows the
     * template).
     *
     * @return array{accent?: string, titleFont?: string, titleWeight?: int, titleCase?: string, titleSpacing?: string, bodyFont?: string, textSize?: string, corners?: string, photo?: string, cards?: string, hero?: string, columns?: int, theme?: string, nav?: string, menu?: string, ctaLabel?: string, ctaStyle?: string, ctaTarget?: string, ctaSecond?: string}
     */
    public function look(): array
    {
        return self::cleanLook($this->settings['look'] ?? []);
    }

    /**
     * @return array<string, string|int>
     */
    public static function cleanLook(mixed $look): array
    {
        $clean = [];

        foreach (is_array($look) ? $look : [] as $key => $value) {
            if (! array_key_exists($key, self::LOOK) || $value === null || $value === '') {
                continue;
            }

            if ($key === 'accent') {
                if (is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) === 1) {
                    $clean[$key] = mb_strtolower($value);
                }

                continue;
            }

            if ($key === 'ctaLabel') {
                $label = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : '';

                if ($label !== '') {
                    $clean[$key] = mb_substr($label, 0, self::CTA_LABEL_MAX);
                }

                continue;
            }

            if ($key === 'titleFont' || $key === 'bodyFont') {
                if (is_string($value) && in_array($value, StorefrontBundle::fontIds(), true)) {
                    $clean[$key] = $value;
                }

                continue;
            }

            $match = array_values(array_filter(self::LOOK[$key], fn (string|int $option): bool => (string) $option === (string) $value));

            if ($match !== []) {
                $clean[$key] = $match[0];
            }
        }

        return $clean;
    }

    /**
     * Whether the address changes with the shop's name (on until the owner turns it off on the address page).
     */
    public function followsShopName(): bool
    {
        return (bool) ($this->settings['follow_name'] ?? true);
    }

    /**
     * Whether the "Order on …" button for a channel is shown (all are on until the owner turns one off).
     */
    public function offersContact(string $channel): bool
    {
        return (bool) ($this->settings['contacts'][$channel] ?? true);
    }

    /**
     * The shop's logo (null: the website writes the shop's name).
     *
     * @return array{id: string, tone: string|null}|null
     */
    public function logo(): ?array
    {
        $logo = $this->settings['logo'] ?? null;

        return is_array($logo) && is_string($logo['id'] ?? null) ? ['id' => $logo['id'], 'tone' => is_string($logo['tone'] ?? null) ? $logo['tone'] : null] : null;
    }

    /**
     * The photos the owner chose for the top of the home page, in order (none: the hero uses product photos).
     *
     * @return list<array{id: string, product: int|null}>
     */
    public function heroPhotos(): array
    {
        return array_values(array_filter(
            is_array($this->settings['hero_photos'] ?? null) ? $this->settings['hero_photos'] : [],
            fn (mixed $photo): bool => is_array($photo) && is_string($photo['id'] ?? null),
        ));
    }

    /**
     * The editor's unsaved changes, kept when the owner left without saving (null: none, or one for a template that no
     * longer exists).
     *
     * @return array{template: string, look?: array<string, mixed>, tagline?: string|null, about?: string|null, show_sold_out?: bool, contacts?: array<string, bool>, saved_at: Carbon}|null
     */
    public function draft(): ?array
    {
        $draft = $this->settings['draft'] ?? null;

        if (! is_array($draft) || WebsiteTemplate::tryFrom((string) ($draft['template'] ?? '')) === null) {
            return null;
        }

        return [...$draft, 'saved_at' => Carbon::parse($draft['saved_at'] ?? $this->updated_at)];
    }

    public function forgetDraft(): void
    {
        if (array_key_exists('draft', $this->settings ?? [])) {
            $this->update(['settings' => array_diff_key($this->settings, ['draft' => true])]);
        }
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
