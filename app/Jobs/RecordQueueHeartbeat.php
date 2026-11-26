<?php

namespace App\Jobs;

use App\Services\Health\HealthMonitor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Dispatched by the scheduler every few minutes. When a queue worker runs it, the health page knows the queue works.
 */
class RecordQueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Cache::forever(HealthMonitor::QUEUE_HEARTBEAT, now()->getTimestamp());
    }
}
