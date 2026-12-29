<?php

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\MercadoLibreAuthController;
use App\Http\Controllers\WebpayController;
use App\Http\Controllers\MlPdfsController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductsController;
use App\Http\Controllers\PublisherController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RentabilidadController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SiteAdminController;
use App\Http\Controllers\StockController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return redirect()->route('dashboard');
});

Route::get('/dashboard', function () {
    $today = now()->startOfDay();
    $week = now()->startOfWeek();

    $latestMlPdfs = \App\Models\MlPdf::query()
        ->with('order')
        ->orderByDesc('downloaded_at')
        ->limit(10)
        ->get()
        ->map(function ($pdf) {
            return [
                'id' => $pdf->id,
                'platform_shipment_id' => $pdf->platform_shipment_id,
                'logistic_type' => $pdf->logistic_type,
                'shipment_status' => $pdf->shipment_status,
                'shipment_substatus' => $pdf->shipment_substatus,
                'downloaded_at' => optional($pdf->downloaded_at)->toDateTimeString(),
                'order' => $pdf->order ? [
                    'id' => $pdf->order->id,
                    'platform' => $pdf->order->platform,
                    'platform_order_id' => $pdf->order->platform_order_id,
                ] : null,
            ];
        });

    $days = collect();
    for ($i = 6; $i >= 0; $i--) {
        $days->push(now()->subDays($i)->format('Y-m-d'));
    }

    $orderSeries = \App\Models\Order::counted()
        ->selectRaw('DATE(ordered_at) as date, COUNT(*) as orders, SUM(' . \App\Models\Order::EFFECTIVE_TOTAL_SQL . ') as sales')
        ->where('ordered_at', '>=', now()->subDays(6)->startOfDay())
        ->groupBy('date')
        ->orderBy('date')
        ->get()
        ->keyBy('date');

    $chart = $days->map(function ($date) use ($orderSeries) {
        $row = $orderSeries->get($date);
        return [
            'date' => $date,
            'orders' => (int) ($row->orders ?? 0),
            'sales' => (float) ($row->sales ?? 0),
        ];
    });

    return Inertia::render('Dashboard', [
        'stats' => [
            'orders_today' => \App\Models\Order::counted()->where('ordered_at', '>=', $today)->count(),
            'orders_week' => \App\Models\Order::counted()->where('ordered_at', '>=', $week)->count(),
            'sales_today' => (float) \App\Models\Order::counted()->where('ordered_at', '>=', $today)->sum(\Illuminate\Support\Facades\DB::raw(\App\Models\Order::EFFECTIVE_TOTAL_SQL)),
            'sales_week' => (float) \App\Models\Order::counted()->where('ordered_at', '>=', $week)->sum(\Illuminate\Support\Facades\DB::raw(\App\Models\Order::EFFECTIVE_TOTAL_SQL)),
            'low_stock' => \App\Http\Controllers\StockController::variantsQuery()->whereHas('product', fn ($p) => $p->where('status', 'active'))->where('stock', '<=', config('stock.low_threshold'))->count()
                + \App\Models\Product::where('source', '!=', 'catalogo')->whereNotNull('stock')->where('stock', '<=', 5)->count(),
        ],
        'chart' => $chart,
        'mlPdfs' => [
            'total' => \App\Models\MlPdf::count(),
            'counts' => [
                'flex' => \App\Models\MlPdf::where('logistic_type', 'self_service')->count(),
                'ml' => \App\Models\MlPdf::where(function ($q) {
                    $q->whereNull('logistic_type')
                      ->orWhere('logistic_type', '!=', 'self_service');
                })->count(),
            ],
            'items' => $latestMlPdfs,
        ],
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');

Route::get('/ml/callback', [MercadoLibreAuthController::class, 'callback']);

// Webpay Plus (Transbank): públicas, sin login. La vuelta del cliente llega por GET o POST desde otro dominio.
Route::match(['get', 'post'], '/webpay/return', [WebpayController::class, 'back'])->name('webpay.return')->middleware('throttle:120,1');

Route::middleware('auth')->group(function () {
    Route::get('/products', [ProductsController::class, 'index'])->name('products.index');
    Route::get('/orders', [OrdersController::class, 'index'])->name('orders.index');
    Route::post('/orders/sync', [OrdersController::class, 'sync'])->name('orders.sync');
    Route::patch('/orders/{order}/fulfillment', [OrdersController::class, 'updateFulfillment'])->name('orders.updateFulfillment');
    Route::patch('/orders/{order}/web', [OrdersController::class, 'updateWeb'])->name('orders.updateWeb');
    Route::post('/orders/{order}/webpay/refund', [OrdersController::class, 'refundWebpay'])->middleware(['can:manage-site', 'throttle:10,1'])->name('orders.webpay.refund');
    Route::post('/orders/{order}/falabella/confirm', [OrdersController::class, 'confirmFalabella'])->middleware('throttle:20,1')->name('orders.falabella.confirm');
    Route::patch('/orders/{order}/status', [OrdersController::class, 'updateStatus'])->name('orders.updateStatus');
    Route::get('/rentabilidad', [RentabilidadController::class, 'index'])->name('rentabilidad.index');
    Route::patch('/variants/{variant}/cost', [RentabilidadController::class, 'updateCost'])->name('variants.updateCost');
    Route::get('/ml-pdfs/{mlPdf}/download', [MlPdfsController::class, 'download'])->name('mlpdfs.download');
    Route::get('/reclamos', [\App\Http\Controllers\ClaimsController::class, 'index'])->name('claims.index');
    Route::get('/facturacion', [\App\Http\Controllers\FacturacionController::class, 'index'])->name('facturacion.index');
    Route::post('/facturacion/sync', [\App\Http\Controllers\FacturacionController::class, 'sync'])->middleware('throttle:10,1')->name('facturacion.sync');
    Route::get('/facturacion/export', [\App\Http\Controllers\FacturacionController::class, 'export'])->name('facturacion.export');
    Route::get('/reports/inventory', [ReportsController::class, 'inventory'])->name('reports.inventory');

    Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
    Route::post('/pos/checkout', [PosController::class, 'checkout'])->name('pos.checkout');
    Route::post('/pos/products', [PosController::class, 'storeProduct'])->name('pos.products.store');
    Route::post('/pos/products/{product}', [PosController::class, 'updateProduct'])->name('pos.products.update');
    Route::delete('/pos/products/{product}', [PosController::class, 'destroyProduct'])->name('pos.products.destroy');
    Route::post('/pos/products/{product}/variants', [PosController::class, 'storeVariant'])->name('pos.variants.store');
    Route::post('/pos/products/{product}/variants/reorder', [PosController::class, 'reorderVariants'])->name('pos.variants.reorder');
    Route::patch('/pos/variants/{variant}', [PosController::class, 'updateVariant'])->name('pos.variants.update');
    Route::delete('/pos/variants/{variant}', [PosController::class, 'destroyVariant'])->name('pos.variants.destroy');
    // Lo que ve el público (menús, home, páginas y categorías del sitio): solo administradores.
    Route::middleware('can:manage-site')->group(function () {
        Route::get('/sitio-web', [SiteAdminController::class, 'index'])->name('site.index');
        Route::put('/sitio-web/menu', [SiteAdminController::class, 'menu'])->name('site.menu');
        Route::put('/sitio-web/home', [SiteAdminController::class, 'home'])->name('site.home');
        Route::put('/sitio-web/ajustes', [SiteAdminController::class, 'settings'])->name('site.settings');
        Route::post('/sitio-web/imagenes', [SiteAdminController::class, 'image'])->middleware('throttle:30,1')->name('site.image');
        Route::post('/sitio-web/envios', [SiteAdminController::class, 'storeShipping'])->name('site.shipping.store');
        Route::patch('/sitio-web/envios/{method}', [SiteAdminController::class, 'updateShipping'])->name('site.shipping.update');
        Route::delete('/sitio-web/envios/{method}', [SiteAdminController::class, 'destroyShipping'])->name('site.shipping.destroy');
        Route::post('/sitio-web/paginas', [SiteAdminController::class, 'storePage'])->name('site.pages.store');
        Route::patch('/sitio-web/paginas/{page}', [SiteAdminController::class, 'updatePage'])->name('site.pages.update');
        Route::delete('/sitio-web/paginas/{page}', [SiteAdminController::class, 'destroyPage'])->name('site.pages.destroy');

        Route::get('/categorias', [\App\Http\Controllers\CategoriesController::class, 'index'])->name('categories.index');
        Route::post('/categorias', [\App\Http\Controllers\CategoriesController::class, 'store'])->name('categories.store');
        Route::patch('/categorias/{category}', [\App\Http\Controllers\CategoriesController::class, 'update'])->name('categories.update');
        Route::delete('/categorias/{category}', [\App\Http\Controllers\CategoriesController::class, 'destroy'])->name('categories.destroy');
        Route::get('/categorias/{category}/productos', [\App\Http\Controllers\CategoriesController::class, 'products'])->name('categories.products');
        Route::put('/categorias/{category}/productos', [\App\Http\Controllers\CategoriesController::class, 'sortProducts'])->name('categories.products.sort');
    });
    Route::get('/catalogo', [CatalogController::class, 'index'])->name('catalog.index');
    Route::post('/catalogo/products', [CatalogController::class, 'store'])->name('catalog.products.store');
    Route::get('/banco-imagenes', [\App\Http\Controllers\ImageBankController::class, 'index'])->name('images.index');
    Route::get('/banco-imagenes/lista', [\App\Http\Controllers\ImageBankController::class, 'images'])->name('images.list');
    Route::post('/catalogo/products/{product}/images/from-bank', [\App\Http\Controllers\ImageBankController::class, 'attach'])->name('catalog.images.from-bank');
    Route::post('/catalogo/delete-products', [CatalogController::class, 'destroyMany'])->name('catalog.products.destroy-many');
    Route::get('/catalogo/positions', [CatalogController::class, 'positions'])->name('catalog.positions');
    Route::post('/catalogo/positions', [CatalogController::class, 'savePositions'])->name('catalog.positions.save');
    Route::post('/catalogo/products/{product}/duplicate', [CatalogController::class, 'duplicate'])->name('catalog.products.duplicate');
    Route::post('/catalogo/merge-colors', [CatalogController::class, 'mergeColors'])->name('catalog.merge-colors');
    Route::post('/catalogo/products/{product}/colors', [CatalogController::class, 'storeColor'])->name('catalog.colors.store');
    Route::patch('/catalogo/products/{product}/colors', [CatalogController::class, 'colorHex'])->name('catalog.colors.hex');
    Route::patch('/catalogo/products/{product}', [CatalogController::class, 'update'])->name('catalog.products.update');
    Route::patch('/catalogo/products/{product}/status', [CatalogController::class, 'status'])->name('catalog.products.status');
    Route::delete('/catalogo/products/{product}', [CatalogController::class, 'destroy'])->name('catalog.products.destroy');
    Route::post('/catalogo/products/{product}/images', [CatalogController::class, 'storeImages'])->name('catalog.images.store');
    Route::post('/catalogo/products/{product}/images/reorder', [CatalogController::class, 'reorderImages'])->name('catalog.images.reorder');
    Route::patch('/catalogo/images/{image}', [CatalogController::class, 'updateImage'])->name('catalog.images.update');
    Route::delete('/catalogo/images/{image}', [CatalogController::class, 'destroyImage'])->name('catalog.images.destroy');
    Route::post('/catalogo/products/{product}/variants', [CatalogController::class, 'storeVariant'])->name('catalog.variants.store');
    Route::patch('/catalogo/variants/{variant}', [CatalogController::class, 'updateVariant'])->name('catalog.variants.update');
    Route::delete('/catalogo/variants/{variant}', [CatalogController::class, 'destroyVariant'])->name('catalog.variants.destroy');

    Route::get('/stock', [StockController::class, 'index'])->name('stock.index');
    Route::post('/stock/push', [StockController::class, 'push'])->middleware('throttle:10,1')->name('stock.push');
    Route::post('/stock/prices/push', [StockController::class, 'pushPrices'])->middleware('throttle:10,1')->name('stock.prices.push');
    Route::patch('/stock/variants/{variant}/prices', [StockController::class, 'prices'])->name('stock.prices');
    Route::post('/stock/listings/{listing}/price/confirm', [StockController::class, 'confirmPrice'])->name('stock.prices.confirm');
    Route::post('/stock/links', [StockController::class, 'link'])->name('stock.links.store');
    Route::post('/stock/links/auto', [StockController::class, 'autoLink'])->name('stock.links.auto');
    Route::post('/stock/variants/{variant}/adjust', [StockController::class, 'adjust'])->name('stock.adjust');
    Route::get('/stock/variants/{variant}/movements', [StockController::class, 'movements'])->name('stock.movements');
    Route::post('/stock/variants/{variant}/check', [StockController::class, 'check'])->middleware('throttle:30,1')->name('stock.check');

    Route::get('/publicador', [PublisherController::class, 'index'])->name('publisher.index');
    Route::post('/publicador/conversations', [PublisherController::class, 'store'])->name('publisher.store');
    Route::post('/publicador/manual', [PublisherController::class, 'storeManual'])->name('publisher.manual');
    Route::get('/publicador/channels/{channel}/categories', [PublisherController::class, 'categories'])->middleware('throttle:60,1')->name('publisher.categories');
    Route::post('/publicador/conversations/{conversation}/images', [PublisherController::class, 'uploadImages'])->middleware('throttle:30,1')->name('publisher.images.store');
    Route::delete('/publicador/conversations/{conversation}/images', [PublisherController::class, 'removeImage'])->name('publisher.images.destroy');
    Route::get('/publicador/conversations/{conversation}', [PublisherController::class, 'show'])->name('publisher.show');
    Route::delete('/publicador/conversations/{conversation}', [PublisherController::class, 'destroy'])->name('publisher.destroy');
    Route::post('/publicador/conversations/{conversation}/messages', [PublisherController::class, 'send'])->middleware('throttle:30,1')->name('publisher.send');
    Route::patch('/publicador/drafts/{draft}', [PublisherController::class, 'updateDraft'])->name('publisher.drafts.update');
    Route::patch('/publicador/drafts/{draft}/channels', [PublisherController::class, 'channels'])->name('publisher.drafts.channels');
    Route::post('/publicador/drafts/{draft}/approve', [PublisherController::class, 'approve'])->name('publisher.drafts.approve');
    Route::post('/publicador/drafts/{draft}/publish', [PublisherController::class, 'publish'])->middleware('throttle:10,1')->name('publisher.drafts.publish');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});


require __DIR__.'/auth.php';
