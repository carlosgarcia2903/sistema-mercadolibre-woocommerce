<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ListingDraft extends Model
{
    protected $fillable = [
        'conversation_id', 'product_id', 'version', 'source', 'seen_by_ai', 'payload', 'status',
        'approved_by', 'approved_at', 'payload_hash', 'publish_state',
    ];

    protected $casts = [
        'payload' => 'array',
        'approved_at' => 'datetime',
        'seen_by_ai' => 'boolean',
        'publish_state' => 'array',
    ];

    public function conversation()
    {
        return $this->belongsTo(PublisherConversation::class, 'conversation_id');
    }

    /** Registra cómo va la publicación en un canal (running | done | failed). */
    public function setPublishState(string $platform, string $state, ?string $message = null): void
    {
        $all = $this->publish_state ?? [];
        $all[$platform] = ['state' => $state, 'message' => $message, 'at' => now()->toIso8601String()];
        $this->update(['publish_state' => $all]);
    }

    public function publishState(string $platform): ?array
    {
        return ($this->publish_state ?? [])[$platform] ?? null;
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
