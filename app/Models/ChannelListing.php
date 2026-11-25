<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChannelListing extends Model
{
    protected $fillable = [
        'product_id',
        'variant_id',
        'platform',
        'external_id',
        'external_url',
        'status',
        'last_payload',
        'last_error',
        'published_at',
        'synced_stock',
        'stock_synced_at',
        'stock_error',
        'reported_stock',
        'reported_at',
        'price',
        'synced_price',
        'price_synced_at',
        'price_error',
        'price_held',
        'price_confirmed',
    ];

    // Cada publicación de una variante en un canal enlaza sus ventas con esa variante (control de stock).
    protected static function booted(): void
    {
        static::saved(function (ChannelListing $l) {
            if ($l->variant_id && $l->external_id && in_array($l->platform, ['mercadolibre', 'falabella'], true)) {
                \App\Models\StockLink::firstOrCreate(
                    ['platform' => $l->platform, 'external_id' => (string) $l->external_id, 'size' => '', 'color' => ''],
                    ['variant_id' => $l->variant_id, 'source' => 'listing'],
                );
            }
        });
    }

    protected $casts = [
        'last_payload' => 'array',
        'published_at' => 'datetime',
        'stock_synced_at' => 'datetime',
        'reported_at' => 'datetime',
        'price_synced_at' => 'datetime',
        'price_held' => 'boolean',
        'price_confirmed' => 'boolean',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
