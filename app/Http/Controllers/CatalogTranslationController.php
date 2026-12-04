<?php

namespace App\Http\Controllers;

use App\Jobs\TranslateCatalog;
use App\Models\Product;
use App\Services\Catalog\CatalogTranslator;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * English names for products and categories: one translated while the owner types it (the "Translate" button by the
 * English name), or every missing one at once in the background.
 */
class CatalogTranslationController extends Controller
{
    public function __construct(private CurrentShop $currentShop) {}

    public function translate(Request $request, CatalogTranslator $translator): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $texts = $request->validate([
            'texts' => ['required', 'array', 'max:20'],
            'texts.*' => ['required', 'string', 'max:160'],
        ])['texts'];

        if (! $translator->available()) {
            return response()->json(['message' => __('Automatic translation is not set up. Write the English name yourself.')], 503);
        }

        $translations = $translator->translate($texts, $this->currentShop->get());

        return $translations === []
            ? response()->json(['message' => __('The translation did not come through. Try again in a minute.')], 502)
            : response()->json(['translations' => (object) $translations]);
    }

    /**
     * Translates every product and category still without an English name (in the background).
     */
    public function fillMissing(CatalogTranslator $translator): RedirectResponse
    {
        Gate::authorize('create', Product::class);

        if (! $translator->available()) {
            return back()->withErrors(['translate' => __('Automatic translation is not set up. Write the English names yourself.')]);
        }

        TranslateCatalog::dispatch((int) $this->currentShop->id());
        Inertia::flash('success', __('Translating… English names appear within a minute.'));

        return back();
    }
}
