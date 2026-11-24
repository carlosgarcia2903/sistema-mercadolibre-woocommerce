<?php

namespace Tests\Feature\Publisher;

use Anthropic\Client;
use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Services\ImageService;
use App\Services\Publisher\BudgetExceededException;
use App\Services\Publisher\Cost;
use App\Services\Publisher\MissingApiKeyException;
use App\Services\Publisher\PublisherAgent;
use App\Services\Publisher\PublisherException;
use App\Services\Publisher\TurnLimitException;
use Illuminate\Http\UploadedFile;

class PublisherAgentTest extends PublisherTestCase
{
    protected function agent(): PublisherAgent
    {
        return app(PublisherAgent::class);
    }

    protected function conversation(string $text = 'body bebé algodón, $9.990', array $images = []): PublisherConversation
    {
        $c = PublisherConversation::create([]);
        $this->agent()->addUserMessage($c, $text, $images);

        return $c;
    }

    public function test_a_text_turn_is_stored_with_cost_and_a_well_formed_request(): void
    {
        $this->fakeClaude([$this->claude([$this->text('¿Cuánto cuesta cada talla?')])]);
        $c = $this->conversation();

        $this->agent()->run($c);

        $rows = $c->messages()->get();
        $this->assertCount(2, $rows);
        $this->assertSame('¿Cuánto cuesta cada talla?', $rows[1]->text());
        $this->assertSame(Cost::usd('claude-opus-5-5', 1000, 200), (float) $rows[1]->cost_usd);
        $this->assertSame('end_turn', $rows[1]->stop_reason);
        $this->assertSame('body bebé algodón, $9.990', $c->fresh()->title);

        $body = $this->sentBody(0);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame(16000, $body['max_tokens']);
        $this->assertSame(['effort' => 'high'], $body['output_config']);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertStringContainsString('G&C Confecciones', $body['system'][0]['text']);
        $this->assertSame(
            ['find_similar_products', 'suggest_category', 'get_required_attributes', 'check_title', 'save_draft'],
            array_column($body['tools'], 'name')
        );
        $this->assertSame('string', $body['tools'][1]['input_schema']['properties']['query']['type']);
        $this->assertSame(['site', 'mercadolibre'], $body['tools'][1]['input_schema']['properties']['channel']['enum']);
        $this->assertArrayNotHasKey('strict', $body['tools'][0]);
        // Opus 5.5: sin temperature ni thinking explícito ni tool_choice forzado.
        foreach (['temperature', 'top_p', 'top_k', 'thinking', 'tool_choice'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $body);
        }
    }

    public function test_strict_tools_can_be_enabled(): void
    {
        config(['publisher.strict_tools' => true]);
        $this->fakeClaude([$this->claude([$this->text('ok')])]);

        $this->agent()->run($this->conversation());

        $this->assertTrue($this->sentBody(0)['tools'][0]['strict']);
    }

    public function test_full_tool_loop_saves_a_draft_and_preserves_thinking_blocks(): void
    {
        $this->fakeMercadoLibre();
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'SIG-ABC'];

        $this->fakeClaude([
            $this->claude([
                $thinking,
                $this->text('Reviso lo que ya existe y la categoría.'),
                $this->toolUse('toolu_1', 'find_similar_products', ['query' => 'body algodón']),
                $this->toolUse('toolu_2', 'suggest_category', ['channel' => 'mercadolibre', 'query' => 'body bebé algodón']),
            ], 'tool_use'),
            $this->claude([$this->toolUse('toolu_3', 'save_draft', $this->validDraft())], 'tool_use'),
            $this->claude([$this->text('Listo: dejé el borrador v1. Falta confirmar el material.')]),
        ]);
        $c = $this->conversation();

        $this->agent()->run($c);

        $draft = ListingDraft::first();
        $this->assertNotNull($draft);
        $this->assertSame(1, $draft->version);
        $this->assertSame($c->id, $draft->conversation_id);
        $this->assertSame('MLC10209', $draft->payload['channels']['mercadolibre']['category_id']);
        $this->assertSame(ListingDraft::hashOf($draft->payload), $draft->payload_hash);

        $this->assertCount(3, $this->anthropicRequests);

        // 2.º request: historial = usuario, asistente (con thinking tal cual) y UN mensaje con los DOS resultados.
        $second = $this->sentBody(1)['messages'];
        $this->assertCount(3, $second);
        // El SDK reordena las claves; lo que importa es que el bloque llegue idéntico.
        $this->assertEquals($thinking, $second[1]['content'][0]);
        $this->assertSame(['toolu_1', 'toolu_2'], array_column($second[2]['content'], 'tool_use_id'));
        $this->assertSame('tool_result', $second[2]['content'][0]['type']);
        $this->assertStringContainsString('MLC10209', $second[2]['content'][1]['content']);
        $this->assertStringContainsString('max_title_length', $second[2]['content'][1]['content']);

        // 3.er request: resultado de save_draft.
        $third = $this->sentBody(2)['messages'];
        $this->assertStringContainsString('"saved":true', end($third)['content'][0]['content']);

        // Los resultados de herramientas no se muestran en el chat.
        $this->assertSame(['user', 'assistant'], $c->messages()->where('visible', true)->pluck('role')->unique()->values()->all());
        $this->assertSame(3, $c->messages()->where('role', 'assistant')->count());
        $this->assertGreaterThan(0, $c->costUsd());
    }

    public function test_an_invalid_draft_is_rejected_and_the_agent_can_correct_it(): void
    {
        $this->fakeMercadoLibre();
        $bad = $this->validDraft();
        $bad['channels']['mercadolibre']['family_name'] = str_repeat('Body Bebé ', 8);

        $this->fakeClaude([
            $this->claude([$this->toolUse('toolu_1', 'save_draft', $bad)], 'tool_use'),
            $this->claude([$this->toolUse('toolu_2', 'save_draft', $this->validDraft())], 'tool_use'),
            $this->claude([$this->text('Corregido.')]),
        ]);
        $c = $this->conversation();

        $this->agent()->run($c);

        $error = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertTrue($error['is_error']);
        $this->assertStringContainsString('NO se guardó', $error['content']);
        $this->assertStringContainsString('el máximo de la categoría es 60', $error['content']);

        $this->assertSame(1, ListingDraft::count());
        $this->assertSame(1, ListingDraft::first()->version);
    }

    public function test_each_save_creates_a_new_version(): void
    {
        $this->fakeMercadoLibre();
        $this->fakeClaude([
            $this->claude([$this->toolUse('t1', 'save_draft', $this->validDraft())], 'tool_use'),
            $this->claude([$this->toolUse('t2', 'save_draft', $this->validDraft())], 'tool_use'),
            $this->claude([$this->text('ok')]),
        ]);

        $this->agent()->run($this->conversation());

        $this->assertSame([1, 2], ListingDraft::orderBy('version')->pluck('version')->all());
    }

    public function test_tool_errors_go_back_to_claude_instead_of_breaking_the_turn(): void
    {
        $this->fakeMercadoLibre();
        $this->fakeClaude([
            $this->claude([
                $this->toolUse('a', 'suggest_category', ['channel' => 'falabella', 'query' => 'body']),
                $this->toolUse('b', 'no_existe', []),
                $this->toolUse('c', 'check_title', ['channel' => 'mercadolibre', 'title' => 'OFERTA BODY BEBE ENVIO GRATIS!!!', 'category_id' => 'MLC10209']),
            ], 'tool_use'),
            $this->claude([$this->text('Entendido.')]),
        ]);

        $this->agent()->run($this->conversation());

        $results = $this->sentBody(1)['messages'][2]['content'];
        $this->assertTrue($results[0]['is_error']);
        $this->assertStringContainsString('no disponible', $results[0]['content']);
        $this->assertTrue($results[1]['is_error']);
        $this->assertStringContainsString('No existe la herramienta', $results[1]['content']);
        $this->assertArrayNotHasKey('is_error', $results[2]);
        $check = json_decode($results[2]['content'], true);
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('MAYÚSCULAS', implode(' ', $check['issues']));
        $this->assertStringContainsString('envio gratis', implode(' ', $check['issues']));
    }

    public function test_channel_http_failures_become_tool_errors(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['message' => 'boom'], 500)]);
        $this->fakeClaude([
            $this->claude([$this->toolUse('a', 'suggest_category', ['channel' => 'mercadolibre', 'query' => 'body'])], 'tool_use'),
            $this->claude([$this->text('ok')]),
        ]);

        $this->agent()->run($this->conversation());

        $result = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('HTTP 500', $result['content']);
    }

    public function test_find_similar_products_reads_the_catalog(): void
    {
        $p = \App\Models\Product::create(['name' => 'Body Algodón Orgánico', 'brand' => 'GYC', 'material' => '100% algodón', 'source' => 'catalogo', 'price' => 0]);
        $p->variants()->create(['size' => 'RN', 'color' => '', 'sale_price' => 8990]);
        $this->fakeClaude([
            $this->claude([$this->toolUse('a', 'find_similar_products', ['query' => 'body algodón'])], 'tool_use'),
            $this->claude([$this->text('ok')]),
        ]);

        $this->agent()->run($this->conversation());

        $out = json_decode($this->sentBody(1)['messages'][2]['content'][0]['content'], true);
        $this->assertSame('Body Algodón Orgánico', $out['matches'][0]['name']);
        $this->assertSame('100% algodón', $out['matches'][0]['material']);
        $this->assertSame([8990, 8990], $out['matches'][0]['price_range']);
    }

    public function test_attached_photos_are_sent_as_base64_image_blocks_before_the_text(): void
    {
        $this->fakeClaude([$this->claude([$this->text('Veo un body blanco.')])]);
        $c = PublisherConversation::create([]);
        $path = app(ImageService::class)->storeChatImage($c, UploadedFile::fake()->image('foto.png', 400, 400));
        $this->agent()->addUserMessage($c, 'Crea la publicación', [$path]);

        $this->agent()->run($c);

        $content = $this->sentBody(0)['messages'][0]['content'];
        $this->assertSame('image', $content[0]['type']);
        $this->assertSame('base64', $content[0]['source']['type']);
        $this->assertSame('image/jpeg', $content[0]['source']['media_type']);
        $this->assertNotEmpty(base64_decode($content[0]['source']['data'], true));
        $this->assertSame(['type' => 'text', 'text' => 'Crea la publicación'], $content[1]);
        $this->assertStringStartsWith("publisher/{$c->id}/", $path);
    }

    public function test_the_daily_budget_stops_the_turn_before_calling_the_api(): void
    {
        config(['publisher.daily_budget_usd' => 1.0]);
        $this->fakeClaude([$this->claude([$this->text('no debería llegar')])]);

        $other = PublisherConversation::create([]);
        $other->messages()->create(['role' => 'assistant', 'content' => [$this->text('x')], 'cost_usd' => 1.2]);
        $c = $this->conversation();

        try {
            $this->agent()->run($c);
            $this->fail('Debió lanzar BudgetExceededException');
        } catch (BudgetExceededException $e) {
            $this->assertStringContainsString('tope diario', $e->getMessage());
        }

        $this->assertCount(0, $this->anthropicRequests);
    }

    public function test_the_conversation_budget_is_enforced(): void
    {
        config(['publisher.conversation_budget_usd' => 0.5]);
        $this->fakeClaude([$this->claude([$this->text('no')])]);
        $c = $this->conversation();
        $c->messages()->create(['role' => 'assistant', 'content' => [$this->text('x')], 'cost_usd' => 0.6]);
        $this->agent()->addUserMessage($c, 'otra cosa');

        $this->expectException(BudgetExceededException::class);
        $this->agent()->run($c);
    }

    public function test_the_tool_loop_is_capped(): void
    {
        config(['publisher.max_iterations' => 2]);
        $loop = fn ($id) => $this->claude([$this->toolUse($id, 'find_similar_products', ['query' => 'body'])], 'tool_use');
        $this->fakeClaude([$loop('a'), $loop('b'), $loop('c')]);
        $c = $this->conversation();

        try {
            $this->agent()->run($c);
            $this->fail('Debió lanzar TurnLimitException');
        } catch (TurnLimitException $e) {
            $this->assertStringContainsString('demasiadas vueltas', $e->getMessage());
        }

        $this->assertCount(2, $this->anthropicRequests);
        // El historial queda válido (cada tool_use tiene su resultado) para poder seguir después.
        $this->assertSame('user', $c->messages()->reorder('id', 'desc')->first()->role);
    }

    public function test_a_refusal_is_reported_with_its_category(): void
    {
        $this->fakeClaude([$this->claude([], 'refusal', stopDetails: ['type' => 'refusal', 'category' => 'cyber', 'explanation' => 'x'])]);
        $c = $this->conversation();

        try {
            $this->agent()->run($c);
            $this->fail('Debió lanzar PublisherException');
        } catch (PublisherException $e) {
            $this->assertStringContainsString('declinó', $e->getMessage());
            $this->assertStringContainsString('cyber', $e->getMessage());
        }

        // Un mensaje vacío del asistente rompería la siguiente solicitud: queda con marcador.
        $last = $c->messages()->reorder('id', 'desc')->first();
        $this->assertSame('assistant', $last->role);
        $this->assertNotEmpty($last->content);
    }

    public function test_max_tokens_without_a_tool_call_is_an_error(): void
    {
        $this->fakeClaude([$this->claude([$this->text('texto cortado…')], 'max_tokens')]);

        $this->expectException(PublisherException::class);
        $this->expectExceptionMessage('se cortó');
        $this->agent()->run($this->conversation());
    }

    public function test_a_truncated_tool_call_is_answered_with_an_error_and_retried(): void
    {
        $this->fakeClaude([
            $this->claude([$this->toolUse('a', 'save_draft', ['product' => []])], 'max_tokens'),
            $this->claude([$this->text('Lo haré por partes.')]),
        ]);

        $this->agent()->run($this->conversation());

        $result = $this->sentBody(1)['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('se cortó', $result['content']);
        $this->assertSame(0, ListingDraft::count());
    }

    public function test_an_interrupted_turn_resumes_without_repeating_the_api_call(): void
    {
        $this->fakeMercadoLibre();
        $this->fakeClaude([$this->claude([$this->text('Seguimos.')])]);
        $c = $this->conversation();
        $c->messages()->create([
            'role' => 'assistant', 'stop_reason' => 'tool_use',
            'content' => [$this->toolUse('toolu_9', 'suggest_category', ['channel' => 'mercadolibre', 'query' => 'body'])],
        ]);

        $this->agent()->run($c);

        $this->assertCount(1, $this->anthropicRequests);
        $messages = $this->sentBody(0)['messages'];
        $this->assertSame('toolu_9', $messages[2]['content'][0]['tool_use_id']);
        $this->assertStringContainsString('MLC10209', $messages[2]['content'][0]['content']);
    }

    public function test_nothing_happens_when_the_assistant_already_answered(): void
    {
        $this->fakeClaude([]);
        $c = $this->conversation();
        $c->messages()->create(['role' => 'assistant', 'stop_reason' => 'end_turn', 'content' => [$this->text('hola')]]);

        $this->agent()->run($c);

        $this->assertCount(0, $this->anthropicRequests);
    }

    public function test_a_missing_api_key_gives_a_clear_error(): void
    {
        app()->forgetInstance(Client::class);
        config(['services.anthropic.key' => '']);

        $this->expectException(MissingApiKeyException::class);
        $this->agent()->run($this->conversation());
    }

    public function test_an_empty_conversation_cannot_run(): void
    {
        $this->expectException(PublisherException::class);
        $this->agent()->run(PublisherConversation::create([]));
    }
}
