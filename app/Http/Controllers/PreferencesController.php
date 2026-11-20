<?php

namespace App\Http\Controllers;

use App\Http\Requests\Settings\UpdatePreferencesRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cookie;

/**
 * Language and theme. Saved on the account when signed in, otherwise in the session/cookie
 * so the choice also works on the login and registration screens.
 */
class PreferencesController extends Controller
{
    public function update(UpdatePreferencesRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        if ($user !== null) {
            $user->update($validated);
        }

        if (isset($validated['locale'])) {
            $request->session()->put('locale', $validated['locale']);
            Cookie::queue('locale', $validated['locale'], 60 * 24 * 365, httpOnly: false);
        }

        if (isset($validated['theme'])) {
            Cookie::queue('theme', $validated['theme'], 60 * 24 * 365, httpOnly: false);
        }

        return back();
    }
}
