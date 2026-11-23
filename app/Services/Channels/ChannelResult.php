<?php

namespace App\Services\Channels;

/**
 * Resultado uniforme de validar/publicar/actualizar en un canal.
 * `errors` y `warnings` ya vienen en español y listos para mostrar.
 */
class ChannelResult
{
    /**
     * @param  array<int, array{code: string, message: string, field: ?string}>  $errors
     * @param  array<int, array{code: string, message: string, field: ?string}>  $warnings
     */
    public function __construct(
        public readonly bool $ok,
        public readonly array $errors = [],
        public readonly array $warnings = [],
        public readonly ?string $externalId = null,
        public readonly ?string $url = null,
        public readonly ?string $status = null,
        public readonly array $raw = [],
    ) {
    }

    public function messages(): array
    {
        return array_column($this->errors, 'message');
    }
}
