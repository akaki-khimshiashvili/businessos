<?php

namespace App\Console\Commands;

use App\Enums\ChannelProvider;
use App\Jobs\SyncAccountPosts;
use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('posts:sync-catalog')]
#[Description('Bring every connected Instagram account\'s and Facebook Page\'s newest posts, with the product each shows')]
class SyncPostCatalog extends Command
{
    public function handle(): int
    {
        $ids = ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('is_demo', false)
            ->where('status', ChannelConnection::STATUS_ACTIVE)
            ->whereNot('provider', ChannelProvider::Whatsapp)
            ->pluck('id');

        foreach ($ids as $id) {
            SyncAccountPosts::dispatch($id);
        }

        $this->components->info('Queued '.$ids->count().' account(s).');

        return self::SUCCESS;
    }
}
