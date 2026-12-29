<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Support\Str;

class Colors
{
    /** Tono del color para este producto: el elegido en su editor o el habitual de `config/colors.php`. */
    public static function hex(Product $product, string $name): ?string
    {
        $key = Str::slug($name);

        return $product->attributes['colors'][$key] ?? config('colors.hex')[$key] ?? null;
    }

    /** @return string[] colores del producto en el orden de sus variantes */
    public static function of(Product $product): array
    {
        return $product->variants->pluck('color')->filter(fn ($c) => (string) $c !== '')->unique()->values()->all();
    }
}
