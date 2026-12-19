<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebOrder extends Model
{
    const PENDING = 'pending_payment';
    const PAID = 'paid';
    const REJECTED = 'rejected';
    const CANCELLED = 'cancelled';
    const EXPIRED = 'expired';
    const REFUNDED = 'refunded';

    const LABELS = [
        self::PENDING => 'Esperando el pago',
        self::PAID => 'Pagada',
        self::REJECTED => 'Pago rechazado',
        self::CANCELLED => 'Cancelada',
        self::EXPIRED => 'Expirada',
        self::REFUNDED => 'Reembolsada',
    ];

    protected $guarded = ['id'];

    const INVOICE_FIELDS = ['rut', 'business_name', 'activity', 'address', 'commune', 'city', 'email'];

    protected $casts = [
        'is_pickup' => 'boolean', 'shipping_charged' => 'integer',
        'expires_at' => 'datetime', 'paid_at' => 'datetime', 'paid_notified_at' => 'datetime', 'dispatch_notified_at' => 'datetime',
    ];

    public function isInvoice(): bool
    {
        return $this->document_type === 'factura';
    }

    /** Datos de facturación (solo órdenes con factura), separados de los de envío. */
    public function invoiceData(): ?array
    {
        if (!$this->isInvoice()) {
            return null;
        }

        return collect(self::INVOICE_FIELDS)->mapWithKeys(fn ($f) => [$f => $this->{'invoice_' . $f}])->all();
    }

    public function scopeInvoiceRequested($q)
    {
        return $q->where('document_type', 'factura');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function webpayTransactions()
    {
        return $this->hasMany(WebpayTransaction::class);
    }

    /** Se calcula (no se guarda): sirve para repetir la respuesta de un reintento y para los correos. */
    public function accessToken(): string
    {
        return substr(hash_hmac('sha256', "web-order|{$this->order_id}|{$this->access_salt}", (string) config('app.key')), 0, 48);
    }

    public function canPay(): bool
    {
        return in_array($this->order->status, [self::PENDING, self::REJECTED], true) && (!$this->expires_at || $this->expires_at->isFuture());
    }

    /** Estado de bodega en palabras para el cliente (solo si está pagada). */
    public function fulfillmentLabel(): ?string
    {
        if ($this->order->status !== self::PAID) {
            return null;
        }

        return match ($this->order->fulfillment_status) {
            'prepared' => $this->is_pickup ? 'Listo para retirar' : 'Preparado',
            'dispatched' => $this->is_pickup ? 'Entregado' : 'Enviado',
            default => 'En preparación',
        };
    }
}
