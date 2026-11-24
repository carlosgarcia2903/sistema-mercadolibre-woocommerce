<?php

namespace App\Services\Publisher;

use RuntimeException;

/** Error esperable que se muestra tal cual en el chat y NO se reintenta. */
class PublisherException extends RuntimeException
{
}
