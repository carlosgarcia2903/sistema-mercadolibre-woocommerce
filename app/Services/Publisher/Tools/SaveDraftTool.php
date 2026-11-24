<?php

namespace App\Services\Publisher\Tools;

use App\Models\ListingDraft;
use App\Models\PublisherConversation;
use App\Services\Publisher\DraftSchema;
use App\Services\Publisher\DraftValidator;
use App\Services\Publisher\ToolFailure;
use Illuminate\Support\Facades\DB;

/**
 * Única salida del agente: guarda una versión del borrador. No existe herramienta
 * para publicar; eso solo ocurre con el botón del usuario, tras aprobar.
 */
class SaveDraftTool implements PublisherTool
{
    public function __construct(protected DraftValidator $validator)
    {
    }

    public function name(): string
    {
        return 'save_draft';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Guarda el borrador de publicación (producto + contenido de cada canal) para que el usuario lo revise en las vistas previas. Se valida contra las reglas reales de cada canal; si hay errores, no se guarda y se te devuelven para corregir. Cada llamada crea una versión nueva: para aplicar cambios que pida el usuario, vuelve a llamarla con el borrador completo actualizado. Úsala solo cuando tengas los datos esenciales (al menos un precio); si faltan, pregunta en el chat.',
            'inputSchema' => DraftSchema::schema(config('publisher.channels')),
        ];
    }

    public function run(array $input, PublisherConversation $conversation): array
    {
        // Los precios por plataforma los fija el dueño: si esta versión no los trae, se conservan los de la anterior.
        $previous = $conversation->drafts()->reorder('version', 'desc')->first();
        if ($previous) {
            $input = \App\Support\ChannelPrices::carryOver($previous->payload, $input);
        }

        $result = $this->validator->validate($input, config('publisher.channels'));

        if ($result['errors']) {
            throw new ToolFailure(
                "El borrador NO se guardó. Corrige y vuelve a llamar a save_draft:\n- " . implode("\n- ", $result['errors'])
                . ($result['warnings'] ? "\n\nAvisos:\n- " . implode("\n- ", $result['warnings']) : '')
            );
        }

        $draft = DB::transaction(function () use ($conversation, $input) {
            $version = (int) $conversation->drafts()->max('version') + 1;

            return $conversation->drafts()->create([
                'product_id' => $conversation->product_id,
                'enabled_channels' => $conversation->drafts()->reorder('version', 'desc')->first()?->enabled_channels,
                'version' => $version,
                'payload' => $input,
                'status' => 'draft',
                'payload_hash' => ListingDraft::hashOf($input),
            ]);
        });

        return [
            'saved' => true,
            'version' => $draft->version,
            'warnings' => $result['warnings'],
            'next' => 'El usuario ya puede ver las vistas previas. Resume en 3-5 líneas qué publicaste y lista las preguntas pendientes (open_questions) y los avisos.',
        ];
    }
}
