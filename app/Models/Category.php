<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Category extends Model
{
    protected $fillable = ['parent_id', 'name', 'title', 'banner_path', 'banner_alt', 'slug', 'description', 'seo_title', 'seo_description', 'is_active', 'sort_order'];

    protected $casts = ['is_active' => 'boolean'];

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('sort_order')->orderBy('name');
    }

    public function products()
    {
        return $this->belongsToMany(Product::class)->withPivot(['position', 'is_featured'])->where('products.source', Product::SOURCE_CATALOG);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Slug libre a partir de un nombre (agrega -2, -3… si ya existe). */
    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'categoria';
        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /** Busca por slug o crea la categoría con ese nombre (sin pisar una ya existente). */
    public static function resolve(string $name, ?string $slug = null): self
    {
        $slug = Str::slug($slug ?: $name) ?: static::uniqueSlug($name);

        return static::firstOrCreate(['slug' => $slug], ['name' => trim($name)]);
    }
}
