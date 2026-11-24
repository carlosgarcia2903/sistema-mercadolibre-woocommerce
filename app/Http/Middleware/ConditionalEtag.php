<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ETag para respuestas JSON de lectura: el sitio recibe 304 si nada cambió. */
class ConditionalEtag
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!$request->isMethod('GET') || !$response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }

        $etag = '"' . md5($response->getContent()) . '"';
        $response->setEtag(trim($etag, '"'));
        $response->headers->set('Cache-Control', 'private, max-age=60');

        $match = (string) $request->header('If-None-Match');
        if ($match !== '' && in_array($etag, array_map('trim', explode(',', str_replace('W/', '', $match))), true)) {
            $response->setNotModified();
        }

        return $response;
    }
}
