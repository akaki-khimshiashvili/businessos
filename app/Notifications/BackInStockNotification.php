<?php

namespace App\Notifications;

use App\Models\ProductVariant;

/**
 * A size or color buyers asked for while it was sold out is back in stock: the team can write to them.
 *
 * Keeps plain values, not the model (see StockAlertNotification).
 */
class BackInStockNotification extends ShopNotification
{
    /** @var array{kind: string, productId: int, productName: string, size: string|null, color: string|null, waiting: int} */
    private array $data;

    public function __construct(ProductVariant $variant, string $productName, int $waiting)
    {
        parent::__construct($variant->shop_id);

        $this->data = [
            'kind' => 'restock',
            'productId' => $variant->product_id,
            'productName' => $productName,
            'size' => $variant->size,
            'color' => $variant->color,
            'waiting' => $waiting,
        ];
    }

    /**
     * @return array{kind: string, productId: int, productName: string, size: string|null, color: string|null, waiting: int}
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
