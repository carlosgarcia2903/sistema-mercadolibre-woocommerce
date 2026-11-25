<?php

namespace App\Services\Publisher;

/** Borrador en blanco para crear un producto con el formulario (sin IA). Tiene la misma forma que el que arma Claude. */
class ManualDraft
{
    public static function blank(): array
    {
        $channels = [];

        if (in_array('site', config('publisher.channels'), true)) {
            $channels['site'] = [
                'focus_keyword' => '', 'seo_title' => '', 'meta_description' => '', 'slug' => '',
                'description_html' => '', 'bullets' => [], 'faq' => [],
            ];
        }
        if (in_array('mercadolibre', config('publisher.channels'), true)) {
            $channels['mercadolibre'] = [
                'family_name' => '', 'category_id' => '', 'attributes' => [], 'description' => '', 'listing_type_id' => 'gold_special',
            ];
        }

        return [
            'product' => [
                'name' => '', 'brand' => null, 'material' => null, 'gender' => null, 'age_group' => null, 'description' => '',
                'variants' => [['size' => null, 'color' => null, 'price' => 0, 'channel_prices' => ['mercadolibre' => null], 'stock' => null, 'sku' => null]],
            ],
            'channels' => $channels,
            'open_questions' => [],
        ];
    }
}
