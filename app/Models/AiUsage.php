<?php

namespace App\Models;

use Database\Factories\AiUsageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * One Claude call and what it cost (append-only, recorded by AiUsageMeter). Not scoped to the current shop: it is the
 * platform's own bill, read by the admin and the ai:usage command.
 *
 * @property int $id
 * @property int|null $shop_id
 * @property int|null $chat_conversation_id The buyer chat the call answered, when it was one
 * @property string $source What made the call, e.g. "ClaudeChatAssistant" or "ShopAdvisor"
 * @property string $model
 * @property int $input_tokens Uncached input
 * @property int $cache_write_tokens
 * @property int $cache_read_tokens
 * @property int $output_tokens Including thinking
 * @property int $cost_micro_usd Millionths of a US dollar
 * @property int|null $duration_ms
 * @property Carbon $created_at
 */
#[Fillable(['shop_id', 'chat_conversation_id', 'source', 'model', 'input_tokens', 'cache_write_tokens', 'cache_read_tokens', 'output_tokens', 'cost_micro_usd', 'duration_ms', 'created_at'])]
class AiUsage extends Model
{
    /** @use HasFactory<AiUsageFactory> */
    use HasFactory, Prunable;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_micro_usd' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Kept for two years: enough to compare costs month by month.
     *
     * @return Builder<AiUsage>
     */
    public function prunable(): Builder
    {
        return AiUsage::query()->where('created_at', '<', now()->subYears(2));
    }
}
