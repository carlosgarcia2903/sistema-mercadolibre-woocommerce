<?php

namespace Tests\Feature\Publisher;

use App\Jobs\RunPublisherTurn;
use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Services\Publisher\PublisherAgent;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;

class PublisherJobTest extends PublisherTestCase
{
    protected function conversation(): PublisherConversation
    {
        $c = PublisherConversation::create([]);
        app(PublisherAgent::class)->addUserMessage($c, 'body bebé algodón, $9.990');

        return $c;
    }

    protected function apiError(int $status, string $type, string $message): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode([
            'type' => 'error', 'error' => ['type' => $type, 'message' => $message],
        ]));
    }

    public function test_a_successful_turn_leaves_the_conversation_idle(): void
    {
        $this->fakeClaude([$this->claude([$this->text('¿Cuánto cuesta?')])]);
        $c = $this->conversation();

        RunPublisherTurn::dispatchSync($c->id);

        $c->refresh();
        $this->assertSame('idle', $c->state);
        $this->assertNull($c->error);
        $this->assertSame(2, $c->messages()->count());
    }

    public function test_an_invalid_api_key_is_reported_without_retrying(): void
    {
        $this->fakeClaude([$this->apiError(401, 'authentication_error', 'invalid x-api-key')]);
        $c = $this->conversation();

        RunPublisherTurn::dispatchSync($c->id);

        $c->refresh();
        $this->assertSame('error', $c->state);
        $this->assertStringContainsString('ANTHROPIC_API_KEY', $c->error);
        $this->assertCount(1, $this->anthropicRequests);
    }

    public function test_a_rate_limit_is_rethrown_so_the_queue_retries_and_ends_in_a_friendly_error(): void
    {
        $this->fakeClaude([$this->apiError(429, 'rate_limit_error', 'slow down')]);
        $c = $this->conversation();

        $job = new RunPublisherTurn($c->id);
        try {
            $job->handle(app(PublisherAgent::class));
            $this->fail('Debió relanzar el error transitorio');
        } catch (RateLimitException $e) {
            $this->assertSame('running', $c->fresh()->state);
        }

        $job->failed($e);
        $this->assertSame('error', $c->fresh()->state);
        $this->assertStringContainsString('límite de uso', $c->fresh()->error);
    }

    public function test_budget_and_missing_key_errors_are_shown_to_the_user(): void
    {
        config(['publisher.conversation_budget_usd' => 0.01]);
        $c = $this->conversation();
        $c->messages()->create(['role' => 'assistant', 'content' => [$this->text('x')], 'cost_usd' => 0.5]);
        app(PublisherAgent::class)->addUserMessage($c, 'más');
        $this->fakeClaude([]);

        RunPublisherTurn::dispatchSync($c->id);

        $this->assertSame('error', $c->fresh()->state);
        $this->assertStringContainsString('tope', $c->fresh()->error);
    }

    public function test_the_job_ignores_a_deleted_conversation(): void
    {
        $this->fakeClaude([]);

        RunPublisherTurn::dispatchSync(99999);

        $this->assertCount(0, $this->anthropicRequests);
    }

    public function test_required_attributes_tool_marks_what_claude_must_send(): void
    {
        $this->fakeMercadoLibre();
        $this->fakeClaude([
            $this->claude([$this->toolUse('a', 'get_required_attributes', ['channel' => 'mercadolibre', 'category_id' => 'MLC10209'])], 'tool_use'),
            $this->claude([$this->text('ok')]),
        ]);
        $c = $this->conversation();

        RunPublisherTurn::dispatchSync($c->id);

        $out = json_decode($this->sentBody(1)['messages'][2]['content'][0]['content'], true);
        $required = collect($out['required'])->keyBy('id');

        $this->assertEqualsCanonicalizing(['BRAND', 'MODEL', 'GENDER', 'GTIN', 'EMPTY_GTIN_REASON'], $required->keys()->all());
        $this->assertTrue($required['GENDER']['fixed_single_value']);
        $this->assertTrue($required['GENDER']['must_use_value_id']);
        $this->assertTrue($required['GTIN']['conditional']);
        $this->assertSame('17055160', collect($required['EMPTY_GTIN_REASON']['values'])->firstWhere('name', 'El producto no tiene código registrado')['id']);
        $this->assertSame(['COLOR', 'SIZE'], $out['from_variants']);
        $this->assertNotContains('AGE_GROUP', array_column($out['optional_useful'], 'id'));
        $this->assertContains('SLEEVE_TYPE', array_column($out['optional_useful'], 'id'));
    }

    public function test_publisher_try_runs_a_turn_and_prints_the_draft_and_cost(): void
    {
        $this->fakeMercadoLibre();
        $this->fakeClaude([
            $this->claude([$this->toolUse('t', 'save_draft', $this->validDraft())], 'tool_use'),
            $this->claude([$this->text('Borrador listo.')]),
        ]);
        $photo = UploadedFile::fake()->image('p.jpg', 600, 600);

        $this->artisan('publisher:try', ['text' => 'body bebé', '--image' => [$photo->getPathname()]])
            ->expectsOutputToContain('Borrador guardado: versión 1')
            ->expectsOutputToContain('Borrador listo.')
            ->assertSuccessful();

        $this->assertSame(1, ListingDraft::count());
        $first = $this->sentBody(0)['messages'][0]['content'];
        $this->assertSame('image', $first[0]['type']);
    }

    public function test_publisher_try_requires_input(): void
    {
        $this->artisan('publisher:try')->assertFailed();
    }

    public function test_a_missing_credit_balance_is_explained_in_plain_spanish(): void
    {
        $this->fakeClaude([$this->apiError(400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.')]);
        $c = $this->conversation();

        RunPublisherTurn::dispatchSync($c->id);

        $c->refresh();
        $this->assertSame('error', $c->state);
        $this->assertStringContainsString('no tiene saldo', $c->error);
        $this->assertStringNotContainsString('{', $c->error);        // sin volcar el JSON crudo
        $this->assertCount(1, $this->anthropicRequests);              // no se reintenta
    }

    public function test_other_bad_requests_show_only_the_error_text_not_the_raw_json(): void
    {
        $this->fakeClaude([$this->apiError(400, 'invalid_request_error', 'messages.0.content: Input should be a valid list')]);
        $c = $this->conversation();

        RunPublisherTurn::dispatchSync($c->id);

        $this->assertSame('Claude rechazó la solicitud: messages.0.content: Input should be a valid list', $c->fresh()->error);
    }
}

