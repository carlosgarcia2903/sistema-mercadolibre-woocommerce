<?php

namespace App\Console\Commands;

use App\Models\PublisherConversation;
use App\Services\ImageService;
use App\Services\Publisher\ApiErrorMapper;
use App\Services\Publisher\PublisherAgent;
use App\Services\Publisher\PublisherException;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;

class PublisherTry extends Command
{
    protected $signature = 'publisher:try
        {text? : Mensaje para el agente (ej. "body bebé algodón manga larga, $9.990, tallas 0 a 12 meses")}
        {--image=* : Ruta de una foto (se puede repetir)}
        {--conversation= : Continúa una conversación existente}
        {--show-draft : Imprime el último borrador completo en JSON}';

    protected $description = 'Prueba el agente publicador desde la consola (gasta créditos de Claude): corre un turno completo y muestra respuesta, herramientas, borrador y costo';

    public function handle(PublisherAgent $agent, ImageService $images): int
    {
        $text = (string) $this->argument('text');
        $files = (array) $this->option('image');

        if ($text === '' && !$files) {
            $this->error('Pasa un texto, una foto (--image=ruta) o ambos.');
            return self::FAILURE;
        }

        $conversation = $this->option('conversation')
            ? PublisherConversation::findOrFail($this->option('conversation'))
            : PublisherConversation::create([]);

        $paths = [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                $this->error("No existe la foto {$file}");
                return self::FAILURE;
            }
            $paths[] = $images->storeChatImage($conversation, new UploadedFile($file, basename($file), null, null, true));
        }

        $agent->addUserMessage($conversation, $text, $paths);
        $firstNewId = $conversation->messages()->max('id');

        $this->info("Conversación #{$conversation->id} · modelo " . config('publisher.model') . ' · esfuerzo ' . config('publisher.effort'));

        try {
            $agent->run($conversation);
        } catch (PublisherException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error(ApiErrorMapper::map($e)['message']);
            return self::FAILURE;
        }

        $rows = $conversation->messages()->where('id', '>=', $firstNewId)->get();

        foreach ($rows as $row) {
            if ($row->role !== 'assistant') {
                continue;
            }
            foreach ($row->content as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $this->line('  · herramienta: ' . $block['name'] . ' ' . json_encode($block['input'], JSON_UNESCAPED_UNICODE));
                }
            }
        }

        $final = $rows->where('role', 'assistant')->last();
        $this->newLine();
        $this->line($final?->text() ?: '(sin texto)');
        $this->newLine();

        $draft = $conversation->latestDraft()->first();
        $this->info($draft ? "Borrador guardado: versión {$draft->version}" : 'No se guardó ningún borrador en este turno.');
        if ($draft && $this->option('show-draft')) {
            $this->line(json_encode($draft->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $assistant = $rows->where('role', 'assistant');
        $this->table(['llamadas', 'entrada', 'salida', 'caché leída', 'caché escrita', 'costo US$'], [[
            $assistant->count(),
            $assistant->sum('tokens_in'),
            $assistant->sum('tokens_out'),
            $assistant->sum('tokens_cache_read'),
            $assistant->sum('tokens_cache_write'),
            number_format((float) $assistant->sum('cost_usd'), 4),
        ]]);
        $this->line("Costo acumulado de la conversación: US$ " . number_format($conversation->costUsd(), 4));

        return self::SUCCESS;
    }
}
