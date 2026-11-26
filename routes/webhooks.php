<?php

use App\Http\Controllers\MetaAccountController;
use App\Http\Controllers\MetaWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Calls from outside services. Loaded without the "web" group: no session, no CSRF, no shop context.
| Each controller verifies its caller itself (Meta: signed with the app secret).
*/

Route::middleware('throttle:600,1')->group(function (): void {
    Route::get('/webhooks/meta', [MetaWebhookController::class, 'verify'])->name('webhooks.meta.verify');
    Route::post('/webhooks/meta', [MetaWebhookController::class, 'receive'])->name('webhooks.meta.receive');
});

/* Meta's account callbacks (signed with the app secret): the app was removed, or its data should be deleted. */
Route::middleware('throttle:60,1')->group(function (): void {
    Route::post('/meta/deauthorize', [MetaAccountController::class, 'deauthorize'])->name('meta.deauthorize');
    Route::post('/meta/data-deletion', [MetaAccountController::class, 'deletion'])->name('meta.data-deletion');
});
