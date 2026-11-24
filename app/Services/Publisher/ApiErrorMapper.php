<?php

namespace App\Services\Publisher;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\GatewayTimeoutException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Exceptions\ServiceUnavailableException;
use Throwable;

/** Traduce los errores de la API de Claude a mensajes para el usuario y decide si vale reintentar. */
class ApiErrorMapper
{
    /**
     * @return array{message: string, transient: bool}
     */
    public static function map(Throwable $e): array
    {
        return match (true) {
            $e instanceof AuthenticationException => self::fatal('La clave de Claude (ANTHROPIC_API_KEY) no es válida o fue revocada. Crea una nueva en console.anthropic.com y actualiza el .env.'),
            $e instanceof PaymentRequiredException => self::fatal('La cuenta de Anthropic no tiene saldo o hay un problema de facturación. Revisa console.anthropic.com → Billing.'),
            $e instanceof PermissionDeniedException => self::fatal('La clave de Claude no tiene permiso para usar este modelo (' . config('publisher.model') . ').'),
            // Anthropic informa la falta de saldo como un 400 (no como 402).
            self::mentions($e, 'credit balance') => self::fatal('La cuenta de Anthropic no tiene saldo. Compra créditos en console.anthropic.com → Plans & Billing y vuelve a escribir tu mensaje.'),
            $e instanceof BadRequestException => self::fatal('Claude rechazó la solicitud: ' . self::innerMessage($e)),
            $e instanceof RateLimitException => self::transient('Claude pidió bajar la velocidad (límite de uso). Se reintentará en un momento.'),
            $e instanceof OverloadedException,
            $e instanceof InternalServerException,
            $e instanceof ServiceUnavailableException,
            $e instanceof GatewayTimeoutException => self::transient('Claude está saturado en este momento. Se reintentará en un momento.'),
            $e instanceof APIConnectionException,
            $e instanceof APITimeoutException => self::transient('No se pudo conectar con Claude. Se reintentará en un momento.'),
            default => self::fatal('Ocurrió un error inesperado con Claude: ' . $e->getMessage()),
        };
    }

    protected static function mentions(Throwable $e, string $needle): bool
    {
        return stripos($e->getMessage(), $needle) !== false;
    }

    /** El SDK arma el mensaje con todo el cuerpo JSON de la respuesta; al usuario le sirve solo el texto del error. */
    protected static function innerMessage(Throwable $e): string
    {
        if (preg_match_all('/"message":\s*"((?:[^"\\\\]|\\\\.)*)"/', $e->getMessage(), $m) && $m[1]) {
            return stripcslashes(end($m[1]));
        }

        return $e->getMessage();
    }

    protected static function fatal(string $message): array
    {
        return ['message' => $message, 'transient' => false];
    }

    protected static function transient(string $message): array
    {
        return ['message' => $message, 'transient' => true];
    }
}
