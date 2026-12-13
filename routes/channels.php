<?php

use App\Enums\ShopRole;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

/* Shop-wide updates (chats changing): any member of the shop may listen, except a clinic's doctors (no chats). */
Broadcast::channel('shop.{shopId}', function ($user, $shopId) {
    return $user->memberships()->where('shop_id', (int) $shopId)->where('role', '!=', ShopRole::Doctor)->exists();
});
