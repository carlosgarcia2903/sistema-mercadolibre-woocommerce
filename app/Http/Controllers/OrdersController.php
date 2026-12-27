<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use App\Services\Web\WebpayPayments;
use App\Mail\PedidoEntregadoWooCommerce;
use App\Models\MlPdf;
use App\Models\Order;
use App\Services\FalabellaService;
use App\Services\WooCommerceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;

class OrdersController extends Controller
{
    private const FULFILLMENT_STATUSES = ['pending', 'prepared', 'dispatched'];

    private const INACTIVE_STATUSES = ['cancelled', 'canceled', 'refunded', 'returned', 'failed'];

    public function index(Request $request)
    {
        $tab = $request->query('tab', 'woocommerce');
        $platform = in_array($tab, ['web', 'mercadolibre', 'falabella', 'paris', 'presencial', 'woocommerce'], true) ? $tab : 'woocommerce';
        // Con WooCommerce retirado hay una sola tienda: sus órdenes antiguas se ven junto a las del sitio nuevo.
        $wooRetired = (bool) config('services.woocommerce.retired');
        if ($wooRetired && $platform === 'woocommerce') {
            $tab = $platform = 'web';
        }
        $platforms = $wooRetired && $platform === 'web' ? ['web', 'woocommerce'] : [$platform];

        $filters = [
            'order_id' => trim((string) $request->query('order_id', '')),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'customer' => trim((string) $request->query('customer', '')),
            'status' => (string) $request->query('status', ''),
            'logistic_type' => (string) $request->query('logistic_type', ''),
            'delivery_status' => (string) $request->query('delivery_status', ''),
            'fulfillment' => (string) $request->query('fulfillment', ''),
        ];

        $query = Order::query()->whereIn('platform', $platforms);

        if ($filters['order_id'] !== '') {
            $query->where('platform_order_id', 'like', '%' . $filters['order_id'] . '%');
        }
        if ($filters['date_from'] !== '') {
            $query->whereDate('ordered_at', '>=', $filters['date_from']);
        }
        if ($filters['date_to'] !== '') {
            $query->whereDate('ordered_at', '<=', $filters['date_to']);
        }
        if ($filters['customer'] !== '') {
            $query->where('customer_name', 'like', '%' . $filters['customer'] . '%');
        }
        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if (in_array($filters['fulfillment'], self::FULFILLMENT_STATUSES, true)) {
            // Misma regla que los contadores: las canceladas/reembolsadas no cuentan como trabajo de bodega.
            $query->where('fulfillment_status', $filters['fulfillment'])->counted();
        }

        if ($platform === 'mercadolibre' && $filters['logistic_type'] !== '') {
            if ($filters['logistic_type'] === 'self_service') {
                $query->whereHas('latestMlPdf', fn ($q) => $q->where('logistic_type', 'self_service'));
            } elseif ($filters['logistic_type'] === 'ml') {
                $query->whereHas('latestMlPdf', fn ($q) => $q->whereNull('logistic_type')->orWhere('logistic_type', '!=', 'self_service'));
            }
        }

        if ($platform === 'mercadolibre' && $filters['delivery_status'] !== '') {
            if ($filters['delivery_status'] === 'sin_info') {
                $query->where(function ($q) {
                    $q->whereDoesntHave('latestMlPdf')
                        ->orWhereHas('latestMlPdf', fn ($sq) => $sq->whereNull('shipment_status'));
                });
            } else {
                $query->whereHas('latestMlPdf', fn ($q) => $q->where('shipment_status', $filters['delivery_status']));
            }
        }

        // MercadoLibre: agrupar por pack_id antes de paginar
        if ($platform === 'mercadolibre') {
            $allOrders = $query
                ->with(['sales.product', 'latestMlPdf', 'claims'])
                ->orderByDesc('ordered_at')
                ->get();

            // Agrupar conservando orden cronológico de la primera orden del pack
            $grouped = [];
            foreach ($allOrders as $order) {
                $key = $order->pack_id ? 'pack_' . $order->pack_id : 'single_' . $order->id;
                $grouped[$key][] = $order;
            }

            $packRows = array_map(function (array $packOrders) {
                $first = $packOrders[0];

                $allItems = [];
                foreach ($packOrders as $o) {
                    foreach ($o->sales as $sale) {
                        $allItems[] = [
                            'name'       => $sale->product?->name ?? 'Producto',
                            'size'       => $sale->size,
                            'color'      => $sale->color,
                            'quantity'   => $sale->quantity,
                            'unit_price' => $sale->unit_price,
                            'total'      => $sale->total,
                        ];
                    }
                }

                $totalAmount  = array_sum(array_map(fn ($o) => (float) $o->total, $packOrders));
                $saleFees     = array_sum(array_map(fn ($o) => (float) $o->sale_fees, $packOrders));
                // El shipping_cost se registra en una sola orden del pack; tomamos el máximo
                $shippingCost = max(array_map(fn ($o) => (float) $o->shipping_cost, $packOrders));
                $refunded     = array_sum(array_map(fn ($o) => (float) $o->refunded_amount, $packOrders));
                $received     = max(0, $totalAmount - $saleFees - $shippingCost - $refunded);
                $isPack       = $first->pack_id !== null && count($packOrders) > 1;

                return [
                    'id'                     => $first->id,
                    'pack_id'                => $first->pack_id,
                    'order_ids'              => array_map(fn ($o) => $o->platform_order_id, $packOrders),
                    'platform_order_id'      => $isPack ? (string) $first->pack_id : $first->platform_order_id,
                    'is_pack'                => $isPack,
                    'status'                 => $first->status,
                    'refunded_amount'        => array_sum(array_map(fn ($o) => (float) $o->refunded_amount, $packOrders)),
                    'claims'                 => collect($packOrders)->flatMap(fn ($o) => $o->claims)->unique('id')->map(fn ($c) => $c->present())->values(),
                    'fulfillment_status'     => $first->fulfillment_status ?? 'pending',
                    'fulfillment_updated_at' => $first->fulfillment_updated_at?->toIso8601String(),
                    'pack_order_count'       => count($packOrders),
                    'total'                  => $totalAmount,
                    'sale_fees'              => $saleFees,
                    'shipping_cost'          => $shippingCost,
                    'received_amount'        => $received,
                    'currency'               => $first->currency,
                    'ordered_at'             => $this->orderDate($first),
                    'customer_name'          => $first->customer_name,
                    'raw'                    => null,
                    'delivery_status'        => $first->latestMlPdf?->shipment_status,
                    'delivery_substatus'     => $first->latestMlPdf?->shipment_substatus,
                    'delivery_logistic_type' => $first->latestMlPdf?->logistic_type,
                    'pdf_download_url'       => $first->latestMlPdf?->pdf_path
                        ? route('mlpdfs.download', $first->latestMlPdf)
                        : null,
                    'total_received'         => $received,
                    'items'                  => $allItems,
                ];
            }, array_values($grouped));

            $page   = (int) $request->input('page', 1);
            $perPage = 20;
            $orders = new \Illuminate\Pagination\LengthAwarePaginator(
                array_slice($packRows, ($page - 1) * $perPage, $perPage),
                count($packRows),
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            // WooCommerce, Falabella, Paris y presencial: paginación estándar (sin packs)
            $orders = $query
                ->with(['sales.product', 'latestMlPdf', 'webOrder.webpayTransactions'])
                ->orderByDesc('ordered_at')
                ->paginate(20)
                ->withQueryString()
                ->through(function ($order) {
                    $isMarketplace = $order->platform !== 'woocommerce';

                    return [
                        'platform'               => $order->platform,
                        'id'                     => $order->id,
                        'pack_id'                => null,
                        'order_ids'              => [$order->platform_order_id],
                        'platform_order_id'      => $order->platform_order_id,
                        'is_pack'                => false,
                        'status'                 => $order->status,
                        'refunded_amount'        => (float) $order->refunded_amount,
                        'claims'                 => [],
                        'fulfillment_status'     => $order->fulfillment_status ?? 'pending',
                        'fulfillment_updated_at' => $order->fulfillment_updated_at?->toIso8601String(),
                        'shipping_method'        => $order->platform === 'falabella' ? \App\Support\FalabellaShipping::describe($order->raw_json) : null,
                        'confirmed_at'           => $order->confirmed_at?->toIso8601String(),
                        'confirmed_via'          => $order->confirmed_via,
                        'total'                  => $order->total,
                        'sale_fees'              => $isMarketplace ? (float) $order->sale_fees : 0,
                        'shipping_cost'          => $isMarketplace ? (float) $order->shipping_cost : 0,
                        'received_amount'        => $isMarketplace ? (float) $order->received_amount : null,
                        'currency'               => $order->currency,
                        'ordered_at'             => $this->orderDate($order),
                        'customer_name'          => $order->customer_name,
                        'raw'                    => $order->raw_json,
                        'delivery_status'        => $order->latestMlPdf?->shipment_status,
                        'delivery_substatus'     => $order->latestMlPdf?->shipment_substatus,
                        'delivery_logistic_type' => $order->latestMlPdf?->logistic_type,
                        'pdf_download_url'       => $order->latestMlPdf?->pdf_path
                            ? route('mlpdfs.download', $order->latestMlPdf)
                            : null,
                        'total_received'         => $isMarketplace ? (float) $order->received_amount : null,
                        'web'                    => $order->webOrder ? $order->webOrder->only([
                            'contact_name', 'contact_email', 'contact_phone', 'shipping_method_name', 'is_pickup', 'shipping_charged',
                            'address', 'commune', 'region', 'notes', 'tracking_carrier', 'tracking_number', 'tracking_url',
                            'mp_payment_id', 'payment_gateway', 'payment_status', 'payment_detail', 'review_note',
                            'document_type', 'invoice_rut', 'invoice_business_name', 'invoice_activity', 'invoice_address',
                            'invoice_commune', 'invoice_city', 'invoice_email',
                        ]) + [
                            // Solo un administrador ve el reembolso; null = no hay nada que devolver por aquí.
                            'webpay_refundable' => $order->status === 'paid' && Gate::allows('manage-site') && app(WebpayPayments::class)->paidTransaction($order)
                                ? (int) round($order->total - $order->refunded_amount) : null,
                        ] : null,
                        'items'                  => $order->sales->map(fn ($sale) => [
                            'name'       => $sale->product?->name ?? 'Producto',
                            'size'       => $sale->size,
                            'color'      => $sale->color,
                            'quantity'   => $sale->quantity,
                            'unit_price' => $sale->unit_price,
                            'total'      => $sale->total,
                        ]),
                    ];
                });
        }

        $statusOptions = Order::query()
            ->whereIn('platform', $platforms)
            ->whereNotNull('status')
            ->select('status')
            ->distinct()
            ->orderBy('status')
            ->pluck('status');

        $deliveryStatusOptions = $platform === 'mercadolibre'
            ? MlPdf::query()
                ->whereNotNull('shipment_status')
                ->select('shipment_status')
                ->distinct()
                ->orderBy('shipment_status')
                ->pluck('shipment_status')
            : collect();

        $fulfillmentCounts = Order::query()
            ->whereIn('platform', $platforms)
            ->counted()
            ->selectRaw("fulfillment_status, COUNT(DISTINCT COALESCE(pack_id, CAST(id AS CHAR))) as total")
            ->groupBy('fulfillment_status')
            ->pluck('total', 'fulfillment_status');

        return Inertia::render('Orders/Index', [
            'fulfillmentCounts' => [
                'pending' => (int) ($fulfillmentCounts['pending'] ?? 0),
                'prepared' => (int) ($fulfillmentCounts['prepared'] ?? 0),
                'dispatched' => (int) ($fulfillmentCounts['dispatched'] ?? 0),
            ],
            'tab' => $tab,
            'wooRetired' => $wooRetired,
            'orders' => $orders,
            'filters' => $filters,
            'statusOptions' => $statusOptions,
            'deliveryStatusOptions' => $deliveryStatusOptions,
        ]);
    }

    public function sync(Request $request)
    {
        $platform = $request->input('platform');

        try {
            if ($platform === 'woocommerce' && config('services.woocommerce.retired')) {
                return back()->with('success', 'La tienda WooCommerce está retirada: ya no se sincroniza.');
            } elseif ($platform === 'woocommerce') {
                Artisan::call('sync:woocommerce');
                return back()->with('success', 'Sitio Web sincronizado correctamente.');
            } elseif ($platform === 'mercadolibre') {
                Artisan::call('sync:mercadolibre');
                $output = Artisan::output();

                $emailEnviado = str_contains($output, 'Correo enviado');
                preg_match('/(\d+) orden\(es\) nueva\(s\)/', $output, $matches);
                $cantidadNuevas = $matches[1] ?? 0;

                $mensaje = 'MercadoLibre sincronizado correctamente.';
                if ($emailEnviado && $cantidadNuevas > 0) {
                    $mensaje .= " ✉️ Se encontraron {$cantidadNuevas} orden(es) nueva(s) — correo enviado a " . config('mail.orders_to') . ".";
                } else {
                    $mensaje .= ' Sin órdenes nuevas, no se envió correo.';
                }

                return back()->with('success', $mensaje);
            } elseif ($platform === 'falabella') {
                Artisan::call('sync:falabella');
                $output = Artisan::output();

                preg_match('/(\d+) orden\(es\) nueva\(s\)/', $output, $matches);
                $cantidadNuevas = $matches[1] ?? 0;

                $mensaje = 'Falabella sincronizado correctamente.';
                if ($cantidadNuevas > 0) {
                    $mensaje .= " ✉️ Se encontraron {$cantidadNuevas} orden(es) nueva(s) — correo enviado a " . config('mail.orders_to') . ".";
                } else {
                    $mensaje .= ' Sin órdenes nuevas, no se envió correo.';
                }

                return back()->with('success', $mensaje);
            } elseif ($platform === 'paris') {
                Artisan::call('sync:paris');
                $output = Artisan::output();

                preg_match('/(\d+) orden\(es\) nueva\(s\)/', $output, $matches);
                $cantidadNuevas = $matches[1] ?? 0;

                $mensaje = 'Paris Marketplace sincronizado correctamente.';
                if ($cantidadNuevas > 0) {
                    $mensaje .= " ✉️ Se encontraron {$cantidadNuevas} orden(es) nueva(s) — correo enviado a " . config('mail.orders_to') . ".";
                } else {
                    $mensaje .= ' Sin órdenes nuevas, no se envió correo.';
                }

                return back()->with('success', $mensaje);
            } else {
                return back()->with('error', 'Plataforma inválida.');
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return back()->with('error', 'No se pudo conectar con ' . $platform . '. Verifica que el sitio esté en línea y accesible desde esta red.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Error al sincronizar ' . $platform . ': ' . $e->getMessage());
        }

        return back()->with('success', 'Sincronización completada.');
    }

    public function updateStatus(Request $request, Order $order, WooCommerceService $wc)
    {
        $request->validate(['status' => 'required|string']);

        if ($order->platform !== 'woocommerce') {
            return response()->json(['error' => 'Solo se pueden actualizar órdenes del Sitio Web.'], 422);
        }

        $newStatus = $request->input('status');
        $previousStatus = $order->status;

        if (!config('services.woocommerce.retired')) {
            try {
                $wc->updateOrderStatus($order->platform_order_id, $newStatus);
            } catch (\Throwable $e) {
                return response()->json(['error' => 'No se pudo actualizar en el Sitio Web: ' . $e->getMessage()], 500);
            }
        }

        $order->update(['status' => $newStatus]);
        \App\Services\Stock\StockOrderSync::applySafely($order);

        // Al marcar como "completado" se entiende que el producto fue entregado
        // al cliente — se le notifica por correo (una sola vez, al entrar a ese estado).
        $emailSent = false;
        if ($newStatus === 'completed' && $previousStatus !== 'completed' && $order->customer_email) {
            try {
                Mail::to($order->customer_email)->send(new PedidoEntregadoWooCommerce($order));
                $emailSent = true;
            } catch (\Throwable $e) {
                // No bloquear la respuesta si falla el envío del correo de entrega.
            }
        }

        return response()->json(['status' => $newStatus, 'email_sent' => $emailSent]);
    }

    /** Datos de seguimiento y revisión de una orden del sitio (el cliente los ve en «Mis compras»). */
    public function updateWeb(Request $request, Order $order)
    {
        $web = $order->webOrder;
        abort_unless($order->platform === 'web' && $web, 404);

        $data = $request->validate([
            'tracking_carrier' => ['nullable', 'string', 'max:60'],
            'tracking_number' => ['nullable', 'string', 'max:80'],
            'tracking_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'review_resolved' => ['boolean'],
        ]);
        if (!empty($data['review_resolved'])) {
            $data['review_note'] = null;
        }
        unset($data['review_resolved']);
        $web->update($data);

        return back()->with('success', 'Pedido actualizado.');
    }

    public function updateFulfillment(Request $request, Order $order)
    {
        $validated = $request->validate([
            'fulfillment_status' => ['required', 'in:' . implode(',', self::FULFILLMENT_STATUSES)],
        ]);

        if ($order->platform === 'web' && $order->status !== \App\Models\WebOrder::PAID) {
            return response()->json(['error' => 'Solo las órdenes pagadas pasan por bodega.'], 422);
        }

        // Un pack de ML es una sola compra/paquete: se actualizan todas sus órdenes juntas.
        $query = $order->pack_id
            ? Order::where('platform', $order->platform)->where('pack_id', $order->pack_id)
            : Order::where('id', $order->id);

        $query->update([
            'fulfillment_status' => $validated['fulfillment_status'],
            'fulfillment_updated_at' => $validated['fulfillment_status'] === 'pending' ? null : now(),
        ]);

        if ($order->platform === 'web' && $validated['fulfillment_status'] === 'dispatched') {
            app(\App\Services\Web\PaymentProcessor::class)->notifyDispatched($order->webOrder()->with('order')->first());
        }

        return response()->json(['fulfillment_status' => $validated['fulfillment_status']]);
    }

    /** Confirma en Falabella el envío de una orden pendiente y refresca su estado y etiqueta. */
    public function confirmFalabella(Order $order, FalabellaService $fb)
    {
        if ($order->platform !== 'falabella') {
            return response()->json(['error' => 'Solo se pueden confirmar órdenes de Falabella.'], 422);
        }

        set_time_limit(180);

        $res = $fb->confirmOrder($order);
        if (!$res['ok']) {
            return response()->json(['error' => $res['error']], $res['status']);
        }

        // Trae el estado actualizado y la etiqueta definitiva.
        try {
            Artisan::call('sync:falabella', ['--after' => now()->subDays(3)->toIso8601String()]);
        } catch (\Throwable $e) {
            // La confirmación ya se hizo; el próximo sync programado completará el resto.
        }

        $pdf = $order->fresh()->latestMlPdf;

        return response()->json([
            'ok' => true,
            'status' => 'ready_to_ship',
            'pdf_download_url' => $pdf?->pdf_path ? route('mlpdfs.download', $pdf) : null,
        ]);
    }

    public function refundWebpay(Request $request, Order $order, WebpayPayments $webpay)
    {
        abort_unless($order->platform === 'web', 404);
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $res = $webpay->refund($order, (int) $data['amount'], $request->user()->email);

        if (!$res['ok']) {
            return response()->json(['error' => $res['message']], 422);
        }
        $order->refresh();

        return response()->json([
            'ok' => true, 'message' => $res['message'], 'status' => $order->status, 'refunded_amount' => (float) $order->refunded_amount,
            'refundable' => $order->status === 'paid' ? (int) round($order->total - $order->refunded_amount) : null,
        ]);
    }

    /**
     * Fecha de la venta para la pantalla. Estas plataformas se guardan en UTC y se envían con zona para que el navegador
     * las muestre en hora local; Mercado Libre y Falabella quedan guardadas con la hora que informa su API.
     */
    protected function orderDate(Order $order): ?string
    {
        return in_array($order->platform, ['web', 'woocommerce', 'presencial'], true)
            ? $order->ordered_at?->toIso8601String()
            : $order->ordered_at?->toDateTimeString();
    }
}
