<?php

namespace App\Services\Publisher;

use RuntimeException;

/** Una herramienta no pudo hacer su trabajo; el mensaje vuelve a Claude como error de la herramienta. */
class ToolFailure extends RuntimeException
{
}
