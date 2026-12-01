<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ShippingMethod extends Model
{
    protected $fillable = ['name', 'description', 'price', 'seller_cost', 'free_from', 'regions', 'communes', 'is_pickup', 'is_active', 'sort_order'];

    protected $casts = [
        'price' => 'integer', 'seller_cost' => 'integer', 'free_from' => 'integer',
        'regions' => 'array', 'communes' => 'array', 'is_pickup' => 'boolean', 'is_active' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Sin restricciones (o retiro en tienda) sirve para todo; con ellas, basta que calce la región o la comuna. */
    public function covers(?string $region, ?string $commune): bool
    {
        if ($this->is_pickup || (!$this->regions && !$this->communes)) {
            return true;
        }
        $norm = fn ($v) => Str::lower(trim(Str::ascii((string) $v)));
        $in = fn (?array $list, ?string $v) => $v !== null && $norm($v) !== '' && in_array($norm($v), array_map($norm, $list ?? []), true);

        return $in($this->regions, $region) || $in($this->communes, $commune);
    }

    public function priceFor(int $subtotal): int
    {
        return $this->free_from !== null && $subtotal >= $this->free_from ? 0 : $this->price;
    }

    public function sellerCost(): int
    {
        return $this->seller_cost ?? ($this->is_pickup ? 0 : $this->price);
    }
}
