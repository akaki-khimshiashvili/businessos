<?php

namespace App\Jobs;

use App\Services\Channels\ChannelMessageIngestor;
use App\Services\Channels\MetaWebhookParser;
use App\Services\Channels\WebhookHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One verified webhook from Meta, handled off the request so Meta gets its 200 at once (it retries slow endpoints).
 * Safe to run twice: messages already in a chat are skipped.
 */
class ProcessMetaWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(MetaWebhookParser $parser, ChannelMessageIngestor $ingestor, WebhookHealth $health): void
    {
        foreach ($parser->parse($this->payload) as $message) {
            $health->received($message);
            $ingestor->ingest($message);
        }
    }
}
