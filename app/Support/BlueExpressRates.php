<?php

namespace App\Support;

/**
 * Guía de tallas y tarifas públicas de Blue Express (valores con IVA), con origen Santiago.
 * Dos zonas de envío: la R.M. (zona naranja, no incluye todas sus comunas), el «centro» (Atacama a Los Lagos)
 * y los «extremos» (norte: Arica a Antofagasta; sur: Aysén y Magallanes). Revisar con Blue si cambia.
 */
class BlueExpressRates
{
    public const TIERS = [
        'XS' => 'hasta 0,5 kg',
        'S' => 'hasta 3 kg',
        'M' => 'hasta 6 kg',
        'L' => 'hasta 20 kg',
    ];

    /** Destino desde Santiago: [misma zona y región, Santiago → Centro, Santiago → Extremo]. */
    protected const HOME = [
        'XS' => [3100, 4300, 5200], 'S' => [4200, 5600, 9500], 'M' => [4800, 7300, 14500], 'L' => [5400, 9200, 17000],
    ];

    /** Entrega en un Punto Blue Express o estación de servicio Copec. */
    protected const POINT = [
        'XS' => [2600, 3800, 4700], 'S' => [3700, 5100, 9000], 'M' => [4300, 6800, 14000], 'L' => [4900, 8700, 16500],
    ];

    /** Región (con el mismo nombre del formulario del sitio) → posición en las tarifas de arriba. */
    public const ZONES = [
        'Arica y Parinacota' => 2, 'Tarapacá' => 2, 'Antofagasta' => 2,
        'Atacama' => 1, 'Coquimbo' => 1, 'Valparaíso' => 1,
        'Metropolitana de Santiago' => 0,
        "Libertador General Bernardo O'Higgins" => 1, 'Maule' => 1, 'Ñuble' => 1, 'Biobío' => 1,
        'La Araucanía' => 1, 'Los Ríos' => 1, 'Los Lagos' => 1,
        'Aysén' => 2, 'Magallanes y de la Antártica Chilena' => 2,
    ];

    /** Entrega a domicilio. */
    public static function home(): array
    {
        return self::build(self::HOME);
    }

    /** Entrega en punto Blue Express / Copec. */
    public static function point(): array
    {
        return self::build(self::POINT);
    }

    protected static function build(array $prices): array
    {
        $table = [];
        foreach (self::ZONES as $region => $i) {
            foreach ($prices as $tier => $row) {
                $table[$region][$tier] = $row[$i];
            }
        }

        return $table;
    }
}
