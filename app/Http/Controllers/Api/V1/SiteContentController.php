<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SitePage;
use App\Services\Site\SiteContent;
use Illuminate\Http\JsonResponse;

/** Menús, home y páginas de contenido (solo lectura). Todo pasa por SiteContent. */
class SiteContentController extends Controller
{
    public function __construct(protected SiteContent $content)
    {
    }

    public function menu(): JsonResponse
    {
        $menu = $this->content->menu();

        // Nunca configurado: 404 y el sitio usa su menú por defecto.
        return $menu === null
            ? response()->json(['message' => 'El menú aún no se ha configurado.'], 404)
            : response()->json(['data' => $menu]);
    }

    public function home(): JsonResponse
    {
        return response()->json(['data' => (object) $this->content->home()]);
    }

    public function pages(): JsonResponse
    {
        return response()->json(['data' => SitePage::active()->orderBy('sort_order')->orderBy('title')->get()
            ->map(fn ($p) => $this->content->page($p))->values()]);
    }

    public function page(string $slug): JsonResponse
    {
        $page = SitePage::active()->where('slug', $slug)->first();

        return $page
            ? response()->json(['data' => $this->content->page($page)])
            : response()->json(['message' => 'Página no encontrada.'], 404);
    }
}
