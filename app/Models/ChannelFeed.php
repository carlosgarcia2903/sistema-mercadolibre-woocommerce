<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChannelFeed extends Model
{
    const PENDING_STATUSES = ['Queued', 'Processing'];

    protected $fillable = [
        'platform', 'feed_id', 'action', 'status', 'total_records', 'processed_records',
        'failed_records', 'errors', 'listing_ids', 'next', 'checked_at', 'finished_at',
    ];

    protected $casts = [
        'errors' => 'array',
        'listing_ids' => 'array',
        'next' => 'array',
        'checked_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING_STATUSES, true);
    }
}
