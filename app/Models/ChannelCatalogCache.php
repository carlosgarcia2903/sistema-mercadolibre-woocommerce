<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChannelCatalogCache extends Model
{
    protected $table = 'channel_catalog_cache';

    protected $fillable = ['platform', 'kind', 'key', 'data', 'fetched_at'];

    protected $casts = [
        'data' => 'array',
        'fetched_at' => 'datetime',
    ];
}
