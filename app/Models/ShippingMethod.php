<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ShippingMethod extends Model
{
    protected $fillable = ['name', 'description', 'price', 'seller_cost', 'free_from', 'regions', 'communes', 'rate_tier', 'bulk_over_units', 'bulk_rate_tier', 'region_rates', 'is_pickup', 'is_active', 'sort_order'];

    protected $casts = [
        'price' => 'integer', 'bulk_over_units' => 'integer', 'seller_cost' => 'integer', 'free_from' => 'integer',
        'regions' => 'array', 'communes' => 'array', 'region_rates' => 'array', 'is_pickup' => 'boolean', 'is_active' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Método con tarifa por región y tramo de peso (p. ej. Blue Express): el precio sale de la tabla, no de `price`. */
    public function usesRates(): bool
    {
        return !$this->is_pickup && !empty($this->region_rates) && $this->rate_tier !== null;
    }

    /** Tramo que se cobra según las unidades del pedido: sobre `bulk_over_units` pasa a `bulk_rate_tier`. */
    public function tierFor(int $units): ?string
    {
        return $this->bulk_over_units !== null && $this->bulk_rate_tier && $units > $this->bulk_over_units ? $this->bulk_rate_tier : $this->rate_tier;
    }

    /** Descripción para el cliente; si el pedido supera el umbral de unidades, explica por qué cambia el precio. */
    public function descriptionFor(int $units): ?string
    {
        if (!$this->usesRates() || $this->tierFor($units) === $this->rate_tier) {
            return $this->description;
        }
        $note = "Tarifa para pedidos de más de {$this->bulk_over_units} unidades (paquete más grande).";

        return $this->description ? rtrim($this->description, '. ') . ". {$note}" : $note;
    }

    /** Tarifa del tramo para esa región, o null si el método no llega ahí. */
    public function rateFor(?string $region, int $units = 0): ?int
    {
        if (!$this->usesRates() || $region === null || trim($region) === '') {
            return null;
        }
        $norm = fn ($v) => Str::lower(trim(Str::ascii((string) $v)));
        foreach ($this->region_rates as $name => $tiers) {
            if ($norm($name) === $norm($region) && isset($tiers[$this->rate_tier])) {
                return (int) ($tiers[$this->tierFor($units)] ?? $tiers[$this->rate_tier]);
            }
        }

        return null;
    }

    /** Sin restricciones (o retiro en tienda) sirve para todo; con ellas, basta que calce la región o la comuna. */
    public function covers(?string $region, ?string $commune): bool
    {
        if ($this->usesRates()) {
            return $this->rateFor($region) !== null;
        }
        if ($this->is_pickup || (!$this->regions && !$this->communes)) {
            return true;
        }
        $norm = fn ($v) => Str::lower(trim(Str::ascii((string) $v)));
        $in = fn (?array $list, ?string $v) => $v !== null && $norm($v) !== '' && in_array($norm($v), array_map($norm, $list ?? []), true);

        return $in($this->regions, $region) || $in($this->communes, $commune);
    }

    public function priceFor(int $subtotal, ?string $region = null, int $units = 0): int
    {
        if ($this->free_from !== null && $subtotal >= $this->free_from) {
            return 0;
        }

        return $this->usesRates() ? (int) $this->rateFor($region, $units) : $this->price;
    }

    /** Lo que le cuesta el envío a la tienda: con tarifa por región, la tarifa misma. */
    public function sellerCost(?string $region = null, int $units = 0): int
    {
        if ($this->usesRates()) {
            return (int) $this->rateFor($region, $units);
        }

        return $this->seller_cost ?? ($this->is_pickup ? 0 : $this->price);
    }
}
