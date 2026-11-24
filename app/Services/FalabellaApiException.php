<?php

namespace App\Services;

use RuntimeException;

/** Falabella respondió con un error (ErrorResponse o HTTP de error). */
class FalabellaApiException extends RuntimeException
{
    public function __construct(string $message, public readonly string $apiCode = '', public readonly int $httpStatus = 0)
    {
        parent::__construct($message);
    }
}
