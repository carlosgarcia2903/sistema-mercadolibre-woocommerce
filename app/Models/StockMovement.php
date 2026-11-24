<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    public $timestamps = false;

    protected $fillable = ['variant_id', 'delta', 'stock_after', 'reason', 'ref', 'note', 'meta', 'user_id', 'created_at'];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
