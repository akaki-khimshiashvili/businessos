<?php

namespace App\Console\Commands;

use App\Jobs\PublishPost;
use App\Models\Post;
use App\Models\Scopes\ShopScope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('posts:publish-due')]
#[Description('Publish the scheduled Instagram / Facebook posts whose time has come')]
class PublishDuePosts extends Command
{
    public function handle(): int
    {
        $due = Post::withoutGlobalScope(ShopScope::class)
            ->where('status', Post::SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->pluck('id');

        foreach ($due as $id) {
            // Marked first, so the next run (a minute later) does not queue it again.
            Post::withoutGlobalScope(ShopScope::class)->whereKey($id)->where('status', Post::SCHEDULED)->update(['status' => Post::PUBLISHING]);
            PublishPost::dispatch($id);
        }

        $this->components->info("Queued {$due->count()} post(s).");

        return self::SUCCESS;
    }
}
