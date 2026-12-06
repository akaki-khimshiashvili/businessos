<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Services\Shopify\ShopifyApiException;
use Database\Factories\ShopifyStoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The Shopify store a shop imports its products from. The owner approves the BusinessOS app in Shopify once. Shopify's
 * access token lasts an hour; the refresh token (90 days, replaced on every refresh) gets a new one when needed.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $connected_by
 * @property string $domain e.g. nino.myshopify.com
 * @property string $name
 * @property string|null $currency
 * @property string $access_token
 * @property string|null $refresh_token
 * @property Carbon|null $access_token_expires_at
 * @property Carbon|null $refresh_token_expires_at
 * @property string $scopes
 * @property string $status active | importing | error
 * @property string|null $last_error
 * @property Carbon|null $imported_at
 * @property Carbon|null $orders_imported_at When the last 60 days of orders were brought in
 * @property string|null $storefront_url The store's public address, e.g. https://nino.com
 * @property array{created: int, updated: int, failed: int, photos: int}|null $import_summary
 * @property int|null $import_total Products the running import will go through (null when Shopify did not say)
 * @property int $import_done Products the running import has gone through so far
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'connected_by', 'domain', 'name', 'currency', 'access_token', 'refresh_token', 'access_token_expires_at', 'refresh_token_expires_at', 'scopes', 'status', 'last_error', 'imported_at', 'import_summary', 'import_total', 'import_done', 'location_id', 'polled_at', 'stock_checked_at', 'push_new_products', 'orders_imported_at', 'storefront_url'])]
#[Hidden(['access_token', 'refresh_token'])]
class ShopifyStore extends Model
{
    /** @use HasFactory<ShopifyStoreFactory> */
    use BelongsToShop, HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_IMPORTING = 'importing';

    public const STATUS_ERROR = 'error';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'imported_at' => 'datetime',
            'import_summary' => 'array',
            'polled_at' => 'datetime',
            'stock_checked_at' => 'datetime',
            'push_new_products' => 'boolean',
            'orders_imported_at' => 'datetime',
        ];
    }

    /**
     * Whether the Shopify store sells in another currency than the shop's prices are in. Prices, costs and order
     * amounts are then not exchanged (they would be read as the wrong money); products, stock and orders still sync.
     */
    public function currencyMismatch(): bool
    {
        $shop = $this->shop;

        return $this->currency !== null && $shop !== null && strtoupper($this->currency) !== $shop->currency()->value;
    }

    /**
     * Whether the owner approved the given Shopify permission (a write permission also allows reading).
     */
    public function hasScope(string $scope): bool
    {
        $granted = array_map('trim', explode(',', $this->scopes));

        return in_array($scope, $granted, true) || (str_starts_with($scope, 'read_') && in_array('write_'.substr($scope, 5), $granted, true));
    }

    /**
     * Whether orders can be read from Shopify.
     */
    public function canReadOrders(): bool
    {
        return $this->hasScope('read_orders');
    }

    /**
     * Whether the store's own fulfillment orders (how each order ships, and who ships it) can be read.
     */
    public function canReadFulfillmentOrders(): bool
    {
        return $this->hasScope('read_merchant_managed_fulfillment_orders');
    }

    /**
     * Whether orders can be fulfilled and cancelled in Shopify from here.
     */
    public function canWriteOrders(): bool
    {
        return $this->hasScope('write_orders') && $this->hasScope('write_merchant_managed_fulfillment_orders');
    }

    /**
     * The store's public address: what Shopify says it is, else the myshopify.com one.
     */
    public function publicUrl(): string
    {
        return rtrim(filled($this->storefront_url) ? $this->storefront_url : "https://{$this->domain}", '/');
    }

    /**
     * Shows the store as broken on Connected accounts, with the reason (an expired login gets a plain sentence).
     */
    public function markFailed(ShopifyApiException $exception): void
    {
        $this->update([
            'status' => self::STATUS_ERROR,
            'last_error' => $exception->isUnauthorized() ? __('Shopify login expired. Connect again.') : mb_strimwidth($exception->getMessage(), 0, 250, '…'),
        ]);
    }
}
