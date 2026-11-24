<?php

namespace App\Services\Publisher\Tools;

use App\Models\PublisherConversation;
use App\Services\Publisher\ToolFailure;

class SuggestCategoryTool extends ChannelTool
{
    public function name(): string
    {
        return 'suggest_category';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Sugiere las categorías más probables de un canal para un producto, a partir de su nombre y tipo (ej. "body bebé algodón manga larga"). Devuelve hasta 5 opciones ordenadas por relevancia, con las reglas de la mejor: largo máximo del título, precio mínimo y máximo de fotos. Llámala antes de redactar el título de Mercado Libre.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'channel' => $this->channelProperty(),
                    'query' => ['type' => 'string', 'description' => 'Producto descrito como lo buscaría un comprador, sin marca ni precio.'],
                ],
                'required' => ['channel', 'query'],
            ],
        ];
    }

    public function run(array $input, PublisherConversation $conversation): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            throw new ToolFailure('Falta query.');
        }

        $channel = $this->channel($input);

        return $this->guard(function () use ($channel, $query) {
            $categories = $channel->suggestCategories($query, 5);

            if (!$categories) {
                throw new ToolFailure('El canal no sugirió categorías para ese texto. Prueba con una descripción más genérica del tipo de producto.');
            }

            return [
                'categories' => $categories,
                'best_category_rules' => $channel->categoryRules($categories[0]['id']),
            ];
        });
    }
}
