<?php

namespace App\Console\Commands;

use App\Mail\EtiquetaDisponibleMl;
use App\Mail\NuevasOrdenesMl;
use App\Models\MlPdf;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Services\MercadoLibreService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class SyncMercadoLibre extends Command
{
    protected $signature = 'sync:mercadolibre {--offset=0} {--limit=50} {--after= : ISO8601 date to fetch orders from}';
    protected $description = 'Sync orders and labels from Mercado Libre';

    public function handle(MercadoLibreService $ml)
    {
        $sellerId = config('services.mercadolibre.user_id');
        if (!$sellerId) {
            $this->error('MERCADOLIBRE_USER_ID is not set in .env');
            return Command::FAILURE;
        }

        $this->info('Syncing Mercado Libre orders...');
        $offset = (int) $this->option('offset');
        $limit  = (int) $this->option('limit');
        $after  = $this->option('after') ?? now()->subDays(1)->startOfDay()->toIso8601ZuluString();
        $this->info("Fetching orders after: {$after}");

        // Correos pendientes agrupados por pack_id (o por order_id si no hay pack).
        // Estructura: [ packKey => [ 'data' => [...], 'pdf_path' => ..., 'logistic_type' => ... ] ]
        $correosNuevos  = [];
        $ordenesNuevas  = [];
        // Cache de items ya procesados para variantes (evita llamadas repetidas a la API)
        $itemsProcessed = [];

        do {
            $data    = $ml->searchOrders($sellerId, $offset, $limit, $after);
            $results = $data['results'] ?? [];

            foreach ($results as $o) {
                $esNueva = !Order::where('platform', 'mercadolibre')
                    ->where('platform_order_id', (string) $o['id'])
                    ->exists();

                // sale_fee en la API de ML es por unidad — multiplicar por quantity
                $saleFees = collect($o['order_items'] ?? [])->sum(
                    fn ($i) => (float) ($i['sale_fee'] ?? 0) * (int) ($i['quantity'] ?? 1)
                );

                // El shipping_cost real viene del shipment (shipping_option.list_cost)
                // Lo obtenemos antes de guardar la orden para tener el total recibido correcto
                $shipmentIdPre = $o['shipping']['id'] ?? null;
                $shippingCost  = 0;
                $shipmentPre   = null;
                if ($shipmentIdPre) {
                    try {
                        $shipmentPre  = $ml->getShipment($shipmentIdPre);
                        $logisticType = $shipmentPre['logistic_type'] ?? '';
                        // Neto real usando /costs: positivo = costo vendedor, negativo = bonificación Flex
                        $shippingCost = $ml->getShipmentNetCost($shipmentIdPre, $logisticType);
                    } catch (\Throwable $e) {
                        $this->error("No se pudo obtener shipment #{$shipmentIdPre}: " . $e->getMessage());
                    }
                }

                $paidAmount = (float) ($o['paid_amount'] ?? $o['total_amount'] ?? 0);
                $received   = $paidAmount - $saleFees - $shippingCost;

                $order = Order::updateOrCreate(
                    ['platform' => 'mercadolibre', 'platform_order_id' => (string) $o['id']],
                    [
                        'pack_id'         => $o['pack_id'] ?? null,
                        'status'          => $o['status'] ?? null,
                        'total'           => (float) ($o['total_amount'] ?? 0),
                        'shipping_cost'   => $shippingCost,
                        'sale_fees'       => $saleFees,
                        'received_amount' => $received,
                        'refunded_amount' => Order::refundedFromMl($o),
                        'currency'        => $o['currency_id'] ?? 'CLP',
                        'ordered_at'      => isset($o['date_created']) ? Carbon::parse($o['date_created']) : null,
                        'customer_name'   => $o['buyer']['nickname'] ?? null,
                        'customer_email'  => $o['buyer']['email'] ?? null,
                        'raw_json'        => $o,
                    ]
                );

                $order->sales()->delete();
                $itemsParaCorreo = [];

                foreach ($o['order_items'] ?? [] as $item) {
                    $p       = $item['item'] ?? [];
                    $product = null;
                    $variant = null;
                    $size    = $this->extractMlSize($p);
                    $color   = $this->extractMlColor($p);

                    if (!empty($p['id'])) {
                        $product = Product::updateOrCreate(
                            ['source' => 'mercadolibre', 'source_id' => (string) $p['id']],
                            [
                                'sku'         => $p['seller_custom_field'] ?? null,
                                'name'        => $p['title'] ?? 'Sin nombre',
                                'description' => null,
                                'price'       => (float) ($p['price'] ?? 0),
                                'stock'       => null,
                            ]
                        );

                        // Traer todas las tallas del item desde la API (solo una vez por item).
                        if (!isset($itemsProcessed[$p['id']])) {
                            $itemsProcessed[$p['id']] = true;
                            $this->syncMlVariants($ml, $product, $p['id'], (float) ($item['unit_price'] ?? 0));
                        }

                        // Variante correspondiente a esta venta específica.
                        $variant = ProductVariant::where('product_id', $product->id)
                            ->where('size', $size)
                            ->first();
                    }

                    $saleFee = (float) ($item['sale_fee'] ?? 0);

                    Sale::create([
                        'order_id'   => $order->id,
                        'product_id' => $product?->id,
                        'variant_id' => $variant?->id,
                        'size'       => $size,
                        'color'      => $color,
                        'quantity'   => (int) ($item['quantity'] ?? 1),
                        'unit_price' => (float) ($item['unit_price'] ?? 0),
                        'sale_fee'   => $saleFee,
                        'total'      => (float) ($item['unit_price'] ?? 0) * (int) ($item['quantity'] ?? 1),
                    ]);

                    $itemsParaCorreo[] = [
                        'name'       => $p['title'] ?? 'Sin nombre',
                        'size'       => $size,
                        'color'      => $color,
                        'quantity'   => (int) ($item['quantity'] ?? 1),
                        'unit_price' => (float) ($item['unit_price'] ?? 0),
                        'total'      => (float) ($item['unit_price'] ?? 0) * (int) ($item['quantity'] ?? 1),
                    ];
                }

                // Stock maestro: descuenta la orden (o la devuelve si se canceló). Idempotente.
                \App\Services\Stock\StockOrderSync::applySafely($order);

                // --- Envío / etiqueta ---
                $shipmentId   = $shipmentIdPre;
                $logisticType = null;
                $pdfPath      = null;

                if ($shipmentId) {
                    $pdfPath  = "mercadolibre/labels/{$shipmentId}.pdf";
                    // Reutilizar el shipment ya obtenido; si falló antes, intentar de nuevo
                    $shipment = $shipmentPre ?? $ml->getShipment($shipmentId);
                    $logisticType      = $shipment['logistic_type'] ?? null;
                    $shipmentStatus    = $shipment['status'] ?? null;
                    $shipmentSubstatus = $shipment['substatus'] ?? null;

                    if (!Storage::disk('local')->exists($pdfPath)) {
                        try {
                            $pdfBinary = $ml->getShipmentLabel($shipmentId);
                            if ($pdfBinary) {
                                Storage::disk('local')->put($pdfPath, $pdfBinary);
                            }
                        } catch (\Throwable $e) {
                            // No dejar que la falla de UNA etiqueta aborte todo el sync.
                            $this->error("No se pudo descargar etiqueta del shipment #{$shipmentId}: " . $e->getMessage());
                        }
                    }

                    $storedPdfPath = Storage::disk('local')->exists($pdfPath) ? $pdfPath : null;

                    $latestHistory = MlPdf::query()
                        ->where('platform_shipment_id', (string) $shipmentId)
                        ->orderByDesc('id')
                        ->first();

                    // La etiqueta acaba de habilitarse (antes no existía, ahora sí)
                    $etiquetaRecienDisponible = $latestHistory
                        && empty($latestHistory->pdf_path)
                        && !empty($storedPdfPath);

                    $hasStatusChanged = !$latestHistory
                        || $latestHistory->order_id !== $order->id
                        || $latestHistory->logistic_type !== $logisticType
                        || $latestHistory->shipment_status !== $shipmentStatus
                        || $latestHistory->shipment_substatus !== $shipmentSubstatus
                        || $latestHistory->pdf_path !== $storedPdfPath;

                    if ($hasStatusChanged) {
                        MlPdf::create([
                            'order_id'             => $order->id,
                            'platform_shipment_id' => (string) $shipmentId,
                            'logistic_type'        => $logisticType,
                            'shipment_status'      => $shipmentStatus,
                            'shipment_substatus'   => $shipmentSubstatus,
                            'pdf_url'              => null,
                            'pdf_path'             => $storedPdfPath,
                            'downloaded_at'        => $storedPdfPath ? now() : null,
                        ]);
                    }

                    $pdfPath = $storedPdfPath;

                    // La etiqueta se acaba de habilitar en una orden que ya conocíamos
                    if ($etiquetaRecienDisponible && !$esNueva) {
                        try {
                            $this->info("Etiqueta recién disponible para orden #{$o['id']}, enviando correo...");
                            Mail::to(config('mail.orders_to'))
                                ->send(new EtiquetaDisponibleMl([
                                    'order_id'      => $o['id'],
                                    'customer'      => $o['buyer']['nickname'] ?? null,
                                    'logistic_type' => $logisticType,
                                    'pdf_path'      => $pdfPath,
                                ]));
                        } catch (\Throwable $e) {
                            $this->error("No se pudo enviar correo de etiqueta de orden #{$o['id']}: " . $e->getMessage());
                        }
                    }
                }

                // Acumular órdenes nuevas agrupadas por pack_id para enviar un solo correo por compra.
                if ($esNueva) {
                    $packId   = $o['pack_id'] ?? null;
                    $packKey  = $packId ? 'pack_' . $packId : 'order_' . $o['id'];

                    if (!isset($correosNuevos[$packKey])) {
                        $correosNuevos[$packKey] = [
                            'order_id'      => $o['id'],
                            'customer'      => $o['buyer']['nickname'] ?? null,
                            'status'        => $o['status'] ?? null,
                            'logistic_type' => $logisticType,
                            'pdf_path'      => $pdfPath,
                            'items'         => [],
                            'total'         => 0,
                        ];
                    }

                    $correosNuevos[$packKey]['items']  = array_merge($correosNuevos[$packKey]['items'], $itemsParaCorreo);
                    $correosNuevos[$packKey]['total'] += (float) ($o['total_amount'] ?? 0);

                    // Si esta orden tiene etiqueta y la agrupación aún no la tiene, la asignamos.
                    if (!empty($pdfPath) && empty($correosNuevos[$packKey]['pdf_path'])) {
                        $correosNuevos[$packKey]['pdf_path']      = $pdfPath;
                        $correosNuevos[$packKey]['logistic_type'] = $logisticType;
                    }

                    $ordenesNuevas[] = $o['id'];
                }
            }

            $offset += $limit;
        } while (!empty($results));

        // Enviar un correo por pack (o por orden si no hay pack).
        foreach ($correosNuevos as $packKey => $datos) {
            try {
                $this->info("Enviando correo para {$packKey} (" . count($datos['items']) . " ítem(s))...");
                Mail::to(config('mail.orders_to'))->send(new NuevasOrdenesMl([$datos]));
            } catch (\Throwable $e) {
                $this->error("No se pudo enviar correo de {$packKey}: " . $e->getMessage());
            }
        }

        if (!empty($ordenesNuevas)) {
            $this->info('Correo(s) enviado(s). ' . count($ordenesNuevas) . ' orden(es) nueva(s), ' . count($correosNuevos) . ' correo(s).');
        } else {
            $this->info('Sin órdenes nuevas, no se envía correo.');
        }

        $this->info('Mercado Libre sync complete.');
        return Command::SUCCESS;
    }

    /**
     * Llama a /items/{id} y crea una ProductVariant por cada talla única del producto.
     * Ignora el color — el costo se trackea por talla solamente.
     * El cost_price ingresado manualmente nunca se sobrescribe.
     */
    protected function syncMlVariants(MercadoLibreService $ml, Product $product, string $itemId, float $fallbackPrice): void
    {
        try {
            $itemData = $ml->getItem($itemId);
        } catch (\Throwable $e) {
            $this->error("No se pudo obtener variantes del item {$itemId}: " . $e->getMessage());
            return;
        }

        $variations = $itemData['variations'] ?? [];

        if (empty($variations)) {
            // Producto sin variaciones — una sola variante con size null.
            ProductVariant::updateOrCreate(
                ['product_id' => $product->id, 'size' => null],
                [
                    'sku'        => $itemData['seller_custom_field'] ?? null,
                    'sale_price' => (float) ($itemData['price'] ?? $fallbackPrice),
                ]
            );
            return;
        }

        // Extraer tallas únicas de todas las variaciones.
        $tallasVistas = [];
        foreach ($variations as $v) {
            $size  = null;
            $price = (float) ($v['price'] ?? $fallbackPrice);

            foreach ($v['attribute_combinations'] ?? [] as $attr) {
                $id   = strtolower($attr['id'] ?? '');
                $name = strtolower($attr['name'] ?? '');
                if ($id === 'size' || str_contains($name, 'talla') || str_contains($name, 'tamaño')) {
                    $size = ($attr['value_name'] ?? '') ?: null;
                    break;
                }
            }

            // Si no hay atributo de talla, omitir (es solo variación de color).
            if ($size === null) continue;
            if (isset($tallasVistas[$size])) continue;
            $tallasVistas[$size] = true;

            ProductVariant::updateOrCreate(
                ['product_id' => $product->id, 'size' => $size],
                ['sale_price' => $price]
            );
        }

        // Si todas las variaciones eran solo de color (sin talla), crear una sola con size null.
        if (empty($tallasVistas)) {
            ProductVariant::updateOrCreate(
                ['product_id' => $product->id, 'size' => null],
                ['sale_price' => (float) ($itemData['price'] ?? $fallbackPrice)]
            );
        }
    }

    /**
     * Extrae la talla desde los atributos de variación de un ítem de MercadoLibre.
     */
    protected function extractMlSize(array $item): ?string
    {
        foreach ($item['variation_attributes'] ?? [] as $attr) {
            $name = strtolower($attr['name'] ?? '');
            $id   = strtolower($attr['id'] ?? '');
            if (str_contains($name, 'talla') || str_contains($name, 'tamaño')
                || str_contains($id, 'size') || $id === 'size') {
                return ($attr['value_name'] ?? '') ?: null;
            }
        }

        // Si solo hay un atributo de variación, asumimos que es la talla.
        $attrs = $item['variation_attributes'] ?? [];
        if (count($attrs) === 1) {
            return ($attrs[0]['value_name'] ?? '') ?: null;
        }

        return null;
    }

    /**
     * Extrae el color desde los atributos de variación de un ítem de MercadoLibre.
     * Complementa a extractMlSize(): el título del producto suele venir genérico
     * (ej. "Pack Ajuares Bebé 100% Algodón (colores)") y el color real solo está
     * en variation_attributes.
     */
    protected function extractMlColor(array $item): ?string
    {
        foreach ($item['variation_attributes'] ?? [] as $attr) {
            $name = strtolower($attr['name'] ?? '');
            $id   = strtolower($attr['id'] ?? '');
            if ($id === 'color' || str_contains($name, 'color')) {
                return ($attr['value_name'] ?? '') ?: null;
            }
        }

        return null;
    }
}
