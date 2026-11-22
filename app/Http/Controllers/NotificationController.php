<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Notifications\NotificationPresenter;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The bell: open a notification (marks it read and goes to what it is about) or mark them all read.
 */
class NotificationController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function open(Request $request, string $notification, NotificationPresenter $presenter): RedirectResponse
    {
        /** @var DatabaseNotification $found */
        $found = $this->notificationsOf($request)->whereKey($notification)->firstOrFail();
        $found->markAsRead();

        $item = $presenter->present((string) $found->id, $found->data, $found->read_at, $found->created_at ?? now());

        return redirect()->to($item['url']);
    }

    public function readAll(Request $request): RedirectResponse
    {
        $this->notificationsOf($request)->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    /**
     * Only the signed-in person's notifications, and only from the shop they are working in.
     *
     * @return Builder<DatabaseNotification>
     */
    private function notificationsOf(Request $request): Builder
    {
        /** @var User $user */
        $user = $request->user();

        return $user->notifications()->where('shop_id', $this->currentShop->id())->getQuery();
    }
}
