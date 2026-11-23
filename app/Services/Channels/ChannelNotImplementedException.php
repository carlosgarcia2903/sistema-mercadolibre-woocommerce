<?php

namespace App\Services\Channels;

use RuntimeException;

class ChannelNotImplementedException extends RuntimeException
{
    public static function for(string $platform, string $method): self
    {
        return new self("El canal «{$platform}» aún no implementa {$method}().");
    }
}
