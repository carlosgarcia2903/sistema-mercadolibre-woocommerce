<?php

namespace App\Http\Controllers;

use App\Jobs\PublishDraft;
use App\Jobs\RunPublisherTurn;
use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Services\ImageService;
use App\Services\Publisher\ConversationPresenter;
use App\Services\Publisher\DraftPublisher;
use App\Services\Publisher\DraftValidator;
use App\Services\Publisher\ManualDraft;
use App\Services\Publisher\PublisherAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class PublisherController extends Controller
{
    // Si un turno lleva más de esto "corriendo", se asume caído y se permite escribir de nuevo.
    const STALE_RUNNING_MINUTES = 15;

    public function __construct(
        protected ConversationPresenter $presenter,
        protected PublisherAgent $agent,
        protected DraftValidator $validator,
        protected ImageService $images,
        protected \App\Services\Channels\ChannelManager $channels,
    ) {
    }

    public function index(Request $request)
    {
        return Inertia::render('Publicador/Index', [
            'conversations' => PublisherConversation::orderByDesc('updated_at')->limit(50)->get()
                ->map(fn ($c) => $this->presenter->summary($c)),
            'activeId' => $request->integer('c') ?: null,
            'options' => [
                'channels' => config('publisher.channels'),
                'maxImages' => 6,
                'model' => config('publisher.model'),
                'runMode' => config('publisher.run_mode'),
            ],
        ]);
    }

    public function show(Request $request, PublisherConversation $conversation): JsonResponse
    {
        return response()->json($this->presenter->full(
            $conversation,
            $request->has('after') ? $request->integer('after') : null,
            $request->query('draft'),
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $conversation = PublisherConversation::create(['user_id' => $request->user()?->id])->fresh();

        return response()->json($this->presenter->summary($conversation), 201);
    }

    /** Crea un producto con el formulario (sin IA): una conversación con un borrador en blanco para completar a mano. */
    public function storeManual(Request $request): JsonResponse
    {
        $conversation = PublisherConversation::create(['user_id' => $request->user()?->id, 'title' => 'Producto manual'])->fresh();
        $payload = ManualDraft::blank();

        $conversation->drafts()->create([
            'version' => 1,
            'source' => 'manual',
            // Si después se le escribe a Claude, recibe este borrador en el primer mensaje.
            'seen_by_ai' => false,
            'payload' => $payload,
            'status' => 'draft',
            'payload_hash' => ListingDraft::hashOf($payload),
        ]);

        return response()->json($this->presenter->summary($conversation), 201);
    }

    /**
     * Sube fotos desde el formulario. Quedan en un mensaje oculto de la conversación: el producto las usa al
     * publicar y, si luego se le escribe a Claude, también las ve. Aquí rige el mínimo de los canales (500 px).
     */
    public function uploadImages(Request $request, PublisherConversation $conversation): JsonResponse
    {
        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando; espera a que termine.');

        $request->validate([
            'images' => ['required', 'array', 'min:1'],
            'images.*' => ['file', 'max:' . config('catalog.images.max_kb')],
        ]);

        $max = (int) config('catalog.images.max_per_product');
        $current = $conversation->messages()->where('role', 'user')->get()->sum(fn ($m) => count((array) $m->images));
        if ($current + count($request->file('images')) > $max) {
            return response()->json(['message' => "Máximo {$max} fotos por producto (ya hay {$current})."], 422);
        }

        $paths = [];
        try {
            foreach ($request->file('images') as $file) {
                $paths[] = $this->images->storeChatImage($conversation, $file, (int) config('catalog.images.min_side'));
            }
        } catch (\Throwable $e) {
            foreach ($paths as $stored) {
                $this->images->disk()->delete($stored);
            }
            throw $e;
        }

        $conversation->messages()->create([
            'role' => 'user',
            'visible' => false,
            'content' => [['type' => 'text', 'text' => '(Fotos agregadas desde el formulario del producto.)']],
            'images' => $paths,
        ]);

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    /** Quita una foto subida desde el formulario (las del chat no se tocan: son parte de la conversación). */
    public function removeImage(Request $request, PublisherConversation $conversation): JsonResponse
    {
        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando; espera a que termine.');

        $path = (string) $request->validate(['path' => ['required', 'string']])['path'];

        $row = $conversation->messages()->where('role', 'user')->where('visible', false)->get()
            ->first(fn ($m) => in_array($path, (array) $m->images, true));
        if (!$row) {
            return response()->json(['message' => 'Esa foto no se puede quitar desde aquí.'], 422);
        }

        $left = array_values(array_diff((array) $row->images, [$path]));
        $left ? $row->update(['images' => $left]) : $row->delete();
        $this->images->disk()->delete($path);

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    /** Busca categorías de una plataforma a partir de un texto («body bebé algodón»). */
    public function categories(Request $request, string $channel): JsonResponse
    {
        abort_unless(in_array($channel, config('publisher.channels'), true), 404);
        $query = trim((string) $request->query('q', ''));
        if (mb_strlen($query) < 3) {
            return response()->json(['data' => []]);
        }

        try {
            return response()->json(['data' => $this->channels->for($channel)->suggestCategories($query, 8)]);
        } catch (\App\Services\Channels\ChannelNotImplementedException) {
            return response()->json(['message' => 'Esta plataforma no usa categorías.'], 422);
        } catch (\Throwable) {
            return response()->json(['message' => 'No se pudo consultar las categorías en este momento. Intenta de nuevo.'], 502);
        }
    }

    public function destroy(PublisherConversation $conversation): JsonResponse
    {
        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando en esta conversación.');

        $this->images->disk()->deleteDirectory("publisher/{$conversation->id}");
        $conversation->delete();

        return response()->json(['deleted' => true]);
    }

    public function send(Request $request, PublisherConversation $conversation): JsonResponse
    {
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:4000'],
            'images' => ['nullable', 'array', 'max:6'],
            'images.*' => ['file', 'max:' . config('catalog.images.max_kb')],
        ]);

        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '' && !$request->hasFile('images')) {
            return response()->json(['message' => 'Escribe un mensaje o adjunta al menos una foto.'], 422);
        }

        if ($this->isRunning($conversation)) {
            return response()->json(['message' => 'Claude todavía está trabajando en la respuesta anterior.'], 409);
        }

        $paths = [];
        try {
            foreach ((array) $request->file('images', []) as $file) {
                $paths[] = $this->images->storeChatImage($conversation, $file);
            }
        } catch (\Throwable $e) {
            foreach ($paths as $stored) {
                $this->images->disk()->delete($stored);   // no dejar fotos sueltas si una de las siguientes falla
            }
            throw $e;
        }

        $this->tellClaudeAboutManualEdits($conversation);
        $this->agent->addUserMessage($conversation, $text, $paths);

        $conversation->update(['state' => 'running', 'error' => null]);
        $this->dispatchTurn($conversation->id);

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    /** Guarda lo que el usuario editó a mano en las vistas previas. */
    public function updateDraft(Request $request, ListingDraft $draft): JsonResponse
    {
        $conversation = $draft->conversation;
        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando; espera a que termine para editar.');
        $this->ensureLatest($draft);

        $payload = $request->input('payload');
        if (!is_array($payload) || !is_array($payload['product'] ?? null) || !is_array($payload['channels'] ?? null)) {
            return response()->json(['message' => 'El borrador no tiene el formato esperado.'], 422);
        }
        if (strlen(json_encode($payload)) > 200_000) {
            return response()->json(['message' => 'El borrador es demasiado grande.'], 422);
        }
        $payload['open_questions'] = array_values((array) ($payload['open_questions'] ?? []));

        DB::transaction(function () use ($draft, $conversation, $payload) {
            // Una edición manual consecutiva se acumula en la misma versión; una versión
            // de Claude o una ya aprobada se conserva y la edición crea la siguiente.
            if ($draft->source === 'manual' && $draft->status === 'draft') {
                $draft->update(['payload' => $payload, 'payload_hash' => ListingDraft::hashOf($payload), 'seen_by_ai' => false]);
                return;
            }

            $conversation->drafts()->create([
                'product_id' => $conversation->product_id,
                'enabled_channels' => $draft->enabled_channels,
                'version' => (int) $conversation->drafts()->max('version') + 1,
                'source' => 'manual',
                'seen_by_ai' => false,
                'payload' => $payload,
                'status' => 'draft',
                'payload_hash' => ListingDraft::hashOf($payload),
            ]);
        });

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    /** Elige en qué plataformas se publica este borrador. No toca el contenido: la aprobación se mantiene. */
    public function channels(Request $request, ListingDraft $draft): JsonResponse
    {
        $conversation = $draft->conversation;
        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando; espera a que termine.');
        $this->ensureLatest($draft);

        $data = $request->validate(['channels' => ['required', 'array'], 'channels.*' => ['boolean']]);

        $map = $draft->enabledMap();
        foreach (array_keys($map) as $channel) {
            if (array_key_exists($channel, $data['channels'])) {
                $map[$channel] = (bool) $data['channels'][$channel];
            }
        }

        if (!in_array(true, $map, true)) {
            return response()->json(['message' => 'Deja al menos una plataforma activa.'], 422);
        }

        $draft->update(['enabled_channels' => $map]);

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    public function approve(Request $request, ListingDraft $draft): JsonResponse
    {
        $conversation = $draft->conversation;
        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando; espera a que termine.');
        $this->ensureLatest($draft);

        $enabled = $draft->enabledMap();
        $grouped = $this->validator->validateGrouped($draft->payload, config('publisher.channels'));
        $errors = collect($grouped)
            ->filter(fn ($s, $key) => $key === 'product' || ($enabled[$key] ?? true))
            ->flatMap(fn ($s) => $s['errors'])->values();
        if ($errors->isNotEmpty()) {
            return response()->json([
                'message' => 'No se puede aprobar: hay errores por corregir.',
                'errors' => $errors->all(),
            ], 422);
        }

        $draft->update([
            'status' => 'approved',
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
            // El hash congela lo aprobado: la publicación (Fase 5) exige que siga coincidiendo.
            'payload_hash' => ListingDraft::hashOf($draft->payload),
        ]);

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    /**
     * Publica el borrador aprobado en un canal. Es lo único que crea publicaciones reales y
     * solo se llega aquí con el botón del usuario: el agente de IA no tiene forma de llamarlo.
     */
    public function publish(Request $request, ListingDraft $draft): JsonResponse
    {
        $data = $request->validate(['channel' => ['required', Rule::in(DraftPublisher::PLATFORMS)]]);
        $channel = $data['channel'];
        $conversation = $draft->conversation;

        abort_if($this->isRunning($conversation), 409, 'Claude está trabajando; espera a que termine.');
        $this->ensureLatest($draft);

        if ($draft->status !== 'approved' || ListingDraft::hashOf($draft->payload) !== $draft->payload_hash) {
            return response()->json(['message' => 'El borrador debe estar aprobado y sin cambios para publicarlo.'], 422);
        }

        if (!($draft->enabledMap()[$channel] ?? false)) {
            return response()->json(['message' => 'Ese canal está desactivado para este borrador: actívalo para publicar ahí.'], 422);
        }

        $state = $draft->publishState($channel);
        if (($state['state'] ?? null) === 'running' && now()->parse($state['at'])->gt(now()->subMinutes(self::STALE_RUNNING_MINUTES * 2))) {
            return response()->json(['message' => 'Ya hay una publicación en curso en este canal.'], 409);
        }

        $draft->setPublishState($channel, 'running');

        match (config('publisher.run_mode')) {
            'after_response' => PublishDraft::dispatchAfterResponse($draft->id, $channel),
            'sync' => PublishDraft::dispatchSync($draft->id, $channel),
            default => PublishDraft::dispatch($draft->id, $channel),
        };

        return response()->json($this->presenter->full($conversation->fresh()));
    }

    protected function isRunning(PublisherConversation $c): bool
    {
        return $c->state === 'running' && $c->updated_at->gt(now()->subMinutes(self::STALE_RUNNING_MINUTES));
    }

    protected function ensureLatest(ListingDraft $draft): void
    {
        $latest = (int) $draft->conversation->drafts()->max('version');
        abort_unless($draft->version === $latest, 409, 'Hay una versión más nueva del borrador; recarga la pantalla.');
    }

    /**
     * Si una persona editó el borrador a mano, Claude no lo sabe: se le avisa con un mensaje
     * oculto antes del siguiente, con la versión vigente, para que parta de ella y no la pise.
     */
    protected function tellClaudeAboutManualEdits(PublisherConversation $conversation): void
    {
        $draft = $conversation->drafts()->reorder('version', 'desc')->first();
        if (!$draft || $draft->source !== 'manual' || $draft->seen_by_ai) {
            return;
        }

        $conversation->messages()->create([
            'role' => 'user',
            'visible' => false,
            'content' => [[
                'type' => 'text',
                'text' => "[Nota del sistema] El usuario editó el borrador a mano en las vistas previas. La versión vigente es la v{$draft->version}; "
                    . "si pide cambios, parte de ella y no de tu última versión:\n"
                    . json_encode($draft->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]],
        ]);

        $draft->update(['seen_by_ai' => true]);
    }

    protected function dispatchTurn(int $conversationId): void
    {
        match (config('publisher.run_mode')) {
            'after_response' => RunPublisherTurn::dispatchAfterResponse($conversationId),
            'sync' => RunPublisherTurn::dispatchSync($conversationId),
            default => RunPublisherTurn::dispatch($conversationId),
        };
    }
}
