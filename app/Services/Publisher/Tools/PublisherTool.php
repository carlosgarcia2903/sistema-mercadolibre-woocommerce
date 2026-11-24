<?php

namespace App\Services\Publisher\Tools;

use App\Models\PublisherConversation;

interface PublisherTool
{
    public function name(): string;

    /** Definición para la API: name, description, inputSchema (claves camelCase del SDK). */
    public function definition(): array;

    /**
     * Ejecuta la herramienta. Devuelve datos que se serializan a JSON para Claude.
     * Lanza ToolFailure con un mensaje útil si no puede cumplir.
     */
    public function run(array $input, PublisherConversation $conversation): array;
}
