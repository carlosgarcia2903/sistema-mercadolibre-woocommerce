<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ListingDraft extends Model
{
    protected $fillable = [
        'conversation_id', 'product_id', 'version', 'source', 'seen_by_ai', 'payload', 'status',
        'approved_by', 'approved_at', 'payload_hash', 'publish_state', 'enabled_channels',
    ];

    protected $casts = [
        'payload' => 'array',
        'approved_at' => 'datetime',
        'seen_by_ai' => 'boolean',
        'publish_state' => 'array',
        'enabled_channels' => 'array',
    ];

    public function conversation()
    {
        return $this->belongsTo(PublisherConversation::class, 'conversation_id');
    }

    /** Registra cómo va la publicación en un canal (running | done | failed). */
    public function setPublishState(string $platform, string $state, ?string $message = null): void
    {
        // Se relee con la fila bloqueada: dos canales publicando a la vez no deben pisarse el estado.
        \Illuminate\Support\Facades\DB::transaction(function () use ($platform, $state, $message) {
            $fresh = static::query()->whereKey($this->id)->lockForUpdate()->first() ?? $this;
            $all = $fresh->publish_state ?? [];
            $all[$platform] = ['state' => $state, 'message' => $message, 'at' => now()->toIso8601String()];
            $fresh->update(['publish_state' => $all]);
            $this->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** @return array<string, bool> plataformas del publicador y si se publicará en cada una (por defecto, todas) */
    public function enabledMap(): array
    {
        $saved = $this->enabled_channels;

        return collect(config('publisher.channels'))
            ->mapWithKeys(fn ($c) => [$c => $saved === null ? true : (bool) ($saved[$c] ?? true)])
            ->all();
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
