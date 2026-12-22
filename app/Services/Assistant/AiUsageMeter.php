<?php

namespace App\Services\Assistant;

use Anthropic\Middleware;
use App\Models\AiUsage;
use App\Support\Redactor;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Records what every Claude call costs: it sits in the Anthropic client's middleware, reads the token usage from each
 * answer and stores it with the shop, the buyer chat (when the call answered one) and the class that made the call.
 * Recording never gets in the way of the call: a failure here is only logged.
 */
class AiUsageMeter implements Middleware
{
    /** The buyer chat being answered right now, set by the assistant around its calls. */
    private ?int $conversationId = null;

    public function __construct(private CurrentShop $currentShop) {}

    public function handle(RequestInterface $request, \Closure $callNext): ResponseInterface
    {
        $started = hrtime(true);
        $response = $callNext($request);

        if ($response->getStatusCode() === 200 && str_ends_with($request->getUri()->getPath(), '/messages')) {
            $this->record($response, (int) ((hrtime(true) - $started) / 1_000_000));
        }

        return $response;
    }

    /**
     * Runs the callback with its Claude calls counted towards the given buyer chat.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function forConversation(int $conversationId, callable $callback): mixed
    {
        $previous = $this->conversationId;
        $this->conversationId = $conversationId;

        try {
            return $callback();
        } finally {
            $this->conversationId = $previous;
        }
    }

    /**
     * What a call with these tokens costs, in millionths of a US dollar (0 for a model without a price).
     */
    public static function cost(string $model, int $input, int $cacheWrite, int $cacheRead, int $output): int
    {
        $prices = config("businessos.ai_prices.{$model}");

        if (! is_array($prices)) {
            return 0;
        }

        // Dollars per million tokens times tokens is exactly millionths of a dollar.
        return (int) round($input * $prices['input'] + $cacheWrite * $prices['cache_write'] + $cacheRead * $prices['cache_read'] + $output * $prices['output']);
    }

    private function record(ResponseInterface $response, int $durationMs): void
    {
        try {
            $body = $response->getBody();

            // Streamed answers cannot be read here without taking them from the caller.
            if (! $body->isSeekable()) {
                return;
            }

            $json = json_decode((string) $body, true);
            $body->rewind();

            if (! is_array($json) || ! is_array($json['usage'] ?? null)) {
                return;
            }

            $usage = $json['usage'];
            $model = (string) ($json['model'] ?? 'unknown');
            $input = (int) ($usage['input_tokens'] ?? 0);
            $cacheWrite = (int) ($usage['cache_creation_input_tokens'] ?? 0);
            $cacheRead = (int) ($usage['cache_read_input_tokens'] ?? 0);
            $output = (int) ($usage['output_tokens'] ?? 0);

            AiUsage::query()->create([
                'shop_id' => $this->currentShop->id(),
                'chat_conversation_id' => $this->conversationId,
                'source' => $this->source(),
                'model' => $model,
                'input_tokens' => $input,
                'cache_write_tokens' => $cacheWrite,
                'cache_read_tokens' => $cacheRead,
                'output_tokens' => $output,
                'cost_micro_usd' => self::cost($model, $input, $cacheWrite, $cacheRead, $output),
                'duration_ms' => $durationMs,
                'created_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Could not record the cost of a Claude call', ['error' => Redactor::scrub($exception->getMessage())]);
        }
    }

    /**
     * The app class that made the call: the first one of ours on the call stack.
     */
    private function source(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
            $class = $frame['class'] ?? '';

            if (str_starts_with($class, 'App\\') && $class !== self::class && ! str_starts_with($class, 'App\\Providers\\')) {
                return class_basename($class);
            }
        }

        return 'other';
    }
}
