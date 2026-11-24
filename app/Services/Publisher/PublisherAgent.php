<?php

namespace App\Services\Publisher;

use Anthropic\Client;
use App\Models\PublisherConversation;
use App\Models\PublisherMessage;
use App\Services\Publisher\Tools\CheckTitleTool;
use App\Services\Publisher\Tools\FindSimilarProductsTool;
use App\Services\Publisher\Tools\GetRequiredAttributesTool;
use App\Services\Publisher\Tools\PublisherTool;
use App\Services\Publisher\Tools\SaveDraftTool;
use App\Services\Publisher\Tools\SuggestCategoryTool;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Bucle de herramientas con Claude para un turno del chat de publicación.
 *
 * El historial vive en publisher_messages tal cual lo emite la API (incluidos los
 * bloques `thinking`, que no se pueden editar) y el bucle es reanudable: si un job
 * se interrumpe a medias, volver a correr `run()` continúa donde quedó.
 */
class PublisherAgent
{
    /** @var array<string, PublisherTool> */
    protected array $tools;

    public function __construct(
        protected BudgetGuard $budget,
        SuggestCategoryTool $suggestCategory,
        GetRequiredAttributesTool $requiredAttributes,
        CheckTitleTool $checkTitle,
        FindSimilarProductsTool $similarProducts,
        SaveDraftTool $saveDraft,
    ) {
        foreach ([$similarProducts, $suggestCategory, $requiredAttributes, $checkTitle, $saveDraft] as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * @param  string[]  $imagePaths  rutas ya guardadas en el disco del catálogo
     */
    public function addUserMessage(PublisherConversation $conversation, string $text, array $imagePaths = []): PublisherMessage
    {
        if (!$conversation->title) {
            $conversation->update(['title' => Str::limit(trim($text) ?: 'Producto nuevo', 60)]);
        }

        return $conversation->messages()->create([
            'role' => 'user',
            'content' => [['type' => 'text', 'text' => trim($text) !== '' ? $text : '(sin texto; mira las fotos)']],
            'images' => $imagePaths ?: null,
        ]);
    }

    /** Corre el turno hasta que Claude termina de responder. */
    public function run(PublisherConversation $conversation): void
    {
        // messages() ya viene ordenado ascendente: hay que reordenar para obtener el último.
        $last = $conversation->messages()->reorder('id', 'desc')->first();
        if (!$last) {
            throw new PublisherException('La conversación no tiene mensajes.');
        }

        // Reanudación: un turno de herramientas quedó a medias.
        if ($last->role === 'assistant') {
            if ($last->stop_reason !== 'tool_use') {
                return;
            }
            $this->runTools($conversation, $last->content);
        }

        $client = app(Client::class);
        $calls = 0;

        while (true) {
            if (++$calls > config('publisher.max_iterations')) {
                throw new TurnLimitException('Claude dio demasiadas vueltas con las herramientas sin terminar. Revisa el borrador guardado o reformula el pedido.');
            }

            $this->budget->assertCanSpend($conversation);

            $response = $client->messages->create(
                model: config('publisher.model'),
                maxTokens: config('publisher.max_tokens'),
                system: [['type' => 'text', 'text' => PublisherPrompt::system(), 'cacheControl' => ['type' => 'ephemeral']]],
                tools: $this->toolDefinitions(),
                messages: $this->history($conversation),
                outputConfig: ['effort' => config('publisher.effort')],
                cacheControl: ['type' => 'ephemeral'],
            );

            $blocks = json_decode(json_encode($response->content), true) ?: [];
            $stop = (string) $response->stopReason;
            $hasToolUse = collect($blocks)->contains(fn ($b) => ($b['type'] ?? null) === 'tool_use');

            $this->storeAssistant($conversation, $response, $blocks, $stop);

            if ($stop === 'tool_use' || ($stop === 'max_tokens' && $hasToolUse)) {
                // Con max_tokens la llamada pudo quedar cortada: se responde con error para que reintente.
                $this->runTools($conversation, $blocks, truncated: $stop === 'max_tokens');
                continue;
            }

            if ($stop === 'refusal') {
                $category = $response->stopDetails?->category ?? null;
                throw new PublisherException('Claude declinó responder a esta solicitud' . ($category ? " (motivo: {$category})" : '') . '. Reformula el pedido o cambia las fotos.');
            }

            if ($stop === 'max_tokens') {
                throw new PublisherException('La respuesta de Claude se cortó por ser demasiado larga. Pídele que lo haga por partes (por ejemplo, un canal a la vez).');
            }

            return;
        }
    }

    protected function toolDefinitions(): array
    {
        $strict = (bool) config('publisher.strict_tools');

        return array_map(function (PublisherTool $tool) use ($strict) {
            $def = $tool->definition();

            return $strict ? $def + ['strict' => true] : $def;
        }, array_values($this->tools));
    }

    protected function history(PublisherConversation $conversation): array
    {
        return $conversation->messages()->get()->map(function (PublisherMessage $m) {
            $content = $m->content;

            if ($m->role === 'user' && $m->images) {
                $content = array_merge($this->imageBlocks($m->images), $content);
            }

            return ['role' => $m->role, 'content' => $content];
        })->all();
    }

    protected function imageBlocks(array $paths): array
    {
        $disk = Storage::disk(config('catalog.image_disk'));
        $blocks = [];

        foreach ($paths as $path) {
            if (!$disk->exists($path)) {
                continue;
            }
            $blocks[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($disk->get($path))],
            ];
        }

        return $blocks;
    }

    protected function storeAssistant(PublisherConversation $conversation, $response, array $blocks, string $stop): PublisherMessage
    {
        $u = $response->usage;
        $in = (int) ($u->inputTokens ?? 0);
        $out = (int) ($u->outputTokens ?? 0);
        $cacheRead = (int) ($u->cacheReadInputTokens ?? 0);
        $cacheWrite = (int) ($u->cacheCreationInputTokens ?? 0);
        $model = (string) ($response->model ?? config('publisher.model'));

        // La API rechaza un mensaje del asistente vacío si luego sigue otro del usuario.
        if (!$blocks) {
            $blocks = [['type' => 'text', 'text' => '(Claude no entregó texto en este turno.)']];
        }

        return $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $blocks,
            'model' => $model,
            'stop_reason' => $stop,
            'tokens_in' => $in,
            'tokens_out' => $out,
            'tokens_cache_read' => $cacheRead,
            'tokens_cache_write' => $cacheWrite,
            'cost_usd' => Cost::usd($model, $in, $out, $cacheRead, $cacheWrite),
        ]);
    }

    /** Ejecuta todas las herramientas pedidas y guarda UN mensaje con todos los resultados. */
    protected function runTools(PublisherConversation $conversation, array $blocks, bool $truncated = false): void
    {
        $results = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }

            $results[] = $truncated
                ? $this->error($block['id'], 'Tu respuesta se cortó por largo antes de terminar esta llamada. Hazla de nuevo con menos texto.')
                : $this->execute($conversation, $block);
        }

        $conversation->messages()->create(['role' => 'user', 'content' => $results, 'visible' => false]);
    }

    protected function execute(PublisherConversation $conversation, array $block): array
    {
        $tool = $this->tools[$block['name'] ?? ''] ?? null;

        try {
            if (!$tool) {
                throw new ToolFailure("No existe la herramienta «{$block['name']}».");
            }

            $output = $tool->run((array) ($block['input'] ?? []), $conversation);

            return [
                'type' => 'tool_result',
                'tool_use_id' => $block['id'],
                'content' => json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ];
        } catch (ToolFailure $e) {
            return $this->error($block['id'], $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $this->error($block['id'], 'La herramienta falló por un error interno. Sigue sin ella o pregunta al usuario.');
        }
    }

    protected function error(string $toolUseId, string $message): array
    {
        return ['type' => 'tool_result', 'tool_use_id' => $toolUseId, 'content' => $message, 'is_error' => true];
    }
}
