<?php

namespace App\Services\Publisher\Tools;

use App\Models\PublisherConversation;
use App\Services\Publisher\ToolFailure;

class GetRequiredAttributesTool extends ChannelTool
{
    const MAX_VALUES = 60;

    public function name(): string
    {
        return 'get_required_attributes';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Lista los atributos de una categoría de un canal: obligatorios y opcionales útiles, con sus valores permitidos. Los de tipo "list" SOLO aceptan un value_id de la lista. COLOR y SIZE salen de las variantes y no se envían como atributos. Llámala con el category_id elegido antes de guardar el borrador.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'channel' => $this->channelProperty(),
                    'category_id' => ['type' => 'string', 'description' => 'ID de categoría devuelto por suggest_category.'],
                ],
                'required' => ['channel', 'category_id'],
            ],
        ];
    }

    public function run(array $input, PublisherConversation $conversation): array
    {
        $categoryId = trim((string) ($input['category_id'] ?? ''));
        if ($categoryId === '') {
            throw new ToolFailure('Falta category_id.');
        }

        $channel = $this->channel($input);

        return $this->guard(function () use ($channel, $categoryId) {
            try {
                $attributes = collect($channel->attributes($categoryId));
            } catch (\Illuminate\Http\Client\RequestException $e) {
                if ($e->response->status() === 404) {
                    throw new ToolFailure("La categoría {$categoryId} no existe. Usa un ID que devuelva suggest_category.");
                }
                throw $e;
            }

            $present = fn ($a) => [
                'id' => $a['id'],
                'name' => $a['name'],
                'type' => $a['type'],
                'must_use_value_id' => $a['type'] === 'list',
                'max_length' => $a['max_length'],
                'hint' => $a['hint'],
                'values' => count($a['values']) <= self::MAX_VALUES
                    ? $a['values']
                    : ['(demasiados valores: ' . count($a['values']) . '; usa value_name con texto libre)'],
            ];

            $editable = $attributes->where('editable', true);

            return [
                'category_id' => $categoryId,
                'required' => $editable->filter(fn ($a) => ($a['required'] || $a['conditional_required']) && !in_array($a['id'], ['COLOR', 'SIZE'], true))
                    ->map(fn ($a) => $present($a) + [
                        'conditional' => !$a['required'] && $a['conditional_required'],
                        'fixed_single_value' => $a['fixed'] && count($a['values']) === 1,
                    ])->values()->all(),
                'optional_useful' => $editable->filter(fn ($a) => !$a['required'] && !$a['conditional_required'] && !$a['hidden'])
                    ->take(25)->map($present)->values()->all(),
                'from_variants' => ['COLOR', 'SIZE'],
            ];
        });
    }
}
