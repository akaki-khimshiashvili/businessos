<?php

namespace App\Console\Commands;

use App\Enums\Currency;
use App\Enums\Plan;
use App\Models\AiUsage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What Claude really cost, from the calls AiUsageMeter recorded: by feature and model, per buyer chat, and what a
 * plan's replies would cost at that rate.
 */
#[Signature('ai:usage {--days=30 : How many days back} {--shop= : Only this shop id} {--rate=2.7 : Lari per US dollar}')]
#[Description('Report the real cost of the AI: by feature, per chat, per reply and per plan')]
class ReportAiUsage extends Command
{
    public function handle(): int
    {
        $rate = (float) $this->option('rate');
        $usages = AiUsage::query()
            ->where('created_at', '>=', now()->subDays((int) $this->option('days')))
            ->when($this->option('shop') !== null, fn ($query) => $query->where('shop_id', (int) $this->option('shop')));

        if (! (clone $usages)->exists()) {
            $this->components->info('No Claude calls recorded in this period.');

            return self::SUCCESS;
        }

        $rows = (clone $usages)
            ->select('source', 'model', DB::raw('count(*) as calls'), DB::raw('sum(input_tokens) as input'), DB::raw('sum(cache_write_tokens) as cache_write'),
                DB::raw('sum(cache_read_tokens) as cache_read'), DB::raw('sum(output_tokens) as output'), DB::raw('sum(cost_micro_usd) as cost'), DB::raw('avg(duration_ms) as ms'))
            ->groupBy('source', 'model')
            ->orderByDesc('cost')
            ->toBase()
            ->get();

        $this->table(
            ['Feature', 'Model', 'Calls', 'Input', 'Cache write', 'Cache read', 'Output', 'Cost $', 'Per call $', 'Avg s'],
            $rows->map(fn (object $row): array => [
                $row->source, $row->model, $row->calls, number_format((int) $row->input), number_format((int) $row->cache_write),
                number_format((int) $row->cache_read), number_format((int) $row->output), self::dollars((int) $row->cost),
                self::dollars((int) round($row->cost / max(1, $row->calls))), number_format($row->ms / 1000, 1),
            ])->all(),
        );

        $total = (int) $rows->sum('cost');
        $this->line('Total: $'.self::dollars($total).' ('.number_format($total / 1_000_000 * $rate, 2).' ₾)');

        $chats = (clone $usages)->whereNotNull('chat_conversation_id')
            ->select('chat_conversation_id', DB::raw('count(*) as calls'), DB::raw('sum(cost_micro_usd) as cost'))
            ->groupBy('chat_conversation_id')
            ->toBase()
            ->get();

        // One reply is what a plan counts: all the cost of the buyer chats over the number of answering calls.
        $replyCalls = (clone $usages)->whereNotNull('chat_conversation_id')->where('source', 'ClaudeChatAssistant')->count();

        if ($replyCalls === 0) {
            return self::SUCCESS;
        }

        $perReply = $chats->sum('cost') / $replyCalls;
        $perChat = (int) round($chats->avg('cost'));
        $this->newLine();
        $this->line(sprintf('Buyer chats: %d, %.1f Claude calls each. Cost per chat: average $%s, median $%s, most $%s (%s ₾ on average).',
            $chats->count(), $chats->avg('calls'), self::dollars($perChat), self::dollars((int) $chats->median('cost')),
            self::dollars((int) $chats->max('cost')), number_format($perChat / 1_000_000 * $rate, 3)));
        $this->line(sprintf('Cost per AI reply: average $%s.', self::dollars((int) round($perReply))));

        $this->table(
            ['Plan', 'Price ₾', 'AI replies', 'AI cost if all used ₾', 'Share of price'],
            collect((array) config('businessos.plans'))->map(function (array $plan, string $key) use ($perReply, $rate): array {
                $cost = $plan['ai_replies'] * $perReply / 1_000_000 * $rate;
                // The costs are worked out in lari, so the lari price is the one to compare with.
                $price = (Plan::amountIn($plan['price'], Currency::Gel) ?? 0) / 100;

                return [$key, number_format($price), number_format($plan['ai_replies']), number_format($cost, 1), $price > 0 ? number_format($cost / $price * 100, 1).'%' : '-'];
            })->values()->all(),
        );

        return self::SUCCESS;
    }

    private static function dollars(int $microUsd): string
    {
        return number_format($microUsd / 1_000_000, 4);
    }
}
