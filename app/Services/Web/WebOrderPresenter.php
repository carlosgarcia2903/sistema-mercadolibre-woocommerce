<?php

namespace App\Services\Web;

use App\Models\WebOrder;
use App\Services\Site\SiteCatalog;

/** Lo que el cliente puede ver de su orden: nada de comisiones, costos ni identificadores de pago. */
class WebOrderPresenter
{
    public function __construct(protected SiteCatalog $catalog)
    {
    }

    public function summary(WebOrder $w): array
    {
        return [
            'number' => $w->order->platform_order_id,
            'date' => $w->order->ordered_at?->toIso8601String(),
            'status' => $w->order->status,
            'document_type' => $w->document_type,
            'status_label' => WebOrder::LABELS[$w->order->status] ?? $w->order->status,
            'fulfillment_label' => $w->fulfillmentLabel(),
            'total' => (int) $w->order->total,
            'items_count' => (int) $w->order->sales->sum('quantity'),
        ];
    }

    /** Página de resultado (también sin cuenta): sin dirección ni datos de contacto. */
    public function result(WebOrder $w): array
    {
        return $this->summary($w) + [
            'can_pay' => $w->canPay(),
            'items' => $this->items($w),
            'shipping' => ['method' => $w->shipping_method_name, 'cost' => $w->shipping_charged, 'is_pickup' => $w->is_pickup],
        ];
    }

    public function detail(WebOrder $w): array
    {
        return array_merge($this->result($w), [
            'shipping' => [
                'method' => $w->shipping_method_name, 'cost' => $w->shipping_charged, 'is_pickup' => $w->is_pickup,
                'name' => $w->contact_name, 'phone' => $w->contact_phone,
                'address' => $w->address, 'commune' => $w->commune, 'region' => $w->region, 'notes' => $w->notes,
            ],
            'invoice' => $w->invoiceData(),
            'tracking' => $w->tracking_number || $w->tracking_url
                ? ['carrier' => $w->tracking_carrier, 'number' => $w->tracking_number, 'url' => $w->tracking_url] : null,
        ]);
    }

    protected function items(WebOrder $w): array
    {
        return $w->order->sales->map(function ($s) {
            $image = $s->product?->imagesFor($s->color)->first();

            return [
                'name' => $s->product?->name ?? 'Producto',
                'size' => $s->size,
                'color' => $s->color !== '' ? $s->color : null,
                'quantity' => (int) $s->quantity,
                'unit_price' => (int) $s->unit_price,
                'total' => (int) $s->total,
                'product_slug' => $s->product?->status === 'active' ? $s->product->slug : null,
                'image' => $image ? $this->catalog->imageUrl($image) : null,
            ];
        })->values()->all();
    }
}
