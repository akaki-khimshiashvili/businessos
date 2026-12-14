<?php

use App\Http\Controllers\FlittController;
use App\Http\Controllers\MetaAccountController;
use App\Http\Controllers\MetaWebhookController;
use App\Http\Controllers\ShopifyWebhookController;
use App\Http\Controllers\StatusController;
use Illuminate\Support\Facades\Route;

/*
| Calls from outside services. Loaded without the "web" group: no session, no CSRF, no shop context.
| Each controller verifies its caller itself (Meta: signed with the app secret).
*/

Route::middleware('throttle:600,1')->group(function (): void {
    Route::get('/webhooks/meta', [MetaWebhookController::class, 'verify'])->name('webhooks.meta.verify');
    Route::post('/webhooks/meta', [MetaWebhookController::class, 'receive'])->name('webhooks.meta.receive');
});

/* For an outside uptime monitor: 200 when healthy, 503 when a check fails (secret token, see StatusController). */
Route::get('/status/{token}', StatusController::class)->middleware('throttle:30,1')->name('status');

/* Flitt: payment results for plans and AI reply top-ups (signed with the merchant's secret key). */
Route::middleware('throttle:120,1')->group(function (): void {
    Route::post('/webhooks/flitt', [FlittController::class, 'callback'])->name('webhooks.flitt');
    Route::match(['get', 'post'], '/billing/flitt/return', [FlittController::class, 'return'])->name('billing.flitt.return');
});

/* Meta's account callbacks (signed with the app secret): the app was removed, or its data should be deleted. */
Route::middleware('throttle:60,1')->group(function (): void {
    Route::post('/meta/deauthorize', [MetaAccountController::class, 'deauthorize'])->name('meta.deauthorize');
    Route::post('/meta/data-deletion', [MetaAccountController::class, 'deletion'])->name('meta.data-deletion');
});

/* Shopify: the app was removed from a store, and the mandatory privacy topics (signed with the app secret). */
Route::post('/webhooks/shopify', ShopifyWebhookController::class)->middleware('throttle:600,1')->name('webhooks.shopify');
