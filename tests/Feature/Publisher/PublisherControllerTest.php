<?php

namespace Tests\Feature\Publisher;

use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

class PublisherControllerTest extends PublisherTestCase
{
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create(['name' => 'Carlos']);
        $this->actingAs($this->user);
        $this->fakeMercadoLibre();
    }

    protected function conversationWithDraft(array $draftAttrs = []): array
    {
        $c = PublisherConversation::create(['title' => 'Body algodón']);
        $c->messages()->create(['role' => 'user', 'content' => [$this->text('Crea el body')]]);
        $draft = $c->drafts()->create($draftAttrs + [
            'version' => 1, 'source' => 'ai', 'status' => 'draft',
            'payload' => $this->validDraft(),
            'payload_hash' => ListingDraft::hashOf($this->validDraft()),
        ]);

        return [$c, $draft];
    }

    public function test_requires_authentication(): void
    {
        auth()->logout();

        $this->get('/publicador')->assertRedirect('/login');
        $this->postJson('/publicador/conversations')->assertUnauthorized();
    }

    public function test_index_lists_conversations(): void
    {
        [$c] = $this->conversationWithDraft();

        $this->get('/publicador?c=' . $c->id)->assertInertia(fn (Assert $page) => $page
            ->component('Publicador/Index')
            ->where('activeId', $c->id)
            ->has('conversations', 1)
            ->where('conversations.0.title', 'Body algodón')
            ->where('conversations.0.has_draft', true)
            ->where('options.channels', ['site', 'mercadolibre']));
    }

    public function test_store_creates_a_conversation_for_the_user(): void
    {
        $this->postJson('/publicador/conversations')->assertCreated()->assertJsonPath('state', 'idle');

        $this->assertSame($this->user->id, PublisherConversation::first()->user_id);
    }

    public function test_show_returns_chat_messages_without_tool_results_and_groups_tools(): void
    {
        $c = PublisherConversation::create(['title' => 'x']);
        $c->messages()->create(['role' => 'user', 'content' => [$this->text('Crea el body')], 'images' => ['publisher/1/a.jpg']]);
        $c->messages()->create(['role' => 'assistant', 'stop_reason' => 'tool_use', 'content' => [$this->toolUse('t1', 'suggest_category', [])]]);
        $c->messages()->create(['role' => 'user', 'visible' => false, 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => 'x']]]);
        $c->messages()->create(['role' => 'assistant', 'stop_reason' => 'end_turn', 'cost_usd' => 0.05, 'content' => [$this->text('Listo.'), $this->toolUse('t2', 'save_draft', [])]]);

        $json = $this->getJson("/publicador/conversations/{$c->id}")->assertOk()->json();

        $this->assertCount(2, $json['messages']);
        $this->assertSame('Crea el body', $json['messages'][0]['text']);
        $this->assertCount(1, $json['messages'][0]['images']);
        $this->assertSame('Listo.', $json['messages'][1]['text']);
        $this->assertSame(['suggest_category', 'save_draft'], $json['messages'][1]['tools']);
        $this->assertSame(0.05, $json['cost']);
        $this->assertNull($json['draft']);
        $this->assertSame([], $json['activity']);
    }

    public function test_show_reports_the_tools_in_progress_while_running(): void
    {
        $c = PublisherConversation::create(['state' => 'running']);
        $c->messages()->create(['role' => 'user', 'content' => [$this->text('hola')]]);
        $c->messages()->create(['role' => 'assistant', 'stop_reason' => 'tool_use', 'content' => [$this->toolUse('t1', 'check_title', [])]]);

        $json = $this->getJson("/publicador/conversations/{$c->id}")->json();

        $this->assertSame(['check_title'], $json['activity']);
        $this->assertSame('running', $json['state']);
    }

    public function test_show_includes_the_draft_with_validation_and_category_context(): void
    {
        [$c] = $this->conversationWithDraft();

        $draft = $this->getJson("/publicador/conversations/{$c->id}")->json('draft');

        $this->assertSame(1, $draft['version']);
        $this->assertSame('MLC10209', $draft['payload']['channels']['mercadolibre']['category_id']);
        $this->assertSame([], $draft['validation']['mercadolibre']['errors']);
        $this->assertTrue($draft['approvable']);
        $this->assertSame(60, $draft['mercadolibre']['rules']['max_title_length']);
        $ids = array_column($draft['mercadolibre']['attributes'], 'id');
        $this->assertContains('BRAND', $ids);
        $this->assertNotContains('COLOR', $ids);
    }

    public function test_polling_only_returns_new_messages_and_changed_drafts(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $last = $c->messages()->max('id');
        $first = $this->getJson("/publicador/conversations/{$c->id}")->json();

        $same = $this->getJson("/publicador/conversations/{$c->id}?after={$last}&draft={$first['draft_key']}")->json();
        $this->assertSame([], $same['messages']);
        $this->assertNull($same['draft']);

        $c->messages()->create(['role' => 'assistant', 'content' => [$this->text('nuevo')], 'stop_reason' => 'end_turn']);
        $draft->update(['status' => 'approved']);
        $changed = $this->getJson("/publicador/conversations/{$c->id}?after={$last}&draft={$first['draft_key']}")->json();
        $this->assertCount(1, $changed['messages']);
        $this->assertSame('approved', $changed['draft']['status']);
    }

    public function test_send_stores_photos_runs_the_turn_and_returns_the_new_state(): void
    {
        $this->fakeClaude([$this->claude([$this->text('¿Cuánto cuesta?')])]);
        $c = PublisherConversation::create();

        $json = $this->post("/publicador/conversations/{$c->id}/messages", [
            'text' => 'body bebé algodón',
            'images' => [UploadedFile::fake()->image('a.jpg', 600, 600), UploadedFile::fake()->image('b.png', 800, 800)],
        ], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertSame('idle', $json['state']);
        $this->assertSame('¿Cuánto cuesta?', $json['messages'][1]['text']);
        $this->assertCount(2, $json['messages'][0]['images']);
        $this->assertCount(2, Storage::disk('public')->files("publisher/{$c->id}"));
        $this->assertSame('body bebé algodón', $c->fresh()->title);
    }

    public function test_send_requires_text_or_photos_and_valid_files(): void
    {
        $c = PublisherConversation::create();

        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => '  '])->assertStatus(422);
        $this->postJson("/publicador/conversations/{$c->id}/messages", [
            'images' => [UploadedFile::fake()->createWithContent('x.jpg', 'no es imagen')],
        ])->assertStatus(422);
    }

    public function test_send_is_blocked_while_claude_is_running_unless_the_turn_is_stale(): void
    {
        $this->fakeClaude([$this->claude([$this->text('ok')])]);
        $c = PublisherConversation::create(['state' => 'running']);

        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'hola'])->assertStatus(409);

        $this->travel(20)->minutes();
        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'hola'])->assertOk();
    }

    public function test_send_in_after_response_mode_marks_the_conversation_running(): void
    {
        config(['publisher.run_mode' => 'after_response']);
        \Illuminate\Support\Facades\Queue::fake();
        $c = PublisherConversation::create();

        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'hola'])->assertOk()->assertJsonPath('state', 'running');
    }

    public function test_a_manual_edit_is_announced_to_claude_with_a_hidden_note(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $edited = $this->validDraft();
        $edited['channels']['site']['seo_title'] = 'Título editado a mano';
        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $edited])->assertOk();
        $this->fakeClaude([$this->claude([$this->text('Entendido, parto de tu versión.')])]);

        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'ahora hazlo más corto'])->assertOk();

        $messages = $this->sentBody(0)['messages'];
        $texts = array_map(fn ($m) => $m['content'][0]['text'] ?? '', $messages);
        $note = collect($texts)->first(fn ($t) => str_contains($t, '[Nota del sistema]'));
        $this->assertNotNull($note);
        $this->assertStringContainsString('Título editado a mano', $note);
        $this->assertSame('ahora hazlo más corto', end($texts));

        $this->assertTrue($c->drafts()->where('version', 2)->first()->seen_by_ai);
        // La nota no aparece en el chat.
        $shown = collect($this->getJson("/publicador/conversations/{$c->id}")->json('messages'))->pluck('text')->implode(' ');
        $this->assertStringNotContainsString('Nota del sistema', $shown);
    }

    public function test_a_second_send_does_not_repeat_the_note(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $this->validDraft()])->assertOk();
        $this->fakeClaude([$this->claude([$this->text('uno')]), $this->claude([$this->text('dos')])]);

        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'a']);
        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'b']);

        $this->assertSame(1, $c->messages()->where('visible', false)->count());
    }

    public function test_manual_edits_create_a_manual_version_then_accumulate(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $edit = fn ($title) => ['payload' => tap($this->validDraft(), fn (&$d) => $d['channels']['site']['seo_title'] = $title)];

        $this->patchJson("/publicador/drafts/{$draft->id}", $edit('Primera edición'))->assertOk()
            ->assertJsonPath('draft.version', 2)->assertJsonPath('draft.source', 'manual');
        $v2 = $c->drafts()->where('version', 2)->first();

        $this->patchJson("/publicador/drafts/{$v2->id}", $edit('Segunda edición'))->assertOk()
            ->assertJsonPath('draft.version', 2)
            ->assertJsonPath('draft.payload.channels.site.seo_title', 'Segunda edición');

        $this->assertSame(2, $c->drafts()->count());
        // La versión de Claude queda intacta.
        $this->assertSame('Body Bebé Algodón Manga Larga | GYC', $draft->fresh()->payload['channels']['site']['seo_title']);
    }

    public function test_editing_invalidates_a_previous_approval(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertOk()->assertJsonPath('draft.status', 'approved');

        $json = $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $this->validDraft()])->assertOk()->json();

        $this->assertSame('draft', $json['draft']['status']);
        $this->assertSame(2, $json['draft']['version']);
        $this->assertSame('approved', $draft->fresh()->status);
    }

    public function test_draft_edits_validate_shape_and_can_be_saved_with_errors(): void
    {
        [$c, $draft] = $this->conversationWithDraft();

        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => ['x' => 1]])->assertStatus(422);

        $bad = $this->validDraft();
        $bad['channels']['site']['slug'] = 'Slug Malo';
        $json = $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $bad])->assertOk()->json();
        $this->assertNotEmpty($json['draft']['validation']['site']['errors']);
        $this->assertFalse($json['draft']['approvable']);
    }

    public function test_stale_or_running_drafts_cannot_be_edited(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $c->drafts()->create(['version' => 2, 'source' => 'ai', 'payload' => $this->validDraft(), 'status' => 'draft']);

        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $this->validDraft()])->assertStatus(409);
        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertStatus(409);

        $c->update(['state' => 'running']);
        $this->patchJson("/publicador/drafts/{$c->drafts()->where('version', 2)->first()->id}", ['payload' => $this->validDraft()])->assertStatus(409);
    }

    public function test_approve_freezes_the_hash_and_records_who_approved(): void
    {
        [$c, $draft] = $this->conversationWithDraft();

        $json = $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertOk()->json('draft');

        $draft->refresh();
        $this->assertSame('approved', $draft->status);
        $this->assertSame($this->user->id, $draft->approved_by);
        $this->assertNotNull($draft->approved_at);
        $this->assertSame(ListingDraft::hashOf($draft->payload), $draft->payload_hash);
        $this->assertSame('Carlos', $json['approved_by']);
        $this->assertFalse($json['approvable']);
    }

    public function test_a_draft_with_errors_cannot_be_approved(): void
    {
        $bad = $this->validDraft();
        $bad['product']['variants'][0]['price'] = 0;
        [$c, $draft] = $this->conversationWithDraft(['payload' => $bad]);

        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertStatus(422)
            ->assertJsonPath('message', 'No se puede aprobar: hay errores por corregir.');

        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_destroy_removes_the_conversation_and_its_photos(): void
    {
        $c = PublisherConversation::create();
        Storage::disk('public')->put("publisher/{$c->id}/a.jpg", 'x');

        $this->deleteJson("/publicador/conversations/{$c->id}")->assertOk();

        $this->assertDatabaseMissing('publisher_conversations', ['id' => $c->id]);
        Storage::disk('public')->assertMissing("publisher/{$c->id}/a.jpg");

        $busy = PublisherConversation::create(['state' => 'running']);
        $this->deleteJson("/publicador/conversations/{$busy->id}")->assertStatus(409);
    }

    public function test_photos_stored_before_a_failing_one_are_cleaned_up(): void
    {
        $c = PublisherConversation::create();

        $this->postJson("/publicador/conversations/{$c->id}/messages", [
            'text' => 'hola',
            'images' => [UploadedFile::fake()->image('buena.jpg', 600, 600), UploadedFile::fake()->createWithContent('mala.jpg', 'no es una imagen')],
        ])->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->files("publisher/{$c->id}"));
        $this->assertSame(0, $c->messages()->count());
    }

    // ---- Plataformas elegidas para publicar ----

    public function test_all_platforms_are_enabled_by_default(): void
    {
        [$c, $draft] = $this->conversationWithDraft();

        $json = $this->getJson("/publicador/conversations/{$c->id}")->json('draft');

        $this->assertSame(['site' => true, 'mercadolibre' => true], $json['enabled_channels']);
    }

    public function test_a_platform_can_be_turned_off_and_on_without_losing_the_approval(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertOk();
        $hash = $draft->fresh()->payload_hash;

        $off = $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])->assertOk()->json('draft');

        $this->assertSame(['site' => true, 'mercadolibre' => false], $off['enabled_channels']);
        $this->assertSame('approved', $off['status']);                       // no es contenido: la aprobación sigue
        $this->assertSame($hash, $draft->fresh()->payload_hash);
        $this->assertTrue($off['can_publish']);

        $on = $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => true]])->json('draft');
        $this->assertSame(['site' => true, 'mercadolibre' => true], $on['enabled_channels']);
    }

    public function test_at_least_one_platform_must_stay_on(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['site' => false]])->assertOk();

        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])
            ->assertStatus(422)->assertJsonPath('message', 'Deja al menos una plataforma activa.');
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['site' => false, 'mercadolibre' => false]])->assertStatus(422);

        $this->assertSame(['site' => false, 'mercadolibre' => true], $draft->fresh()->enabledMap());
    }

    public function test_channels_input_is_validated_and_unknown_platforms_are_ignored(): void
    {
        [$c, $draft] = $this->conversationWithDraft();

        $this->patchJson("/publicador/drafts/{$draft->id}/channels", [])->assertStatus(422);
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['site' => 'quizas']])->assertStatus(422);
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['amazon' => false]])->assertOk();

        $this->assertSame(['site' => true, 'mercadolibre' => true], $draft->fresh()->enabledMap());
    }

    public function test_a_turned_off_platform_does_not_block_approval(): void
    {
        $bad = $this->validDraft();
        $bad['channels']['mercadolibre']['family_name'] = str_repeat('Body Bebé ', 8);   // título pasado de largo en ML
        [$c, $draft] = $this->conversationWithDraft(['payload' => $bad, 'payload_hash' => ListingDraft::hashOf($bad)]);

        $this->assertFalse($this->getJson("/publicador/conversations/{$c->id}")->json('draft.approvable'));
        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertStatus(422);

        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])->assertOk();

        $this->assertTrue($this->getJson("/publicador/conversations/{$c->id}")->json('draft.approvable'));
        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertOk()->assertJsonPath('draft.status', 'approved');
    }

    public function test_errors_of_the_product_itself_still_block_even_with_a_platform_off(): void
    {
        $bad = $this->validDraft();
        $bad['product']['variants'][0]['price'] = 0;
        [$c, $draft] = $this->conversationWithDraft(['payload' => $bad, 'payload_hash' => ListingDraft::hashOf($bad)]);
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])->assertOk();

        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertStatus(422);
    }

    public function test_publishing_to_a_turned_off_platform_is_refused(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $this->postJson("/publicador/drafts/{$draft->id}/approve")->assertOk();
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])->assertOk();

        $this->postJson("/publicador/drafts/{$draft->id}/publish", ['channel' => 'mercadolibre'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'desactivado'));
        $this->assertSame(0, \App\Models\ChannelListing::where('platform', 'mercadolibre')->count());
    }

    public function test_the_choice_carries_over_to_the_next_versions(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['mercadolibre' => false]])->assertOk();

        // Una edición manual crea la v2…
        $edited = $this->validDraft();
        $edited['channels']['site']['seo_title'] = 'Otro título';
        $this->patchJson("/publicador/drafts/{$draft->id}", ['payload' => $edited])->assertOk();
        $this->assertSame(['site' => true, 'mercadolibre' => false], $c->drafts()->where('version', 2)->first()->enabledMap());

        // …y una versión nueva de Claude (save_draft) crea la v3.
        $this->fakeClaude([$this->claude([$this->toolUse('t', 'save_draft', $this->validDraft())], 'tool_use'), $this->claude([$this->text('ok')])]);
        $this->postJson("/publicador/conversations/{$c->id}/messages", ['text' => 'cámbialo'])->assertOk();

        $this->assertSame(['site' => true, 'mercadolibre' => false], $c->drafts()->where('version', 3)->first()->enabledMap());
    }

    public function test_the_choice_cannot_change_while_claude_is_working_or_on_an_old_version(): void
    {
        [$c, $draft] = $this->conversationWithDraft();
        $c->drafts()->create(['version' => 2, 'source' => 'ai', 'payload' => $this->validDraft(), 'status' => 'draft']);

        $this->patchJson("/publicador/drafts/{$draft->id}/channels", ['channels' => ['site' => false]])->assertStatus(409);

        $c->update(['state' => 'running']);
        $latest = $c->drafts()->where('version', 2)->first();
        $this->patchJson("/publicador/drafts/{$latest->id}/channels", ['channels' => ['site' => false]])->assertStatus(409);
    }
}

