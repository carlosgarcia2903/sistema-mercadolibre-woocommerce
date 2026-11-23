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
    ];

    protected $casts = [
        'last_payload' => 'array',
        'published_at' => 'datetime',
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
