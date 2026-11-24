<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PublisherConversation extends Model
{
    protected $fillable = ['user_id', 'product_id', 'title', 'state', 'error'];

    public function messages()
    {
        return $this->hasMany(PublisherMessage::class, 'conversation_id')->orderBy('id');
    }

    public function drafts()
    {
        return $this->hasMany(ListingDraft::class, 'conversation_id')->orderBy('version');
    }

    public function latestDraft()
    {
        return $this->hasOne(ListingDraft::class, 'conversation_id')->latestOfMany('version');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function costUsd(): float
    {
        return (float) $this->messages()->sum('cost_usd');
    }
}
