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
}
