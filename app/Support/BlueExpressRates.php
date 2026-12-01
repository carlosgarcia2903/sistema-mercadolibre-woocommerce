<?php

namespace App\Support;

/** Tarifa pública de Blue Express «Ecommerce masivos – entrega a domicilio», servicio terrestre (Express), origen todo Chile. Revisar con Blue si cambia. */
class BlueExpressRates
{
    public const TIERS = [
        'XS' => '0 a 0,5 kg',
        'S' => '0,5 a 3 kg',
        'M' => '3 a 6 kg',
        'L' => '6 a 16 kg',
        'XL' => '16 a 25 kg',
    ];

    /** Los nombres de región son los mismos del formulario del sitio. */
    public const TABLE = [
        'Arica y Parinacota' => ['XS' => 7150, 'S' => 8300, 'M' => 12400, 'L' => 17000, 'XL' => 25000],
        'Tarapacá' => ['XS' => 6550, 'S' => 7400, 'M' => 10700, 'L' => 15500, 'XL' => 23000],
        'Antofagasta' => ['XS' => 6300, 'S' => 7000, 'M' => 9900, 'L' => 14000, 'XL' => 21000],
        'Atacama' => ['XS' => 4850, 'S' => 5900, 'M' => 7700, 'L' => 9900, 'XL' => 13800],
        'Coquimbo' => ['XS' => 4600, 'S' => 5300, 'M' => 7000, 'L' => 9600, 'XL' => 12800],
        'Valparaíso' => ['XS' => 3900, 'S' => 4500, 'M' => 6000, 'L' => 7700, 'XL' => 9700],
        'Metropolitana de Santiago' => ['XS' => 3100, 'S' => 3650, 'M' => 4700, 'L' => 5700, 'XL' => 7600],
        "Libertador General Bernardo O'Higgins" => ['XS' => 4000, 'S' => 4800, 'M' => 6400, 'L' => 8300, 'XL' => 11300],
        'Maule' => ['XS' => 4200, 'S' => 5200, 'M' => 6700, 'L' => 8900, 'XL' => 12100],
        'Ñuble' => ['XS' => 4600, 'S' => 5400, 'M' => 7200, 'L' => 9200, 'XL' => 12600],
        'Biobío' => ['XS' => 4700, 'S' => 5700, 'M' => 7300, 'L' => 9500, 'XL' => 12800],
        'La Araucanía' => ['XS' => 4950, 'S' => 5900, 'M' => 7700, 'L' => 9900, 'XL' => 13800],
        'Los Ríos' => ['XS' => 5300, 'S' => 6100, 'M' => 8300, 'L' => 10000, 'XL' => 14200],
        'Los Lagos' => ['XS' => 5300, 'S' => 6100, 'M' => 8300, 'L' => 10000, 'XL' => 14200],
        'Aysén' => ['XS' => 8000, 'S' => 9500, 'M' => 14000, 'L' => 21500, 'XL' => 28500],
        'Magallanes y de la Antártica Chilena' => ['XS' => 8000, 'S' => 9500, 'M' => 14000, 'L' => 21500, 'XL' => 28500],
    ];
}
