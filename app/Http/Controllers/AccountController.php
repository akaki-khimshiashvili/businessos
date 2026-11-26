<?php

namespace App\Http\Controllers;

use App\Enums\ShopRole;
use App\Http\Requests\Settings\ConfirmPasswordRequest;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Services\Account\ShopData;
use App\Services\Auth\SessionTerminator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Deleting your own account (the right to erasure). Shops you own are deleted with it; from shops where you are staff
 * you are simply removed. Confirmed with your password; cannot be undone.
 */
class AccountController extends Controller
{
    public function destroy(ConfirmPasswordRequest $request, ShopData $shops, SessionTerminator $sessions): RedirectResponse
    {
        $user = $request->user();

        $ownedShopIds = ShopMember::query()->where('user_id', $user->id)->where('role', ShopRole::Owner)->pluck('shop_id');

        foreach (Shop::query()->whereIn('id', $ownedShopIds)->get() as $shop) {
            $shops->erase($shop);
        }

        $sessions->terminateAll($user);
        Auth::guard('web')->logout();
        DB::transaction(fn () => $user->delete());

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        Inertia::flash('success', __('Your account was deleted.'));

        return redirect()->route('login');
    }
}
