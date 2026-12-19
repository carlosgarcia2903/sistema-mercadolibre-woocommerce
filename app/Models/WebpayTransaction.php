<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebpayTransaction extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['data' => 'array', 'committed_at' => 'datetime'];

    public function webOrder()
    {
        return $this->belongsTo(WebOrder::class);
    }

    /** El formulario de Webpay vence a los pocos minutos: pasado ese plazo hay que crear otro intento. */
    public function formIsFresh(): bool
    {
        return $this->status === 'created' && $this->created_at->gt(now()->subMinutes(8));
    }
}
