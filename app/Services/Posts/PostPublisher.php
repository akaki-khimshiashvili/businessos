<?php

namespace App\Services\Posts;

use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Channels\MetaApiException;
use App\Services\Channels\MetaClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends a post to each of its accounts that is still waiting, and notes how it went on each: published with its link,
 * or failed with Meta's reason. One account failing never stops the others.
 */
class PostPublisher
{
    public function __construct(private MetaClient $meta, private PostPhotos $photos) {}

    public function publish(Post $post): void
    {
        $urls = $this->photos->publicUrls($post);

        foreach ($post->targets()->where('status', PostTarget::PENDING)->with('channelConnection')->get() as $target) {
            $this->publishTo($target, $post, $urls);
        }

        $post->settle();
    }

    /**
     * @param  list<string>  $urls
     */
    private function publishTo(PostTarget $target, Post $post, array $urls): void
    {
        $connection = $target->channelConnection;

        if ($connection === null || ! $connection->isActive()) {
            $target->update(['status' => PostTarget::FAILED, 'error' => __('The account is not connected any more. Connect it again on Connected accounts.')]);

            return;
        }

        try {
            $result = $connection->is_demo
                ? ['id' => 'demo-'.Str::uuid()->toString(), 'permalink' => null]
                : $this->meta->publishPhotos($connection, $urls, $post->caption);
        } catch (MetaApiException $exception) {
            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            Log::warning('A post was not published', ['post' => $post->id, 'account' => $connection->id, 'error' => $exception->getMessage()]);
            $target->update(['status' => PostTarget::FAILED, 'error' => mb_strimwidth($exception->getMessage(), 0, 500, '…')]);

            return;
        }

        $target->update([
            'status' => PostTarget::PUBLISHED,
            'external_id' => $result['id'],
            'permalink' => $result['permalink'],
            'error' => null,
            'published_at' => now(),
        ]);
    }
}
