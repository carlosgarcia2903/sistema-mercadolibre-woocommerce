<?php

namespace App\Services\Web;

class CheckoutException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 422, public array $itemErrors = [], public array $fieldErrors = [])
    {
        parent::__construct($message);
    }
}
