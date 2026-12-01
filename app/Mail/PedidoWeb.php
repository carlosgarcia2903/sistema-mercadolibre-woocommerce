<?php

namespace App\Mail;

use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;

/** Correos de un pedido del sitio. `kind`: paid (cliente) · store (tienda) · dispatched (cliente) · review (tienda). */
class PedidoWeb extends Mailable
{
    use Queueable;

    public function __construct(public Order $order, public string $kind, public ?string $note = null)
    {
        $this->order->loadMissing(['sales.product', 'webOrder']);
    }

    public function envelope(): Envelope
    {
        $n = $this->order->platform_order_id;

        return new Envelope(subject: match ($this->kind) {
            'paid' => "Recibimos tu pago · Pedido {$n}",
            'store' => "Nueva venta en el sitio · {$n}",
            'dispatched' => $this->order->webOrder->is_pickup ? "Tu pedido {$n} fue entregado" : "Tu pedido {$n} va en camino",
            default => "Revisar pago del pedido {$n}",
        });
    }

    public function content(): Content
    {
        return new Content(view: 'emails.pedido-web');
    }

    /** Comprobante en PDF solo para el cliente al confirmarse el pago; si no se puede generar, el correo sale igual sin adjunto. */
    public function attachments(): array
    {
        if ($this->kind !== 'paid') {
            return [];
        }

        try {
            $pdf = Pdf::loadView('pdfs.comprobante-pedido-web', ['order' => $this->order])->output();
        } catch (\Throwable $e) {
            Log::error('No se pudo generar el comprobante PDF del pedido.', ['order' => $this->order->platform_order_id, 'error' => $e->getMessage()]);

            return [];
        }

        return [Attachment::fromData(fn () => $pdf, "Comprobante-{$this->order->platform_order_id}.pdf")->withMime('application/pdf')];
    }
}
