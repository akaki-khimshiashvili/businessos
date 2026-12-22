<?php

use App\Http\Controllers\ClinicSiteBookingController;
use App\Http\Controllers\StorefrontController;
use App\Http\Middleware\StorefrontCors;
use App\Http\Middleware\StorefrontHeaders;
use Illuminate\Support\Facades\Route;

/*
| Shop websites, public: loaded without the "web" group (no session, cookies or CSRF). The sites themselves live on
| other domains (Netlify) and read the catalog from here; /s/{name} is the site when this app hosts it.
*/

Route::middleware([StorefrontHeaders::class, 'throttle:240,1'])->group(function (): void {
    Route::get('/storefront/{subdomain}/catalog.json', [StorefrontController::class, 'catalog'])->name('storefront.catalog');
    Route::options('/storefront/{subdomain}/catalog.json', [StorefrontController::class, 'preflight']);
    Route::get('/storefront/{subdomain}/clinic.html', [StorefrontController::class, 'clinic'])->name('storefront.clinic');
    Route::options('/storefront/{subdomain}/clinic.html', [StorefrontController::class, 'preflight']);
    Route::post('/storefront/{subdomain}/views', [StorefrontController::class, 'view'])->middleware('throttle:60,1')->name('storefront.views');
    Route::options('/storefront/{subdomain}/views', [StorefrontController::class, 'preflight']);
    Route::get('/s/{subdomain}/{path?}', [StorefrontController::class, 'local'])->where('path', '.*')->name('storefront.local');
});

// Photos are streamed through PHP and a page asks for dozens at once, so they have their own, much higher limit.
Route::middleware([StorefrontHeaders::class, 'throttle:storefront-images'])->group(function (): void {
    Route::get('/storefront/{subdomain}/images/{product}', [StorefrontController::class, 'image'])->whereNumber('product')->name('storefront.image');
    Route::get('/storefront/{subdomain}/images/{product}/photos/{photo}', [StorefrontController::class, 'photo'])->whereNumber(['product', 'photo'])->name('storefront.photo');
    Route::get('/storefront/{subdomain}/hero/{photo}', [StorefrontController::class, 'heroImage'])->whereUuid('photo')->name('storefront.hero');
    Route::get('/storefront/{subdomain}/categories/{photo}', [StorefrontController::class, 'categoryImage'])->whereUuid('photo')->name('storefront.category');
    Route::get('/storefront/{subdomain}/logo/{logo}', [StorefrontController::class, 'logo'])->whereUuid('logo')->name('storefront.logo');
});

/*
| A clinic website's booking: the same availability, next-free and booking as /book/{slug}, found by the website's
| address, for pages on other domains (JSON, CORS on every answer, throttles as strict as the booking page's).
*/
Route::prefix('storefront/{subdomain}/booking')->middleware([StorefrontHeaders::class, StorefrontCors::class])->name('storefront.booking.')->controller(ClinicSiteBookingController::class)->group(function (): void {
    Route::get('/', 'config')->middleware('throttle:120,1,site-book-page')->name('config');
    Route::get('/availability', 'siteAvailability')->middleware('throttle:60,1,site-book-times')->name('availability');
    Route::get('/next-free', 'siteNextFree')->middleware('throttle:60,1,site-book-next')->name('next-free');
    Route::post('/appointments', 'siteStore')->middleware('throttle:6,60,site-book-store')->name('store');
    Route::options('/{any?}', [StorefrontController::class, 'preflight'])->where('any', '.*');
});
