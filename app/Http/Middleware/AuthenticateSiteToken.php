<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Protege la API del sitio con la clave SITE_API_TOKEN (Authorization: Bearer … o X-Api-Key). */
class AuthenticateSiteToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('site.api_token');

        // Sin clave configurada la API queda cerrada, nunca abierta.
        if ($expected === '') {
            return response()->json(['message' => 'La API del sitio no está configurada (falta SITE_API_TOKEN).'], 503);
        }

        $given = $request->bearerToken() ?: (string) $request->header('X-Api-Key');

        if ($given === '' || !hash_equals($expected, $given)) {
            return response()->json(['message' => 'Clave inválida.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return $next($request);
    }
}
