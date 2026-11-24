<?php

namespace Tests\Feature\Publisher;

use Anthropic\Client;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Base de los tests del publicador: Claude se simula con un transporte HTTP falso
 * (cero créditos) y Mercado Libre con Http::fake usando respuestas reales.
 */
abstract class PublisherTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    protected array $anthropicRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config([
            'catalog.image_disk' => 'public',
            'services.mercadolibre.token' => 'fake-token',
            'services.mercadolibre.refresh_token' => 'fake-refresh',
            'services.mercadolibre.url' => 'https://api.mercadolibre.com',
            'publisher.model' => 'claude-opus-5-5',
            'publisher.effort' => 'high',
            'publisher.max_iterations' => 8,
            'publisher.daily_budget_usd' => 100,
            'publisher.conversation_budget_usd' => 100,
            'publisher.strict_tools' => false,
        ]);
        Http::preventStrayRequests();
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/ml/{$name}.json")), true);
    }

    protected function fakeMercadoLibre(): void
    {
        Http::fake([
            '*/domain_discovery/search*' => Http::response($this->fixture('domain_discovery')),
            '*/categories/MLC10209/attributes' => Http::response($this->fixture('category_attributes_MLC10209')),
            '*/categories/MLC10209' => Http::response($this->fixture('category_MLC10209')),
        ]);
    }

    /** Respuesta de la API de mensajes de Claude. */
    protected function claude(array $content, string $stop = 'end_turn', array $usage = [], ?array $stopDetails = null): Response
    {
        static $n = 0;

        return new Response(200, ['content-type' => 'application/json'], json_encode(array_filter([
            'id' => 'msg_' . ++$n,
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => $content,
            'stop_reason' => $stop,
            'stop_sequence' => null,
            'stop_details' => $stopDetails,
            'usage' => $usage + ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ], fn ($v) => $v !== null || false)));
    }

    protected function toolUse(string $id, string $name, array $input): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];
    }

    protected function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /** Registra el Client falso en el contenedor con las respuestas dadas, en orden. */
    protected function fakeClaude(array $responses): void
    {
        $this->anthropicRequests = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->anthropicRequests));

        app()->instance(Client::class, new Client(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new Guzzle(['handler' => $stack, 'http_errors' => false]), 'maxRetries' => 0],
        ));
    }

    protected function sentBody(int $index): array
    {
        return json_decode((string) $this->anthropicRequests[$index]['request']->getBody(), true);
    }

    protected function validDraft(array $merge = []): array
    {
        $draft = [
            'product' => [
                'name' => 'Body Algodón Manga Larga',
                'brand' => 'GYC',
                'material' => null,
                'gender' => 'unisex',
                'age_group' => 'bebe',
                'description' => 'Body de manga larga para bebé.',
                'variants' => [
                    ['size' => '0-3 meses', 'color' => 'Blanco', 'price' => 9990, 'stock' => null, 'sku' => null],
                    ['size' => '3-6 meses', 'color' => 'Blanco', 'price' => 9990, 'stock' => null, 'sku' => null],
                ],
            ],
            'channels' => [
                'site' => [
                    'focus_keyword' => 'body bebé algodón',
                    'seo_title' => 'Body Bebé Algodón Manga Larga | GYC',
                    'meta_description' => 'Body de manga larga para bebé, cómodo y fácil de poner. Disponible en varias tallas con envío a todo Chile.',
                    'slug' => 'body-bebe-algodon-manga-larga',
                    'description_html' => '<h2>Body para bebé</h2><p>Cómodo para el día a día.</p>',
                    'bullets' => ['Manga larga', 'Cierre cómodo', 'Varias tallas'],
                    'faq' => [['question' => '¿Qué tallas hay?', 'answer' => 'De 0 a 6 meses.']],
                ],
                'mercadolibre' => [
                    'family_name' => 'Body Bebé Algodón Manga Larga',
                    'category_id' => 'MLC10209',
                    'attributes' => [
                        ['id' => 'BRAND', 'value_id' => null, 'value_name' => 'GYC'],
                        ['id' => 'MODEL', 'value_id' => null, 'value_name' => 'Clásico'],
                        ['id' => 'EMPTY_GTIN_REASON', 'value_id' => '17055160', 'value_name' => null],
                    ],
                    'description' => 'Body de manga larga para bebé, disponible en dos tallas.',
                    'listing_type_id' => 'gold_special',
                ],
            ],
            'open_questions' => ['¿De qué material es?'],
        ];

        return array_replace($draft, $merge);
    }
}
