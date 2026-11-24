<?php

use App\Http\Controllers\Api\V1\SiteCatalogController;
use Illuminate\Support\Facades\Route;

// API pública (solo lectura) del sitio web nuevo. Contrato en documentacion/api-sitio.md.
Route::prefix('v1')
    ->middleware(['site.token', 'throttle:120,1', 'etag'])
    ->group(function () {
        Route::get('/products', [SiteCatalogController::class, 'index']);
        Route::get('/products/{slug}', [SiteCatalogController::class, 'show']);
        Route::get('/facets', [SiteCatalogController::class, 'facets']);
        Route::get('/sitemap', [SiteCatalogController::class, 'sitemap']);
    });
