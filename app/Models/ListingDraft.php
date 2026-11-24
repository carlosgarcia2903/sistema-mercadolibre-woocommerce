<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ListingDraft extends Model
{
    protected $fillable = [
        'conversation_id', 'product_id', 'version', 'source', 'seen_by_ai', 'payload', 'status',
        'approved_by', 'approved_at', 'payload_hash',
    ];

    protected $casts = [
        'payload' => 'array',
        'approved_at' => 'datetime',
        'seen_by_ai' => 'boolean',
    ];

    public function conversation()
    {
        return $this->belongsTo(PublisherConversation::class, 'conversation_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public static function hashOf(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
