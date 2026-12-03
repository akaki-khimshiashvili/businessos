<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The latest "what to do next" advice for the shop (see ShopAdvisor).
 *
 * @property int $id
 * @property int $shop_id
 * @property list<array{kind: string, title: string, detail: string, productId?: int|null}> $items
 * @property string $source ai | rules
 * @property string $locale
 * @property Carbon $generated_at
 * @property string|null $ai_month Y-m of ai_used
 * @property int $ai_used Times the AI wrote it in ai_month
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'items', 'source', 'locale', 'generated_at', 'ai_month', 'ai_used'])]
class ShopAdvice extends Model
{
    use BelongsToShop;

    protected $table = 'shop_advice';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['items' => 'array', 'generated_at' => 'datetime'];
    }
}
