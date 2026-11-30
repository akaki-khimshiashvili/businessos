<?php

namespace App\Jobs;

use App\Models\Post;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Services\Posts\PostPublisher;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Publishes a post on its accounts in the background (Instagram takes a few seconds to process photos).
 *
 * Tried once: publishing twice would post twice. Accounts that failed show why, and the team can try them again.
 */
class PublishPost implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $postId) {}

    public function uniqueId(): string
    {
        return (string) $this->postId;
    }

    public function handle(PostPublisher $publisher, CurrentShop $currentShop): void
    {
        $post = Post::withoutGlobalScope(ShopScope::class)->find($this->postId);
        $shop = $post !== null ? Shop::query()->find($post->shop_id) : null;

        if ($post === null || $shop === null) {
            return;
        }

        $currentShop->runAs($shop, fn () => $publisher->publish($post));
    }

    /**
     * The worker died or timed out mid-way: what did not go out is marked failed, so it can be tried again.
     */
    public function failed(): void
    {
        $post = Post::withoutGlobalScope(ShopScope::class)->find($this->postId);

        if ($post === null) {
            return;
        }

        $post->targets()->where('status', 'pending')->update(['status' => 'failed', 'error' => __('Publishing stopped half-way. Try again.')]);
        $post->settle();
    }
}
