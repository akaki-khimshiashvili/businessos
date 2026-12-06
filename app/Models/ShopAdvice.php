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
 * @property list<array{kind: string, title: string, detail: string, steps?: list<string>, impact?: string|null, productId?: int|null}> $items
 * @property string|null $summary Where the shop loses the most sales right now (AI only)
 * @property array{worked: list<array{title: string, evidence: string}>, notWorking: list<array{title: string, evidence: string, fix: string}>, campaigns: list<array<string, mixed>>, contentPlan: list<array<string, mixed>>}|null $report What worked, what did not, ready campaigns and a week of posts (AI only); $items holds the actions
 * @property string $source ai | rules
 * @property string $locale
 * @property Carbon $generated_at
 * @property string|null $ai_month Y-m of ai_used
 * @property int $ai_used Times the AI wrote it in ai_month
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['shop_id', 'items', 'summary', 'report', 'source', 'locale', 'generated_at', 'ai_month', 'ai_used'])]
class ShopAdvice extends Model
{
    use BelongsToShop;

    protected $table = 'shop_advice';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['items' => 'array', 'report' => 'array', 'generated_at' => 'datetime'];
    }
}
