<?php

namespace App\Services\Publisher;

use App\Models\ChannelListing;
use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Models\PublisherMessage;
use App\Services\Channels\ChannelManager;
use Illuminate\Support\Facades\Storage;

/**
 * Arma lo que ve la pantalla del publicador: mensajes del chat (sin los resultados de
 * herramientas), el borrador vigente con su validación por canal y los datos de
 * categoría que necesitan las vistas previas.
 */
class ConversationPresenter
{
    public function __construct(
        protected DraftValidator $validator,
        protected ChannelManager $channels,
    ) {
    }

    public function summary(PublisherConversation $c): array
    {
        return [
            'id' => $c->id,
            'title' => $c->title ?: 'Producto nuevo',
            'state' => $c->state,
            'cost' => round($c->costUsd(), 4),
            'updated_at' => $c->updated_at?->toIso8601String(),
            'has_draft' => $c->drafts()->exists(),
        ];
    }

    /**
     * @param  int|null  $afterMessageId  solo devuelve mensajes posteriores (para el polling)
     * @param  string|null  $knownDraftKey  "id:hash" del borrador que la pantalla ya tiene; si no cambió no se reenvía
     */
    public function full(PublisherConversation $c, ?int $afterMessageId = null, ?string $knownDraftKey = null): array
    {
        [$messages, $activity] = $this->messages($c);

        $latest = $c->drafts()->reorder('version', 'desc')->first();
        $draftKey = $latest ? $latest->id . ':' . $latest->payload_hash . ':' . $latest->status . ':' . $this->publishSignature($c, $latest) : null;

        return [
            'id' => $c->id,
            'title' => $c->title ?: 'Producto nuevo',
            'state' => $c->state,
            'error' => $c->error,
            'cost' => round($c->costUsd(), 4),
            'activity' => $activity,
            'messages' => array_values(array_filter($messages, fn ($m) => $afterMessageId === null || $m['id'] > $afterMessageId)),
            'draft_key' => $draftKey,
            'draft' => $latest && $draftKey !== $knownDraftKey ? $this->draft($c, $latest) : null,
            'images' => array_column($photos = $this->photos($c), 'url'),
            'photos' => $photos,
        ];
    }

    /** Cambia cuando avanza una publicación, para que el polling reenvíe el borrador. */
    protected function publishSignature(PublisherConversation $c, ListingDraft $d): string
    {
        $listings = $c->product_id
            ? ChannelListing::where('product_id', $c->product_id)->orderBy('id')->get(['id', 'status', 'external_id'])
                ->map(fn ($l) => "{$l->id}{$l->status}{$l->external_id}")->implode(',')
            : '';

        return md5(json_encode($d->publish_state) . $listings);
    }

    /** @return array{0: array, 1: string[]} mensajes visibles y herramientas del turno en curso */
    protected function messages(PublisherConversation $c): array
    {
        $out = [];
        $pendingTools = [];

        foreach ($c->messages()->get() as $row) {
            if ($row->role === 'user') {
                if ($row->visible) {
                    $out[] = [
                        'id' => $row->id,
                        'role' => 'user',
                        'text' => $row->text(),
                        'images' => array_map(fn ($p) => $this->url($p), (array) $row->images),
                        'tools' => [],
                        'cost' => 0,
                    ];
                    $pendingTools = [];
                }
                continue;
            }

            $tools = collect($row->content)->where('type', 'tool_use')->pluck('name')->all();
            $text = trim($row->text());

            if ($text === '') {
                $pendingTools = array_merge($pendingTools, $tools);
                continue;
            }

            $out[] = [
                'id' => $row->id,
                'role' => 'assistant',
                'text' => $text,
                'images' => [],
                'tools' => array_values(array_unique(array_merge($pendingTools, $tools))),
                'cost' => (float) $row->cost_usd,
            ];
            $pendingTools = [];
        }

        return [$out, $c->state === 'running' ? array_values(array_unique($pendingTools)) : []];
    }

    public function draft(PublisherConversation $c, ListingDraft $d): array
    {
        $payload = $d->payload;
        $grouped = $this->validator->validateGrouped($payload, config('publisher.channels'));
        $enabled = $d->enabledMap();
        // Lo que está desactivado no se publica, así que sus errores no bloquean la aprobación.
        $hasErrors = collect($grouped)
            ->filter(fn ($s, $key) => $key === 'product' || ($enabled[$key] ?? true))
            ->contains(fn ($s) => !empty($s['errors']));

        return [
            'id' => $d->id,
            'version' => $d->version,
            'source' => $d->source,
            'status' => $d->status,
            'approved_at' => $d->approved_at?->toIso8601String(),
            'approved_by' => $d->approved_by ? optional($d->approver)->name : null,
            'payload' => $payload,
            'validation' => $grouped,
            'enabled_channels' => $enabled,
            'approvable' => !$hasErrors && $d->status !== 'approved',
            'can_publish' => $d->status === 'approved' && ListingDraft::hashOf($payload) === $d->payload_hash,
            'publish' => $d->publish_state ?? new \stdClass(),
            'listings' => $this->listings($c),
            'mercadolibre' => $this->mercadoLibreContext($payload),
            'versions' => $c->drafts()->reorder('version', 'desc')->get(['id', 'version', 'source', 'status', 'created_at'])
                ->map(fn ($v) => ['id' => $v->id, 'version' => $v->version, 'source' => $v->source, 'status' => $v->status, 'created_at' => $v->created_at->toIso8601String()])
                ->all(),
        ];
    }

    /** Publicaciones reales del producto en cada canal (una por variante). */
    protected function listings(PublisherConversation $c): array
    {
        if (!$c->product_id) {
            return [];
        }

        return ChannelListing::where('product_id', $c->product_id)->with('variant')->orderBy('id')->get()
            ->map(fn ($l) => [
                'id' => $l->id,
                'platform' => $l->platform,
                'variant' => $l->variant ? trim(implode(' / ', array_filter([$l->variant->size, $l->variant->color]))) ?: 'Única' : 'Producto',
                'status' => $l->status,
                'external_id' => $l->external_id,
                'url' => $l->external_url,
                'error' => $l->last_error,
            ])->all();
    }

    /** Regla de la categoría y definición de los atributos que usa el borrador (para editar con listas reales). */
    protected function mercadoLibreContext(array $payload): ?array
    {
        $categoryId = trim((string) ($payload['channels']['mercadolibre']['category_id'] ?? ''));
        if ($categoryId === '') {
            return null;
        }

        try {
            $ml = $this->channels->for('mercadolibre');
            $rules = $ml->categoryRules($categoryId);
            $given = collect($payload['channels']['mercadolibre']['attributes'] ?? [])->pluck('id')->all();

            $attributes = collect($ml->attributes($categoryId))
                ->filter(fn ($a) => $a['editable'] && ($a['required'] || $a['conditional_required'] || in_array($a['id'], $given, true)))
                ->reject(fn ($a) => in_array($a['id'], DraftValidator::VARIANT_ATTRIBUTES, true))
                ->map(fn ($a) => [
                    'id' => $a['id'],
                    'name' => $a['name'],
                    'type' => $a['type'],
                    'required' => $a['required'],
                    'conditional' => !$a['required'] && $a['conditional_required'],
                    'fixed' => $a['fixed'],
                    'values' => array_slice($a['values'], 0, 80),
                ])->values()->all();

            return ['rules' => $rules, 'attributes' => $attributes];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Fotos de la conversación, en orden. Las del chat pertenecen a un mensaje visible y no se pueden quitar
     * desde el formulario; las que se subieron desde el formulario (mensaje oculto) sí.
     *
     * @return array<int, array{path: string, url: string, removable: bool}>
     */
    protected function photos(PublisherConversation $c): array
    {
        return $c->messages()->where('role', 'user')->get()
            ->flatMap(fn (PublisherMessage $m) => collect((array) $m->images)->map(fn ($p) => [
                'path' => $p, 'url' => $this->url($p), 'removable' => !$m->visible,
            ]))
            ->values()
            ->all();
    }

    protected function url(string $path): string
    {
        return Storage::disk(config('catalog.image_disk'))->url($path);
    }
}
