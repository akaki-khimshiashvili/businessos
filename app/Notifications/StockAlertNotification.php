<?php

namespace App\Notifications;

use App\Models\ProductVariant;

/**
 * A size/color dropped to the low-stock line or sold out.
 *
 * Keeps plain values, not the model: the broadcast runs on the queue, where no shop is selected
 * and shop-owned models refuse to reload.
 */
class StockAlertNotification extends ShopNotification
{
    public const LOW = 'low';

    public const OUT = 'out';

    /** @var array{kind: string, level: string, productId: int, productName: string, size: string|null, color: string|null, quantity: int} */
    private array $data;

    /**
     * @param  self::LOW|self::OUT  $level
     */
    public function __construct(ProductVariant $variant, string $productName, public readonly string $level)
    {
        parent::__construct($variant->shop_id);

        $this->data = [
            'kind' => 'stock',
            'level' => $level,
            'productId' => $variant->product_id,
            'productName' => $productName,
            'size' => $variant->size,
            'color' => $variant->color,
            'quantity' => $variant->stock_qty,
        ];
    }

    /**
     * @return array{kind: string, level: string, productId: int, productName: string, size: string|null, color: string|null, quantity: int}
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
