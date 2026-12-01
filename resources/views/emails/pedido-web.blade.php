@php($web = $order->webOrder)
@php($clp = fn ($v) => '$' . number_format((float) $v, 0, ',', '.'))
<div style="font-family: Arial, sans-serif; color: #333; line-height: 1.5; max-width: 560px;">
    @if($kind === 'paid')
        <p>Hola {{ $web->contact_name }},</p><p>Recibimos tu pago. Ya estamos preparando tu pedido <strong>{{ $order->platform_order_id }}</strong>.</p>
    @elseif($kind === 'dispatched')
        <p>Hola {{ $web->contact_name }},</p>
        <p>Tu pedido <strong>{{ $order->platform_order_id }}</strong> {{ $web->is_pickup ? 'fue entregado.' : 'ya fue despachado.' }}</p>
        @if($web->tracking_number)<p>Seguimiento: {{ $web->tracking_carrier }} <strong>{{ $web->tracking_number }}</strong></p>@endif
        @if($web->tracking_url)<p><a href="{{ $web->tracking_url }}">Seguir mi envío</a></p>@endif
    @elseif($kind === 'store')
        <p>Nueva venta pagada en el sitio: <strong>{{ $order->platform_order_id }}</strong>.</p>
        <p>{{ $web->contact_name }} · {{ $web->contact_email }} · {{ $web->contact_phone }}</p>
    @else
        <p><strong>Revisar el pedido {{ $order->platform_order_id }}:</strong></p><p>{{ $note }}</p>
    @endif

    @if($kind !== 'review')
        <table cellpadding="6" style="border-collapse: collapse; width: 100%; font-size: 14px;">
            @foreach($order->sales as $s)
                <tr style="border-bottom: 1px solid #eee;"><td>{{ $s->quantity }} × {{ $s->product?->name ?? 'Producto' }} {{ $s->size }} {{ $s->color }}</td><td align="right">{{ $clp($s->total) }}</td></tr>
            @endforeach
            <tr><td>Envío: {{ $web->shipping_method_name }}</td><td align="right">{{ $clp($web->shipping_charged) }}</td></tr>
            <tr><td><strong>Total</strong></td><td align="right"><strong>{{ $clp($order->total) }}</strong></td></tr>
        </table>
        @unless($web->is_pickup)<p>Envío a: {{ $web->address }}, {{ $web->commune }}, {{ $web->region }}</p>@endunless
        @if($web->notes)<p>Notas: {{ $web->notes }}</p>@endif
    @endif
</div>
