@php($web = $order->webOrder)
@php($clp = fn ($v) => '$' . number_format((float) $v, 0, ',', '.'))
@php($fecha = ($order->ordered_at ?? $order->created_at)->copy()->timezone('America/Santiago')->format('d/m/Y H:i'))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Arial, sans-serif; color: #1a1a1a; background: #f5f5f5; margin: 0; padding: 0; }
        .wrapper { max-width: 620px; margin: 32px auto; background: #fff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,.08); }
        .header { background: #c2527a; padding: 24px 32px; }
        .header h1 { margin: 0; font-size: 20px; color: #fff; }
        .header p { margin: 4px 0 0; font-size: 13px; color: #fde4ee; }
        .body { padding: 24px 32px; }
        .col { background: #f9fafb; border-radius: 6px; padding: 12px; font-size: 13px; line-height: 1.7; vertical-align: top; }
        .col-title { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin-bottom: 6px; }
        .badge-retiro { display: inline-block; padding: 2px 8px; border-radius: 20px; font-size: 11px; font-weight: bold; background: #fef3c7; color: #92400e; }
        .section-title { font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; border-bottom: 1px solid #f3f4f6; padding-bottom: 6px; margin-bottom: 10px; }
        table.items { width: 100%; border-collapse: collapse; font-size: 13px; }
        table.items thead tr { background: #c2527a; color: #fff; }
        table.items th { padding: 8px 10px; text-align: left; font-size: 12px; }
        table.items td { padding: 8px 10px; border-bottom: 1px solid #f3f4f6; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .total-row td { background: #f9fafb; font-weight: bold; }
        .pdf-note { margin-top: 20px; padding: 10px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; font-size: 13px; color: #15803d; }
        .footer { padding: 20px 32px; font-size: 11px; color: #aaa; text-align: center; border-top: 1px solid #f0f0f0; }
    </style>
</head>
<body>
<div class="wrapper">
    <div class="header">
        <h1>🛒 Nueva orden #{{ $order->platform_order_id }}</h1>
        <p>
            {{ $fecha }}
            &nbsp;·&nbsp;
            <span style="background:#9d3a5e;padding:2px 8px;border-radius:20px;font-size:11px;">PAGADA</span>
        </p>
    </div>

    <div class="body">
        <table width="100%" cellspacing="0" cellpadding="0" style="margin-bottom: 20px;">
            <tr>
                <td class="col" width="50%">
                    <div class="col-title">Cliente</div>
                    <strong>{{ $web->contact_name }}</strong><br>
                    @if($web->contact_phone){{ $web->contact_phone }}<br>@endif
                    {{ $web->contact_email }}
                </td>
                <td width="16"></td>
                <td class="col">
                    @if($web->is_pickup)
                        <div class="col-title">Retiro &nbsp;<span class="badge-retiro">🏪 Retiro en tienda</span></div>
                        <strong>{{ $web->shipping_method_name }}</strong>
                    @else
                        <div class="col-title">Envío</div>
                        <strong>{{ $web->contact_name }}</strong><br>
                        {{ $web->address }}<br>
                        {{ $web->commune }}, {{ $web->region }}<br>
                        <span style="color:#6b7280;">{{ $web->shipping_method_name }}</span>
                    @endif
                </td>
            </tr>
        </table>

        <div class="section-title">Productos</div>
        <table class="items">
            <thead>
                <tr>
                    <th>Producto</th>
                    <th class="text-center">Talla</th>
                    <th class="text-center">Color</th>
                    <th class="text-center">Cant.</th>
                    <th class="text-right">Precio</th>
                    <th class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($order->sales as $s)
                <tr>
                    <td>{{ $s->product?->name ?? 'Producto' }}</td>
                    <td class="text-center">{{ $s->size ?: '-' }}</td>
                    <td class="text-center">{{ $s->color ?: '-' }}</td>
                    <td class="text-center">{{ $s->quantity }}</td>
                    <td class="text-right">{{ $clp($s->unit_price) }}</td>
                    <td class="text-right">{{ $clp($s->total) }}</td>
                </tr>
                @endforeach
                <tr>
                    <td colspan="5" class="text-right" style="color:#6b7280;font-size:12px;">Envío</td>
                    <td class="text-right">
                        @if($web->is_pickup && (float) $web->shipping_charged <= 0)<span style="color:#92400e;font-weight:600;">Retiro en tienda</span>@else{{ $clp($web->shipping_charged) }}@endif
                    </td>
                </tr>
                <tr class="total-row">
                    <td colspan="5" class="text-right">TOTAL</td>
                    <td class="text-right">{{ $clp($order->total) }} {{ $order->currency }}</td>
                </tr>
            </tbody>
        </table>

        <p style="font-size:13px;color:#555;margin-top:4px;">
            <strong>Método de pago:</strong> Mercado Pago
        </p>
        @if($web->notes)
        <p style="font-size:13px;color:#555;margin-top:4px;"><strong>Notas del cliente:</strong> {{ $web->notes }}</p>
        @endif

        <div class="pdf-note">
            📎 Se adjunta el comprobante completo de la orden en formato PDF.
        </div>
    </div>

    <div class="footer">
        Sistema GYC — Sitio web · gycconfecciones.cl
    </div>
</div>
</body>
</html>
