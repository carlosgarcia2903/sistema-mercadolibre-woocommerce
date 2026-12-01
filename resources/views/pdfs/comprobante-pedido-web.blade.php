@php($web = $order->webOrder)
@php($clp = fn ($v) => '$' . number_format((float) $v, 0, ',', '.'))
@php($fecha = ($order->ordered_at ?? $order->created_at)->copy()->timezone('America/Santiago')->format('d-m-Y H:i'))
@php($subtotal = (float) $order->sales->sum('total'))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 32px; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 12px; color: #1a1a1a; }
        table { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; padding-bottom: 14px; border-bottom: 2px solid #6b3fa0; }
        .brand { font-size: 20px; font-weight: bold; color: #6b3fa0; }
        .muted { color: #777; font-size: 10px; }
        .num { font-size: 17px; font-weight: bold; }
        .badge { display: inline-block; margin-top: 4px; padding: 2px 10px; font-size: 10px; font-weight: bold; background: #e7f6ec; color: #1e7a3c; border-radius: 10px; }
        .box { border: 1px solid #e5e7eb; padding: 10px 12px; vertical-align: top; }
        .box-title { font-size: 9px; font-weight: bold; text-transform: uppercase; color: #6b7280; margin-bottom: 6px; }
        .box p { line-height: 1.6; color: #374151; }
        .items { margin-top: 18px; }
        .items th { background: #6b3fa0; color: #fff; padding: 7px 8px; text-align: left; font-size: 10px; }
        .items td { padding: 7px 8px; border-bottom: 1px solid #f0f0f0; }
        .r { text-align: right; }
        .c { text-align: center; }
        .totals { width: 55%; margin-left: 45%; margin-top: 14px; }
        .totals td { padding: 5px 8px; }
        .totals .grand td { background: #6b3fa0; color: #fff; font-weight: bold; font-size: 13px; }
        .foot { margin-top: 26px; padding-top: 10px; border-top: 1px solid #e5e7eb; text-align: center; font-size: 9px; color: #9ca3af; line-height: 1.6; }
    </style>
</head>
<body>
<table class="head">
    <tr>
        <td>
            <div class="brand">G&amp;C Confecciones</div>
            <div class="muted">Ropa de bebé · gycconfecciones.cl</div>
        </td>
        <td class="r">
            <div class="muted">COMPROBANTE DE COMPRA</div>
            <div class="num">{{ $order->platform_order_id }}</div>
            <div class="muted">{{ $fecha }}</div>
            <div class="badge">Pago recibido</div>
        </td>
    </tr>
</table>

<table style="margin-top: 16px;">
    <tr>
        <td class="box" style="width: 50%;">
            <div class="box-title">Cliente</div>
            <p><strong>{{ $web->contact_name }}</strong><br>{{ $web->contact_email }}@if($web->contact_phone)<br>{{ $web->contact_phone }}@endif</p>
        </td>
        <td style="width: 12px;"></td>
        <td class="box">
            <div class="box-title">{{ $web->is_pickup ? 'Retiro' : 'Despacho' }}</div>
            <p>
                <strong>{{ $web->shipping_method_name }}</strong><br>
                @unless($web->is_pickup){{ $web->address }}<br>{{ $web->commune }}, {{ $web->region }}@endunless
                @if($web->notes)<br>Notas: {{ $web->notes }}@endif
            </p>
        </td>
    </tr>
</table>

<table class="items">
    <thead>
        <tr><th>Producto</th><th class="c">Cant.</th><th class="r">Precio</th><th class="r">Total</th></tr>
    </thead>
    <tbody>
    @foreach($order->sales as $s)
        <tr>
            <td>{{ $s->product?->name ?? 'Producto' }}@if($s->size || $s->color)<br><span class="muted">{{ trim(($s->size ? (stripos($s->size, 'talla') === 0 ? $s->size : 'Talla ' . $s->size) : '') . ' ' . $s->color) }}</span>@endif</td>
            <td class="c">{{ $s->quantity }}</td>
            <td class="r">{{ $clp($s->unit_price) }}</td>
            <td class="r">{{ $clp($s->total) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td>Productos</td><td class="r">{{ $clp($subtotal) }}</td></tr>
    <tr><td>Envío</td><td class="r">{{ $clp($web->shipping_charged) }}</td></tr>
    <tr class="grand"><td>Total pagado</td><td class="r">{{ $clp($order->total) }}</td></tr>
</table>

<div class="foot">
    Este documento es un comprobante de tu compra y no corresponde a una boleta ni factura electrónica.<br>
    ¿Dudas con tu pedido? Responde el correo que lo acompaña o escríbenos por WhatsApp.
</div>
</body>
</html>
