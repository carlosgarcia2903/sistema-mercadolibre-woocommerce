<?php

namespace App\Services\Publisher;

/**
 * Esquema JSON del borrador que Claude entrega con la herramienta `save_draft`.
 * Forma compatible con `strict: true` (todo requerido, sin propiedades extra,
 * opcionales como `["tipo","null"]`).
 */
class DraftSchema
{
    public static function schema(array $channels): array
    {
        $str = fn (string $d) => ['type' => 'string', 'description' => $d];
        $nstr = fn (string $d) => ['type' => ['string', 'null'], 'description' => $d];

        $variant = self::obj([
            'size' => $nstr('Talla tal como se publica (ej. "3-6 meses", "RN", "12 m"). null si el producto no tiene tallas.'),
            'color' => $nstr('Color de esta variante. null si es de un solo color o no se sabe.'),
            'price' => ['type' => 'integer', 'description' => 'Precio de venta del SITIO WEB en pesos chilenos, sin decimales.'],
            'channel_prices' => self::obj([
                'mercadolibre' => ['type' => ['integer', 'null'], 'description' => 'Precio propio en Mercado Libre (CLP) que fijó el dueño; null = igual al del sitio. NUNCA lo calcules ni lo ajustes: cópialo tal cual del borrador anterior.'],
            ]),
            'stock' => ['type' => ['integer', 'null'], 'description' => 'Unidades disponibles si el usuario las informó; si no, null.'],
            'sku' => $nstr('SKU propio si el usuario lo informó; si no, null.'),
        ]);

        $product = self::obj([
            'name' => $str('Nombre interno del producto, claro y sin marketing.'),
            'brand' => $nstr('Marca. null si no se conoce.'),
            'material' => $nstr('Material/composición SOLO si el usuario lo dijo o es inequívoco en la etiqueta de la foto. Nunca adivinar.'),
            'gender' => ['type' => ['string', 'null'], 'enum' => ['niña', 'niño', 'unisex', null], 'description' => 'Género al que apunta el producto.'],
            'age_group' => ['type' => ['string', 'null'], 'enum' => ['recien_nacido', 'bebe', 'ninos', null], 'description' => 'Rango de edad.'],
            'description' => $str('Descripción base en texto plano, sin HTML, solo con datos confirmados.'),
            'variants' => ['type' => 'array', 'description' => 'Una por cada combinación talla + color.', 'items' => $variant],
        ]);

        $channelSchemas = [];

        if (in_array('site', $channels, true)) {
            $channelSchemas['site'] = self::obj([
                'focus_keyword' => $str('Palabra clave principal que se quiere posicionar (ej. "body bebé algodón").'),
                'seo_title' => $str('Título SEO, máximo 60 caracteres, con la palabra clave al inicio.'),
                'meta_description' => $str('Meta description de 120 a 160 caracteres, con beneficio y llamado a la acción.'),
                'slug' => $str('URL: minúsculas, sin tildes, palabras separadas por guion.'),
                'description_html' => $str('Descripción para la ficha del sitio en HTML simple (h2, p, ul, li, strong). Sin scripts ni estilos.'),
                'bullets' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3 a 6 puntos destacados cortos.'],
                'faq' => ['type' => 'array', 'description' => '2 a 4 preguntas frecuentes reales para este producto.', 'items' => self::obj([
                    'question' => ['type' => 'string'],
                    'answer' => ['type' => 'string'],
                ])],
            ]);
        }

        if (in_array('mercadolibre', $channels, true)) {
            $channelSchemas['mercadolibre'] = self::obj([
                'family_name' => $str('Título del producto en Mercado Libre. Máximo el largo que devuelve suggest_category.'),
                'category_id' => $str('ID de categoría de Mercado Libre (ej. MLC10209) obtenido con suggest_category.'),
                'attributes' => ['type' => 'array', 'description' => 'Atributos de la categoría. Usa value_id para los de tipo lista y value_name para texto libre. NO incluyas COLOR ni SIZE (salen de las variantes).', 'items' => self::obj([
                    'id' => ['type' => 'string'],
                    'value_id' => ['type' => ['string', 'null']],
                    'value_name' => ['type' => ['string', 'null']],
                ])],
                'description' => $str('Descripción en texto plano (sin HTML) para la publicación.'),
                'listing_type_id' => $str('Tipo de publicación. Usa "gold_special" salvo que el usuario pida otro.'),
            ]);
        }

        return self::obj([
            'product' => $product,
            'channels' => self::obj($channelSchemas),
            'open_questions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Datos que faltan y conviene confirmar con el usuario antes de publicar. Vacío si no falta nada.'],
        ]);
    }

    protected static function obj(array $properties): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }
}
