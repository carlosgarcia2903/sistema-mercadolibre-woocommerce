<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockLink extends Model
{
    protected $fillable = ['platform', 'external_id', 'size', 'color', 'variant_id', 'source'];

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
