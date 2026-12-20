<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

/*
| Shop-wide live updates (a chat or a visit changed): any member of the shop may listen, doctors too, so their calendar
| follows a visit a colleague hands over. The events carry ids only; what a page then shows is still checked per person.
*/
Broadcast::channel('shop.{shopId}', function ($user, $shopId) {
    return $user->memberships()->where('shop_id', (int) $shopId)->exists();
});
