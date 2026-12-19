<?php

use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerOrderController;
use App\Http\Controllers\Api\V1\MercadoPagoWebhookController;
use App\Http\Controllers\Api\V1\SiteCatalogController;
use App\Http\Controllers\Api\V1\SiteContentController;
use Illuminate\Support\Facades\Route;

// API pública (solo lectura) del sitio web nuevo. Contrato en documentacion/api-sitio.md.
Route::prefix('v1')
    ->middleware(['site.token', 'throttle:120,1', 'etag'])
    ->group(function () {
        Route::get('/products', [SiteCatalogController::class, 'index']);
        Route::get('/products/{slug}', [SiteCatalogController::class, 'show']);
        Route::get('/categories', [SiteCatalogController::class, 'categories']);
        Route::get('/categories/{slug}', [SiteCatalogController::class, 'category']);
        Route::get('/menu', [SiteContentController::class, 'menu']);
        Route::get('/home', [SiteContentController::class, 'home']);
        Route::get('/pages', [SiteContentController::class, 'pages']);
        Route::get('/pages/{slug}', [SiteContentController::class, 'page']);
        Route::get('/facets', [SiteCatalogController::class, 'facets']);
        Route::get('/sitemap', [SiteCatalogController::class, 'sitemap']);
    });

// Cuentas de clientes del sitio. Límite propio (todas las peticiones llegan desde el servidor del sitio)
// y, por dentro, límites por correo y por visitante. Sin ETag ni caché.
Route::prefix('v1/customers')
    ->middleware(['site.token', 'throttle:customers'])
    ->controller(CustomerController::class)
    ->group(function () {
        Route::post('/register', 'register');
        Route::post('/login', 'login');
        Route::post('/logout', 'logout');
        Route::get('/me', 'me');
        Route::patch('/me', 'update');
        Route::delete('/me', 'destroy');
        Route::put('/password', 'password');
        Route::post('/password/forgot', 'forgot');
        Route::post('/password/reset', 'reset');
    });

// Compras del sitio (solo las llama el servidor del sitio).
Route::prefix('v1')
    ->middleware(['site.token', 'throttle:customers'])
    ->group(function () {
        Route::get('/shipping-methods', [CheckoutController::class, 'shippingMethods']);
        Route::get('/payment-methods', [CheckoutController::class, 'paymentMethods']);
        Route::post('/checkout/quote', [CheckoutController::class, 'quote']);
        Route::post('/checkout', [CheckoutController::class, 'store']);
        Route::get('/checkout/{number}', [CheckoutController::class, 'show']);
        Route::post('/checkout/{number}/pay', [CheckoutController::class, 'pay']);
        Route::get('/customers/orders', [CustomerOrderController::class, 'index']);
        Route::get('/customers/orders/{number}', [CustomerOrderController::class, 'show']);
    });

// Público: se autentica con la firma de Mercado Pago.
Route::post('/webhooks/mercadopago', MercadoPagoWebhookController::class)->middleware('throttle:300,1');
