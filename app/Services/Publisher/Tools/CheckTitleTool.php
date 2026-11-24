<?php

namespace App\Services\Publisher\Tools;

use App\Models\PublisherConversation;
use App\Services\Publisher\ToolFailure;

class CheckTitleTool extends ChannelTool
{
    // Lo que Mercado Libre y los buscadores castigan o rechazan en un título.
    const FORBIDDEN = ['envío gratis', 'envio gratis', 'oferta', 'descuento', 'promoción', 'promocion', 'liquidación', 'liquidacion', 'barato', 'el mejor', 'cuotas', 'whatsapp', 'instagram'];

    public function name(): string
    {
        return 'check_title';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Revisa un título antes de guardarlo: largo máximo del canal, MAYÚSCULAS excesivas, palabras promocionales prohibidas (oferta, envío gratis…), teléfonos, links y símbolos. Para "mercadolibre" pasa category_id; para "site" evalúa el título SEO (máx. 60).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'channel' => $this->channelProperty(),
                    'title' => ['type' => 'string'],
                    'category_id' => ['type' => 'string', 'description' => 'Obligatorio para mercadolibre: da el largo máximo.'],
                ],
                'required' => ['channel', 'title'],
            ],
        ];
    }

    public function run(array $input, PublisherConversation $conversation): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw new ToolFailure('Falta title.');
        }

        $channel = $this->channel($input);
        $max = 60;

        if ($channel->platform() === 'mercadolibre') {
            $categoryId = trim((string) ($input['category_id'] ?? ''));
            if ($categoryId === '') {
                throw new ToolFailure('Para mercadolibre falta category_id.');
            }
            $max = (int) $this->guard(fn () => $channel->categoryRules($categoryId))['max_title_length'];
        }

        $issues = [];
        $length = mb_strlen($title);
        if ($length > $max) {
            $issues[] = "Mide {$length} caracteres; el máximo es {$max}. Quita " . ($length - $max) . '.';
        }

        $letters = preg_replace('/[^\p{L}]/u', '', $title);
        if (mb_strlen($letters) > 8 && mb_strtoupper($letters) === $letters) {
            $issues[] = 'Está todo en MAYÚSCULAS; usa mayúscula inicial en cada palabra importante.';
        }

        $lower = mb_strtolower($title);
        foreach (self::FORBIDDEN as $word) {
            if (str_contains($lower, $word)) {
                $issues[] = "Contiene «{$word}», que no se permite en títulos.";
            }
        }

        if (preg_match('/https?:|www\.|\.cl\b|\.com\b|\+?\d[\d\s-]{7,}/i', $title)) {
            $issues[] = 'No incluyas links ni teléfonos.';
        }
        if (preg_match('/[!¡?¿*#$%@_=+<>{}\[\]|~^]/u', $title)) {
            $issues[] = 'Quita símbolos especiales (! ? * # $ % @ …).';
        }
        if (preg_match('/\b(\p{L}+)\s+\1\b/iu', $title)) {
            $issues[] = 'Repite una palabra seguida; no ayuda al SEO.';
        }

        return ['ok' => !$issues, 'length' => $length, 'max_length' => $max, 'issues' => $issues];
    }
}
