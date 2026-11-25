<?php

namespace App\Http\Controllers;

use App\Models\ProductVariant;
use App\Models\StockLink;
use App\Models\StockMovement;
use App\Models\ChannelListing;
use App\Services\Stock\PricePusher;
use App\Services\Stock\StockLinker;
use App\Services\Stock\StockPusher;
use App\Services\Stock\StockReconciler;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class StockController extends Controller
{
    public function __construct(
        protected StockService $stock,
        protected StockLinker $linker,
        protected StockPusher $pusher,
        protected StockReconciler $reconciler,
        protected PricePusher $prices,
    ) {
    }

    /** Variantes del catálogo maestro cuyo stock se controla. */
    public static function variantsQuery()
    {
        return ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('source', 'catalogo')->where('status', '!=', 'archived'));
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $threshold = (int) config('stock.low_threshold');

        $variants = self::variantsQuery()
            ->with(['product', 'listings' => fn ($l) => $l->whereIn('platform', ['mercadolibre', 'falabella', 'site'])->orderBy('platform')])
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q) {
                $w->where('sku', 'like', "%{$q}%")->orWhere('size', 'like', "%{$q}%")->orWhere('color', 'like', "%{$q}%")
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$q}%"));
            }))
            ->when($request->boolean('low'), fn ($query) => $query->where('stock', '<=', $threshold))
            ->orderBy('stock')
            ->orderBy('product_id')
            ->orderBy('sort_order')
            ->paginate(40)
            ->withQueryString();

        $unlinked = $this->linker->unlinked();

        return Inertia::render('Stock/Index', [
            'variants' => $variants->through(fn (ProductVariant $v) => [
                'id' => $v->id,
                'product' => $v->product->name,
                'size' => $v->size,
                'color' => $v->color !== '' ? $v->color : null,
                'sku' => $v->sku,
                'stock' => (int) $v->stock,
                'sale_price' => (int) round($v->sale_price),
                'cost_price' => $v->cost_price !== null ? (int) round($v->cost_price) : null,
                'available' => $this->stock->available($v),
                'low' => $v->stock <= $threshold,
                'listings' => $v->listings->where('platform', '!=', 'site')->map(fn ($l) => [
                    'id' => $l->id,
                    'platform' => $l->platform,
                    'status' => $l->status,
                    'external_id' => $l->external_id,
                    'url' => $l->external_url,
                    'synced_stock' => $l->synced_stock,
                    'synced_at' => $l->stock_synced_at?->toIso8601String(),
                    'error' => $l->stock_error,
                    'reported_stock' => $l->reported_stock,
                    'reported_at' => $l->reported_at?->toIso8601String(),
                    'price' => $l->price,
                    'desired_price' => $this->prices->desired($l->setRelation('variant', $v)),
                    'synced_price' => $l->synced_price,
                    'price_synced_at' => $l->price_synced_at?->toIso8601String(),
                    'price_error' => $l->price_error,
                    'price_held' => $l->price_held,
                ])->values(),
            ]),
            'summary' => [
                'variants' => self::variantsQuery()->count(),
                'low' => self::variantsQuery()->where('stock', '<=', $threshold)->count(),
                'out' => self::variantsQuery()->where('stock', '<=', 0)->count(),
                'unlinked' => count($unlinked),
                'pending_push' => $this->pusher->pending()->count(),
                'pending_prices' => $this->prices->pending()->count(),
                'held_prices' => ChannelListing::where('price_held', true)->count(),
                'threshold' => $threshold,
                'buffer' => (int) config('stock.safety_buffer'),
            ],
            'unlinked' => array_slice($unlinked, 0, 100),
            'variantOptions' => self::variantsQuery()->with('product')->orderBy('product_id')->orderBy('sort_order')->limit(500)->get()
                ->map(fn ($v) => ['id' => $v->id, 'label' => trim($v->product->name . ' · ' . implode(' / ', array_filter([$v->size, $v->color])) . ($v->sku ? " ({$v->sku})" : ''))])->values(),
            'filters' => ['q' => $q, 'low' => $request->boolean('low')],
        ]);
    }

    public function adjust(Request $request, ProductVariant $variant)
    {
        $this->ensureCatalog($variant);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['delta', 'set'])],
            'value' => ['required', 'integer', 'min:-100000', 'max:100000'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        if ($data['mode'] === 'set') {
            $movement = $this->stock->set($variant, (int) $data['value'], $data['note'] ?? null, $request->user()?->id);
        } elseif ((int) $data['value'] === 0) {
            return back()->withErrors(['value' => 'Indica cuántas unidades sumar o restar.']);
        } else {
            $movement = $this->stock->adjust($variant, (int) $data['value'], 'manual', null, $data['note'] ?? null, $request->user()?->id);
        }

        return back()->with('success', $movement ? "Stock actualizado: {$variant->fresh()->stock} unidades." : 'El stock ya tenía ese valor.');
    }

    /**
     * Cambia los precios de una variante: `site` es el precio del sitio (catálogo) y `channels.{plataforma}` el
     * propio de cada plataforma (vacío = igual al sitio). Los envía a los canales la próxima pasada de price:push.
     */
    public function prices(Request $request, ProductVariant $variant)
    {
        $this->ensureCatalog($variant);

        $data = $request->validate([
            'site' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'channels' => ['nullable', 'array'],
            'channels.mercadolibre' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'channels.falabella' => ['nullable', 'integer', 'min:1', 'max:100000000'],
        ]);

        if (!empty($data['site'])) {
            $variant->update(['sale_price' => $data['site']]);
        }

        foreach (['mercadolibre', 'falabella'] as $platform) {
            if (!array_key_exists($platform, $data['channels'] ?? [])) {
                continue;
            }
            // Un cambio nuevo necesita su propia confirmación si es grande.
            ChannelListing::where(['variant_id' => $variant->id, 'platform' => $platform])->update([
                'price' => $data['channels'][$platform], 'price_error' => null, 'price_held' => false, 'price_confirmed' => false,
            ]);
        }
        // Si cambió el precio del sitio, las publicaciones que lo siguen también cambian: se reevalúan.
        if (!empty($data['site'])) {
            ChannelListing::where('variant_id', $variant->id)->whereNull('price')->update(['price_error' => null, 'price_held' => false, 'price_confirmed' => false]);
        }

        return back()->with('success', 'Precios guardados: se enviarán a las plataformas en los próximos minutos.');
    }

    /** Autoriza un cambio de precio grande que quedó retenido. */
    public function confirmPrice(ChannelListing $listing)
    {
        abort_unless($listing->price_held, 422, 'Ese precio no está esperando confirmación.');

        $listing->update(['price_confirmed' => true, 'price_held' => false]);
        $this->prices->run(null, false, collect([$listing->load('variant')]));
        $listing->refresh();

        return back()->with('success', $listing->price_error ? 'No se pudo enviar: ' . $listing->price_error : 'Precio confirmado y enviado.');
    }

    public function pushPrices()
    {
        $r = $this->prices->run((int) config('price.manual_push_limit'));

        return back()->with('success', sprintf(
            'Precios enviados: Mercado Libre %d (%d con error, %d retenidos) · Falabella %d (%d con error, %d retenidos).',
            $r['mercadolibre']['pushed'], $r['mercadolibre']['failed'], $r['mercadolibre']['held'],
            $r['falabella']['pushed'], $r['falabella']['failed'], $r['falabella']['held']
        ));
    }

    public function movements(ProductVariant $variant): JsonResponse
    {
        $this->ensureCatalog($variant);

        return response()->json(['data' => StockMovement::where('variant_id', $variant->id)->with('user:id,name')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'delta' => $m->delta,
                'stock_after' => $m->stock_after,
                'reason' => $m->reason,
                'note' => $m->note,
                'oversold' => $m->meta['oversold'] ?? null,
                'user' => $m->user?->name,
                'at' => $m->created_at?->toIso8601String(),
            ])]);
    }

    /** Pregunta a los canales cuánto stock tienen realmente esta variante. */
    public function check(ProductVariant $variant): JsonResponse
    {
        $this->ensureCatalog($variant);

        return response()->json(['data' => $this->reconciler->check($variant)]);
    }

    public function push()
    {
        $r = $this->pusher->run((int) config('stock.manual_push_limit'));

        return back()->with('success', sprintf(
            'Stock enviado: Mercado Libre %d (%d con error) · Falabella %d (%d con error%s).',
            $r['mercadolibre']['pushed'], $r['mercadolibre']['failed'], $r['falabella']['pushed'], $r['falabella']['failed'],
            $r['falabella']['waiting'] ? ', ' . $r['falabella']['waiting'] . ' esperando el límite de Falabella' : ''
        ));
    }

    /** Enlaza lo vendido en un canal con una variante (o lo ignora si variant_id viene vacío). */
    public function link(Request $request)
    {
        $data = $request->validate([
            'platform' => ['required', Rule::in(['mercadolibre', 'falabella', 'paris', 'woocommerce', 'presencial'])],
            'external_id' => ['required', 'string', 'max:100'],
            'size' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:60'],
            'variant_id' => ['nullable', 'integer'],
        ]);

        if (!empty($data['variant_id'])) {
            abort_unless(self::variantsQuery()->whereKey($data['variant_id'])->exists(), 422, 'Esa variante no es del catálogo maestro.');
        }

        $this->linker->link($data['platform'], $data['external_id'], (string) ($data['size'] ?? ''), (string) ($data['color'] ?? ''), $data['variant_id'] ?? null);

        return back()->with('success', empty($data['variant_id']) ? 'Producto ignorado: no tocará el stock.' : 'Enlazado: sus próximas ventas descontarán de esa variante.');
    }

    public function autoLink()
    {
        $n = $this->linker->autoLinkBySku();

        return back()->with('success', $n ? "{$n} producto(s) enlazado(s) por SKU." : 'No hubo coincidencias nuevas por SKU.');
    }

    protected function ensureCatalog(ProductVariant $variant): void
    {
        abort_unless(self::variantsQuery()->whereKey($variant->id)->exists(), 404);
    }
}
