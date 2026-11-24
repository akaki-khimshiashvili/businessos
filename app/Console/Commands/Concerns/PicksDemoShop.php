<?php

namespace App\Console\Commands\Concerns;

use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * Demo commands deliver into the shop someone is actually looking at: given an id, that shop; otherwise the shop of
 * whoever used the app most recently (so it shows up on their screen), and only then the first shop.
 */
trait PicksDemoShop
{
    protected function demoShop(mixed $shopId): ?Shop
    {
        if ($shopId !== null) {
            return Shop::query()->find($shopId);
        }

        $userId = DB::table('sessions')->whereNotNull('user_id')->orderByDesc('last_activity')->value('user_id');

        $shop = $userId === null ? null : Shop::query()
            ->whereHas('members', fn ($query) => $query->where('user_id', $userId))
            ->oldest('id')
            ->first();

        return $shop ?? Shop::query()->oldest('id')->first();
    }
}
