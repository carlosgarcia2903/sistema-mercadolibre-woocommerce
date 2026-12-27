<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\ShippingMethod;
use App\Support\BlueExpressRates;
use App\Models\SitePage;
use App\Services\ImageService;
use App\Services\Site\SiteContent;
use App\Services\Site\SiteLinks;
use App\Services\Site\SiteNotifier;
use App\Support\HtmlSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Pantalla «Sitio web»: menús, home, ajustes y páginas de contenido. Solo administradores (ver rutas). */
class SiteAdminController extends Controller
{
    public function __construct(protected SiteContent $content, protected SiteNotifier $notifier)
    {
    }

    public function index()
    {
        return Inertia::render('SitioWeb/Index', $this->content->editable() + [
            'pages' => SitePage::orderBy('sort_order')->orderBy('title')->get()
                ->map(fn ($p) => $p->only(['id', 'slug', 'title', 'body_html', 'seo_title', 'seo_description', 'is_active'])),
            'shipping' => ShippingMethod::orderBy('sort_order')->orderBy('id')->get(),
            'blueRates' => ['tiers' => BlueExpressRates::TIERS, 'table' => BlueExpressRates::home(), 'point_table' => BlueExpressRates::point()],
            'options' => [
                'categories' => Category::orderBy('sort_order')->orderBy('name')->get(['slug', 'name', 'is_active']),
                'pages' => SitePage::orderBy('title')->get(['slug', 'title', 'is_active']),
                'types' => collect(SiteLinks::TYPES)->map(fn ($label, $type) => ['value' => $type, 'label' => $label])->values(),
                'genders' => collect(config('catalog.genders'))->map(fn ($label, $v) => ['value' => $v, 'label' => $label])->values(),
                'ages' => collect(config('catalog.age_groups'))->map(fn ($label, $v) => ['value' => $v, 'label' => $label])->values(),
                'sources' => [['value' => 'latest', 'label' => 'Novedades'], ['value' => 'category', 'label' => 'Una categoría'], ['value' => 'gender', 'label' => 'Un género'], ['value' => 'age_group', 'label' => 'Una edad']],
            ],
            // Exactamente lo que recibe el sitio hoy, para revisarlo antes de dar por buenos los cambios.
            'preview' => ['menu' => $this->content->menu(), 'home' => (object) $this->content->home()],
            'paths' => ['category' => config('site.category_path'), 'page' => config('site.page_path')],
        ]);
    }

    public function menu(Request $request)
    {
        $data = $request->validate(['header' => ['present', 'array'], 'footer' => ['present', 'array']]);
        $this->content->saveMenu($data['header'], $data['footer']);

        return $this->saved('Menús guardados.', 'menu.updated', '/');
    }

    public function home(Request $request)
    {
        $data = $request->validate([
            'hero' => ['present', 'nullable', 'array'], 'categories' => ['present', 'nullable', 'array'],
            'sections' => ['present', 'nullable', 'array'], 'benefits' => ['present', 'nullable', 'array'],
        ]);
        $this->content->saveHome($data);

        return $this->saved('Home guardado.', 'home.updated', '/');
    }

    public function settings(Request $request)
    {
        $this->content->saveSettings($request->validate([
            'announcement' => ['nullable', 'string'], 'footer_about' => ['nullable', 'string'], 'whatsapp' => ['nullable', 'string', 'max:40'],
            'whatsapp_label' => ['nullable', 'string'], 'footer_note' => ['nullable', 'string'],
        ]));

        return $this->saved('Ajustes guardados.', 'home.updated', '/');
    }

    /** Sube una imagen del sitio (hero, tarjeta, banner): se normaliza a JPG y se devuelve su ruta para guardarla en el formulario. */
    public function image(Request $request, ImageService $images)
    {
        $request->validate(['image' => ['required', 'file', 'max:' . config('catalog.images.max_kb')]]);

        $img = $images->normalize($request->file('image'), 300);
        $path = 'site/' . Str::uuid() . '.jpg';
        $images->disk()->put($path, $img['jpeg'], 'public');

        return response()->json(['path' => $path, 'url' => '/storage/' . $path, 'width' => $img['width'], 'height' => $img['height']]);
    }

    public function storeShipping(Request $request)
    {
        ShippingMethod::create($this->shippingData($request) + ['sort_order' => (int) ShippingMethod::max('sort_order') + 1]);

        return back()->with('success', 'Método de envío creado.');
    }

    public function updateShipping(Request $request, ShippingMethod $method)
    {
        $method->update($this->shippingData($request));

        return back()->with('success', 'Método de envío guardado.');
    }

    public function destroyShipping(ShippingMethod $method)
    {
        // Las órdenes guardan nombre y costo: borrar el método no las altera.
        $method->delete();

        return back()->with('success', 'Método de envío eliminado.');
    }

    /** Solo tramos conocidos y regiones con al menos una tarifa; los vacíos se descartan. */
    protected function cleanRates(array $rates): array
    {
        $out = [];
        foreach ($rates as $region => $tiers) {
            $row = [];
            foreach (array_keys(BlueExpressRates::TIERS) as $t) {
                if (isset($tiers[$t]) && $tiers[$t] !== '') {
                    $row[$t] = (int) $tiers[$t];
                }
            }
            if ($row && trim((string) $region) !== '') {
                $out[trim((string) $region)] = $row;
            }
        }

        return $out;
    }

    protected function shippingData(Request $request): array
    {
        $money = ['nullable', 'integer', 'min:0', 'max:10000000'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'price' => ['required', 'integer', 'min:0', 'max:10000000'],
            'seller_cost' => $money, 'free_from' => $money,
            'regions' => ['nullable', 'array', 'max:50'], 'regions.*' => ['nullable', 'string', 'max:80'],
            'communes' => ['nullable', 'array', 'max:400'], 'communes.*' => ['nullable', 'string', 'max:80'],
            'is_pickup' => ['boolean'], 'is_active' => ['boolean'], 'sort_order' => ['nullable', 'integer', 'min:0'],
            'rate_tier' => ['nullable', 'string', 'in:' . implode(',', array_keys(BlueExpressRates::TIERS))],
            'bulk_over_units' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'bulk_rate_tier' => ['nullable', 'string', 'required_with:bulk_over_units', 'in:' . implode(',', array_keys(BlueExpressRates::TIERS))],
            'region_rates' => ['nullable', 'array', 'max:20'], 'region_rates.*' => ['nullable', 'array'], 'region_rates.*.*' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
        $data['region_rates'] = $this->cleanRates($data['region_rates'] ?? []);
        if (!$data['region_rates'] || !empty($data['is_pickup'])) {
            $data['region_rates'] = null;
            $data['rate_tier'] = null;
            $data['bulk_over_units'] = $data['bulk_rate_tier'] = null;
        } elseif (empty($data['rate_tier'])) {
            $data['rate_tier'] = 'S';
        }
        foreach (['regions', 'communes'] as $k) {
            $data[$k] = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $data[$k] ?? []))) ?: null;
        }
        if (!isset($data['sort_order'])) {
            unset($data['sort_order']);
        }

        return $data;
    }

    public function storePage(Request $request)
    {
        $data = $this->pageData($request);
        $data['slug'] = ($data['slug'] ?? null) ?: $this->uniquePageSlug($data['title']);
        $page = SitePage::create($data + ['sort_order' => (int) SitePage::max('sort_order') + 1]);

        return $this->saved('Página creada.', 'page.updated', $this->pagePath($page));
    }

    public function updatePage(Request $request, SitePage $page)
    {
        $data = $this->pageData($request, $page);
        $data['slug'] = ($data['slug'] ?? null) ?: $page->slug;

        // La URL de una página publicada no cambia (rompería enlaces y posicionamiento): para cambiarla, ocúltala primero.
        if ($data['slug'] !== $page->slug && $page->is_active && $data['is_active']) {
            throw ValidationException::withMessages(['slug' => 'Esta página está publicada: su URL no puede cambiar. Ocúltala primero si de verdad quieres cambiarla.']);
        }

        $old = $this->pagePath($page);
        $page->update($data);

        return $this->saved('Página guardada.', 'page.updated', $this->pagePath($page), $old);
    }

    public function destroyPage(SitePage $page)
    {
        $path = $this->pagePath($page);
        $page->delete();

        return $this->saved('Página eliminada. Si algún menú la usaba, ese enlace dejó de mostrarse.', 'page.updated', $path);
    }

    protected function pageData(Request $request, ?SitePage $page = null): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('site_pages', 'slug')->ignore($page?->id)],
            'body_html' => ['nullable', 'string', 'max:100000'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:320'],
            'is_active' => ['boolean'],
        ]);
        $data['body_html'] = HtmlSanitizer::clean($data['body_html'] ?? '');
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $data;
    }

    protected function uniquePageSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'pagina';
        $slug = $base;
        for ($i = 2; SitePage::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    protected function pagePath(SitePage $page): string
    {
        return str_replace('{slug}', $page->slug, config('site.page_path'));
    }

    protected function saved(string $message, string $event, string $path, ?string $alsoPath = null)
    {
        $warning = $this->notifier->notify($event, $path);
        if ($alsoPath && $alsoPath !== $path) {
            $warning ??= $this->notifier->notify($event, $alsoPath);
        }

        return back()->with('success', $message)->with('warning', $warning);
    }
}
