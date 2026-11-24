<?php

namespace Tests\Feature\Falabella;

use App\Models\ChannelListing;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Las fixtures de tests/Fixtures/falabella son respuestas REALES de Seller Center capturadas
 * con `publisher:probe` (árbol recortado a una rama, atributos de la categoría 2757, marcas).
 * Los FeedStatus/ProductCreate se construyen según la documentación (no hay ejemplo JSON).
 */
abstract class FalabellaTestCase extends TestCase
{
    use RefreshDatabase;

    /** Llamadas hechas a Falabella: [['action' => ..., 'method' => ..., 'query' => [...], 'body' => ...]] */
    protected array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.falabella.url' => 'https://sellercenter-api.falabella.com',
            'services.falabella.user_id' => 'vendedor@gyc.cl',
            'services.falabella.api_key' => 'clave-secreta-de-prueba',
            'services.falabella.operator_code' => 'facl',
            'services.falabella.post_content_type' => 'application/x-www-form-urlencoded',
        ]);
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/falabella/{$name}.json")), true);
    }

    /**
     * Falabella simulado. $handlers: Action => respuesta (array JSON), [array, status], lista de
     * esas (se consumen en orden) o callable(Request): array|[array, status].
     */
    protected function fakeFalabella(array $handlers = []): void
    {
        $this->calls = [];
        $defaults = [
            'GetCategoryTree' => $this->fixture('category_tree'),
            'GetCategoryAttributes' => $this->fixture('category_attributes_2757'),
            'GetBrands' => $this->fixture('brands'),
        ];
        $handlers = array_merge($defaults, $handlers);

        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$handlers) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $action = $query['Action'] ?? '';
            $this->calls[] = ['action' => $action, 'method' => $request->method(), 'query' => $query, 'body' => $request->body(), 'headers' => $request->headers()];

            if (!array_key_exists($action, $handlers)) {
                throw new \RuntimeException("Llamada inesperada a Falabella: {$action}");
            }

            $h = $handlers[$action];
            if (is_callable($h)) {
                $h = $h($request);
            }
            $isPair = is_array($h) && count($h) === 2 && isset($h[0]) && is_array($h[0]) && is_int($h[1]);
            // Lista de respuestas consumibles en orden (la última se repite). Un par [cuerpo, status] no es una lista.
            if (!$isPair && is_array($h) && array_is_list($h) && $h !== [] && is_array($h[0] ?? null)) {
                $next = count($h) > 1 ? array_shift($h) : $h[0];
                $handlers[$action] = $h;
                $h = $next;
                $isPair = is_array($h) && count($h) === 2 && isset($h[0]) && is_array($h[0]) && is_int($h[1]);
            }
            [$body, $status] = $isPair ? [$h[0], $h[1]] : [$h, 200];

            return Http::response($body, $status);
        });
    }

    protected function callsTo(string $action): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['action'] === $action));
    }

    protected function accepted(string $action, string $feedId): array
    {
        return ['SuccessResponse' => ['Head' => ['RequestId' => $feedId, 'RequestAction' => $action], 'Body' => []]];
    }

    protected function feedStatus(string $status, int $total = 1, int $failed = 0, array $errors = []): array
    {
        return ['SuccessResponse' => ['Head' => ['RequestAction' => 'FeedStatus'], 'Body' => ['FeedDetail' => [
            'Feed' => 'feed', 'Status' => $status, 'Action' => 'ProductCreate',
            'TotalRecords' => $total, 'ProcessedRecords' => $total, 'FailedRecords' => $failed,
            'FeedErrors' => $errors ? ['Error' => $errors] : [],
        ]]]];
    }

    protected function errorResponse(string $code, string $message): array
    {
        return ['ErrorResponse' => ['Head' => ['RequestAction' => 'X', 'ErrorType' => 'Sender', 'ErrorCode' => $code, 'ErrorMessage' => $message]]];
    }

    protected function listing(string $sku = 'SKU-1', string $status = 'pending'): ChannelListing
    {
        $product = Product::create(['name' => 'P ' . $sku, 'source' => 'catalogo', 'price' => 0]);

        return ChannelListing::create(['product_id' => $product->id, 'platform' => 'falabella', 'external_id' => $sku, 'status' => $status]);
    }

    /** Producto válido para la categoría 2757 de la fixture (la única con atributos reales). */
    protected function product(array $override = []): array
    {
        return array_replace_recursive([
            'seller_sku' => 'GYC-1-1',
            'parent_sku' => null,
            'name' => 'Producto de prueba',
            'category_id' => '2757',
            'description' => 'Descripción de prueba con más de seis caracteres.',
            'brand' => 'GENERICO',
            'ean' => null,
            'operator_code' => 'facl',
            'price' => 9990,
            'stock' => 5,
            'active' => true,
            'condition' => 'Nuevo',
            'package' => ['height' => 10, 'width' => 20, 'length' => 30, 'weight' => 0.5],
            'variation_attributes' => ['Variation' => 'Única'],
            'attributes' => ['MedidaVolumen' => '500', 'RegistroSanitario' => 'RS-123', 'UnidadDeMedida' => $this->firstOption('UnidadDeMedida')],
        ], $override);
    }

    protected function firstOption(string $feedName): string
    {
        foreach ($this->fixture('category_attributes_2757')['SuccessResponse']['Body']['Attribute'] as $a) {
            if ($a['FeedName'] === $feedName) {
                $options = $a['Options']['Option'] ?? [];

                return (isset($options['Name']) ? $options : $options[0])['Name'];
            }
        }

        return '';
    }

    protected function payload(array $products = null, array $images = null, array $listingIds = []): array
    {
        $products ??= [$this->product()];

        return [
            'products' => $products,
            'images' => $images ?? collect($products)->mapWithKeys(fn ($p) => [$p['seller_sku'] => ['https://sistema.gycconfecciones.cl/storage/catalog/1/a.jpg']])->all(),
            'listing_ids' => $listingIds,
        ];
    }
}
