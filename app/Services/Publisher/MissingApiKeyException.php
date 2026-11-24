<?php

namespace App\Services\Publisher;

class MissingApiKeyException extends PublisherException
{
    public function __construct()
    {
        parent::__construct('Falta la clave de Claude: agrega ANTHROPIC_API_KEY en el archivo .env del servidor y ejecuta `php artisan config:clear`.');
    }
}
