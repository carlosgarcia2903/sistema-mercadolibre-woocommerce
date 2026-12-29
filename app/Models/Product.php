<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    // Productos del catálogo maestro (Catálogo → publicador multicanal).
    const SOURCE_CATALOG = 'catalogo';

    protected $fillable = [
        'sku',
        'name',
        'brand',
        'material',
        'gender',
        'age_group',
        'status',
        'seo_title',
        'seo_description',
        'slug',
        'attributes',
        'description',
        'image_path',
        'price',
        'stock',
        'source',
        'source_id',
    ];

    protected $casts = [
        'attributes' => 'array',
    ];

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class)->orderBy('categories.sort_order')->orderBy('categories.name');
    }

    public function listings()
    {
        return $this->hasMany(ChannelListing::class);
    }

    public function scopeCatalog($query)
    {
        return $query->where('source', self::SOURCE_CATALOG);
    }

    /** Fotos que corresponden a un color: las suyas y las generales; todas si el color no tiene. */
    public function imagesFor(?string $color)
    {
        $match = $this->images->filter(fn ($i) => !$i->color || $i->color === $color)->values();

        return (string) $color === '' || $match->isEmpty() ? $this->images : $match;
    }
}
