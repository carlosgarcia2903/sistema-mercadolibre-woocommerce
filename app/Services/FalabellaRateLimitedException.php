<?php

namespace App\Services;

use RuntimeException;

/** Falabella limita las llamadas que generan feed; se debe esperar `$waitSeconds` antes de la siguiente. */
class FalabellaRateLimitedException extends RuntimeException
{
    public function __construct(public readonly int $waitSeconds)
    {
        $minutes = (int) ceil($waitSeconds / 60);
        parent::__construct("Falabella limita las cargas: espera unos {$minutes} minuto(s) antes de enviar otra.");
    }
}
