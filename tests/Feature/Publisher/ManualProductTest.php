<?php

namespace Tests\Feature\Publisher;

use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** Crear un producto con el formulario (sin IA) y después seguirlo por chat. */
class ManualProductTest extends PublisherTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAs(User::factory()->create());
        config(['app.url' => 'https://sistema.gycconfecciones.cl', 'site.public_url' => 'https://gycconfecciones.cl', 'site.api_token' => 'tok']);
        $this->fakeMercadoLibre();
    }

    protected function manual(): PublisherConversation
    {
        $id = $this->postJson('/publicador/manual')->assertCreated()->json('id');

        return PublisherConversation::findOrFail($id);
    }

    protected function photo(int $side = 700, string $name = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, $side, $side);
    }

    public function test_creating_a_manual_product_makes_a_blank_manual_draft(): void
    {
        $c = $this->manual();
        $draft = $c->drafts()->first();

        $this->assertSame('Producto manual', $c->title);
        $this->assertSame(['manual', 1, 'draft', false], [$draft->source, $draft->version, $draft->status, $draft->seen_by_ai]);
        $this->assertSame(['site', 'mercadolibre'], array_keys($draft->payload['channels']));
        $this->assertSame('gold_special', $draft->payload['channels']['mercadolibre']['listing_type_id']);
        $this->assertCount(1, $draft->payload['product']['variants']);
        $this->assertSame(ListingDraft::hashOf($draft->payload), $draft->payload_hash);
    }

    public function test_creating_one_requires_authentication(): void
    {
        auth()->logout();

        $this->postJson('/publicador/manual')->assertUnauthorized();
    }

    public function test_a_blank_form_shows_what_is_missing_and_cannot_be_approved(): void
    {
        $c = $this->manual();

        $draft = $this->getJson("/publicador/conversations/{$c->id}")->json('draft');

        $this->assertFalse($draft['approvable']);
        $this->assertNotEmpty($draft['validation']['product']['errors']);
        $this->assertNotEmpty($draft['validation']['site']['errors']);
        $this->assertStringContainsString('falta category_id', implode(' ', $draft['validation']['mercadolibre']['errors']));
        $this->postJson("/publicador/drafts/{$draft['id']}/approve")->assertStatus(422);
    }

    public function test_photos_uploaded_from_the_form_go_to_a_hidden_message(): void
    {
        $c = $this->manual();

        $json = $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo(), $this->photo(800, 'b.png')]])->assertOk()->json();

        $this->assertCount(2, $json['photos']);
        $this->assertSame([true, true], array_column($json['photos'], 'removable'));
        $this->assertCount(2, $json['images']);
        $this->assertSame([], $json['messages']);                                      // no aparecen en el chat
        $this->assertSame(1, $c->messages()->where('visible', false)->count());
        foreach ($json['photos'] as $p) {
            Storage::disk('public')->assertExists($p['path']);
        }
    }

    public function test_form_photos_must_meet_the_publishing_minimum_and_the_limit(): void
    {
        $c = $this->manual();

        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo(300)]])
            ->assertStatus(422)->assertJsonValidationErrors('images');                 // chat acepta 200 px; el formulario exige 500
        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [UploadedFile::fake()->createWithContent('x.jpg', 'no es imagen')]])->assertStatus(422);

        config(['catalog.images.max_per_product' => 2]);
        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo(), $this->photo()]])->assertOk();
        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo()]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Máximo 2'));
        $this->assertSame(0, count(Storage::disk('public')->files("publisher/{$c->id}")) - 2);
    }

    public function test_a_failing_photo_leaves_no_orphans(): void
    {
        $c = $this->manual();

        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo(), UploadedFile::fake()->createWithContent('mala.jpg', 'no es imagen')]])->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->files("publisher/{$c->id}"));
        $this->assertSame(0, $c->messages()->count());
    }

    public function test_only_form_photos_can_be_removed(): void
    {
        $c = $this->manual();
        // Una foto del chat (mensaje visible) y dos del formulario.
        $chatPath = app(\App\Services\ImageService::class)->storeChatImage($c, $this->photo(600));
        $c->messages()->create(['role' => 'user', 'content' => [$this->text('hola')], 'images' => [$chatPath]]);
        $form = $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo(), $this->photo()]])->json('photos');
        $formPaths = array_values(array_map(fn ($p) => $p['path'], array_filter($form, fn ($p) => $p['removable'])));

        $this->assertSame([false, true, true], array_column($form, 'removable'));
        $this->deleteJson("/publicador/conversations/{$c->id}/images", ['path' => $chatPath])->assertStatus(422);
        Storage::disk('public')->assertExists($chatPath);

        $after = $this->deleteJson("/publicador/conversations/{$c->id}/images", ['path' => $formPaths[0]])->assertOk()->json('photos');
        $this->assertCount(2, $after);
        Storage::disk('public')->assertMissing($formPaths[0]);

        $this->deleteJson("/publicador/conversations/{$c->id}/images", ['path' => $formPaths[1]])->assertOk();
        $this->assertSame(1, $c->messages()->count());                                  // al quedar vacío, el mensaje oculto se borra
        $this->deleteJson("/publicador/conversations/{$c->id}/images", ['path' => 'publisher/1/inventada.jpg'])->assertStatus(422);
        $this->deleteJson("/publicador/conversations/{$c->id}/images", [])->assertStatus(422);
    }

    public function test_photos_cannot_change_while_claude_is_working(): void
    {
        $c = $this->manual();
        $c->update(['state' => 'running']);

        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo()]])->assertStatus(409);
        $this->deleteJson("/publicador/conversations/{$c->id}/images", ['path' => 'x'])->assertStatus(409);
    }

    public function test_the_category_search_returns_suggestions_for_mercado_libre(): void
    {
        $rows = $this->getJson('/publicador/channels/mercadolibre/categories?q=body bebe algodon')->assertOk()->json('data');

        $this->assertSame('MLC10209', $rows[0]['id']);
        $this->assertSame('Bodys y Enteritos', $rows[0]['name']);
    }

    public function test_the_category_search_ignores_short_text_and_rejects_unknown_or_category_less_channels(): void
    {
        $this->assertSame([], $this->getJson('/publicador/channels/mercadolibre/categories?q=ab')->json('data'));
        $this->getJson('/publicador/channels/amazon/categories?q=body bebe')->assertNotFound();
        $this->getJson('/publicador/channels/site/categories?q=body bebe')->assertStatus(422);
    }

    public function test_a_failing_category_search_answers_with_a_clear_message(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->getJson('/publicador/channels/mercadolibre/categories?q=body bebe')->assertStatus(502)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'No se pudo consultar'));
    }

    public function test_picking_a_category_loads_its_attributes_for_the_form(): void
    {
        $c = $this->manual();
        $draft = $c->drafts()->first();
        $payload = $draft->payload;
        $payload['channels']['mercadolibre']['category_id'] = 'MLC10209';

        $json = $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $payload])->assertOk()->json('draft');

        $this->assertSame(60, $json['mercadolibre']['rules']['max_title_length']);
        $this->assertContains('BRAND', array_column($json['mercadolibre']['attributes'], 'id'));
    }

    public function test_a_manual_product_can_be_completed_approved_and_published_without_any_ai(): void
    {
        $c = $this->manual();
        $draft = $c->drafts()->first();
        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo()]])->assertOk();

        $form = $this->validDraft();                                                    // lo que el dueño escribiría en el formulario
        foreach ($form['product']['variants'] as &$v) {
            $v['stock'] = 5;
        }
        unset($v);
        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $form])->assertOk();
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])->assertOk();   // solo en el sitio por ahora

        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertOk();
        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'site'])->assertOk()->assertJsonPath('draft.publish.site.state', 'done');

        $item = $this->getJson('/api/v1/products/body-bebe-algodon-manga-larga', ['Authorization' => 'Bearer tok'])->assertOk()->json('data');
        $this->assertSame('Body Algodón Manga Larga', $item['name']);
        $this->assertCount(1, $item['images']);
        $this->assertCount(0, \App\Models\ChannelListing::where('platform', 'mercadolibre')->get());
        $this->assertSame(0, $c->messages()->where('visible', true)->count());           // todo sin chat
    }

    public function test_after_filling_the_form_the_chat_picks_up_the_draft_and_the_photos(): void
    {
        $c = $this->manual();
        $draft = $c->drafts()->first();
        $this->postJson("/publicador/conversations/{$c->id}/images", ['images' => [$this->photo()]])->assertOk();
        $form = $this->validDraft();
        $form['product']['name'] = 'Body hecho a mano';
        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $form])->assertOk();

        $this->fakeClaude([$this->claude([$this->text('Veo tu borrador y la foto; ¿qué cambio?')])]);
        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'ahora mejora el título de Mercado Libre'])->assertOk();

        $messages = $this->sentBody(0)['messages'];
        $texts = collect($messages)->flatMap(fn ($m) => collect($m['content'])->pluck('text'))->filter()->implode(' || ');
        $this->assertStringContainsString('[Nota del sistema]', $texts);
        $this->assertStringContainsString('Body hecho a mano', $texts);                // Claude recibe el formulario
        $this->assertTrue(collect($messages)->flatMap(fn ($m) => $m['content'])->contains(fn ($b) => ($b['type'] ?? null) === 'image'));   // y ve la foto
        $this->assertSame(1, $c->messages()->where('role', 'assistant')->count());
    }
}
