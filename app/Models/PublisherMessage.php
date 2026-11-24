<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PublisherMessage extends Model
{
    protected $fillable = [
        'conversation_id', 'role', 'content', 'images', 'visible', 'model', 'stop_reason',
        'tokens_in', 'tokens_out', 'tokens_cache_read', 'tokens_cache_write', 'cost_usd',
    ];

    protected $casts = [
        'content' => 'array',
        'images' => 'array',
        'visible' => 'boolean',
        'cost_usd' => 'decimal:4',
    ];

    public function conversation()
    {
        return $this->belongsTo(PublisherConversation::class, 'conversation_id');
    }

    /** Texto plano del mensaje (para mostrarlo en el chat). */
    public function text(): string
    {
        $content = $this->content;

        if (is_string($content)) {
            return $content;
        }

        return collect($content)
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n\n");
    }
}
