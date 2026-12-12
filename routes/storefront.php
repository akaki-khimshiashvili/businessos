<?php

use App\Http\Controllers\StorefrontController;
use Illuminate\Support\Facades\Route;

/*
| Shop websites, public: loaded without the "web" group (no session, cookies or CSRF). The sites themselves live on
| other domains (Netlify) and read the catalog from here; /s/{name} is the site when this app hosts it.
*/

Route::middleware('throttle:240,1')->group(function (): void {
    Route::get('/storefront/{subdomain}/catalog.json', [StorefrontController::class, 'catalog'])->name('storefront.catalog');
    Route::options('/storefront/{subdomain}/catalog.json', [StorefrontController::class, 'preflight']);
    Route::get('/storefront/{subdomain}/images/{product}', [StorefrontController::class, 'image'])->whereNumber('product')->name('storefront.image');
    Route::get('/storefront/{subdomain}/images/{product}/photos/{photo}', [StorefrontController::class, 'photo'])->whereNumber(['product', 'photo'])->name('storefront.photo');
    Route::get('/storefront/{subdomain}/hero/{photo}', [StorefrontController::class, 'heroImage'])->whereUuid('photo')->name('storefront.hero');
    Route::get('/storefront/{subdomain}/categories/{photo}', [StorefrontController::class, 'categoryImage'])->whereUuid('photo')->name('storefront.category');
    Route::get('/storefront/{subdomain}/logo/{logo}', [StorefrontController::class, 'logo'])->whereUuid('logo')->name('storefront.logo');
    Route::post('/storefront/{subdomain}/views', [StorefrontController::class, 'view'])->middleware('throttle:60,1')->name('storefront.views');
    Route::options('/storefront/{subdomain}/views', [StorefrontController::class, 'preflight']);
    Route::get('/s/{subdomain}/{path?}', [StorefrontController::class, 'local'])->where('path', '.*')->name('storefront.local');
});
