<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    protected $fillable = [
        'product_id',
        'size',
        'color',
        'sort_order',
        'variant_source_id',
        'sku',
        'ean',
        'sale_price',
        'wholesale_price',
        'cost_price',
        'stock',
    ];

    protected $casts = [
        'sale_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'stock' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'variant_id');
    }

    public function listings()
    {
        return $this->hasMany(ChannelListing::class, 'variant_id');
    }
}
