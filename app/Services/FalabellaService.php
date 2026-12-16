<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Cliente para la API de Falabella Seller Center.
 *
 * La API está basada en query-string con firma HMAC-SHA256. Cada petición
 * incluye los parámetros comunes (UserID, Action, Version, Timestamp, Format)
 * más una Signature calculada sobre esos parámetros usando el api_key como
 * secreto.
 *
 * @see https://developers.falabella.com/reference/getting-started
 * @see https://developers.falabella.com/reference/signing-requests
 */
class FalabellaService
{
    protected string $baseUrl;
    protected string $userId;
    protected string $apiKey;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.falabella.url'), '/');
        $this->userId  = (string) config('services.falabella.user_id');
        $this->apiKey  = (string) config('services.falabella.api_key');
    }

    /**
     * Construye los parámetros comunes y agrega la firma HMAC-SHA256.
     *
     * Pasos (según la doc de Falabella):
     *   1. Ordenar parámetros alfabéticamente por nombre.
     *   2. URL-encode (RFC 3986) de nombres y valores, unidos por '&'.
     *   3. Signature = hash_hmac('sha256', $concatenado, $api_key).
     */
    protected function buildParams(string $action, array $extra = []): array
    {
        $params = array_merge([
            'UserID'    => $this->userId,
            'Action'    => $action,
            'Version'   => '1.0',
            'Format'    => 'JSON',
            'Timestamp' => Carbon::now()->toIso8601String(),
        ], $extra);

        // La firma se calcula sobre los parámetros ordenados alfabéticamente.
        ksort($params);

        $concatenated = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $params['Signature'] = hash_hmac('sha256', $concatenated, $this->apiKey, false);

        return $params;
    }

    protected function client()
    {
        // La API exige un User-Agent con formato Linio_SellerId/lenguaje/version.
        return Http::withHeaders([
            'User-Agent' => 'SistemaGYC/PHP/1.0',
        ])->acceptJson();
    }

    /**
     * Ejecuta una acción GET contra la API y devuelve el cuerpo decodificado.
     */
    protected function get(string $action, array $extra = []): array
    {
        $response = $this->client()->get(
            $this->baseUrl . '/',
            $this->buildParams($action, $extra)
        );

        $response->throw();

        return $response->json() ?? [];
    }

    /**
     * Ejecuta cualquier acción GET firmada. Lo usan los comandos de exploración
     * (publisher:probe) y, más adelante, las consultas de catálogo.
     */
    public function call(string $action, array $extra = []): array
    {
        return $this->get($action, $extra);
    }

    /**
     * Lista órdenes creadas después de una fecha ISO 8601.
     *
     * @return array Lista de órdenes
     */
    public function getOrders(?string $createdAfter = null, int $offset = 0, int $limit = 100): array
    {
        $extra = [
            'Offset' => $offset,
            'Limit'  => $limit,
        ];

        if ($createdAfter) {
            $extra['CreatedAfter'] = $createdAfter;
        }

        $data = $this->get('GetOrders', $extra);

        $container = data_get($data, 'SuccessResponse.Body.Orders', []);

        return $this->extractRepeated($container, 'Order');
    }

    /**
     * Devuelve los ítems de una orden.
     *
     * @return array Lista de ítems
     */
    public function getOrderItems(int|string $orderId): array
    {
        $data = $this->get('GetOrderItems', ['OrderId' => (string) $orderId]);

        $container = data_get($data, 'SuccessResponse.Body.OrderItems', []);

        return $this->extractRepeated($container, 'OrderItem');
    }

    /**
     * Lista productos del catálogo del seller.
     *
     * @return array Lista de productos
     */
    public function getProducts(int $offset = 0, int $limit = 100): array
    {
        $data = $this->get('GetProducts', [
            'Offset' => $offset,
            'Limit'  => $limit,
        ]);

        $container = data_get($data, 'SuccessResponse.Body.Products', []);

        return $this->extractRepeated($container, 'Product');
    }

    /**
     * Obtiene un documento (etiqueta de envío o factura) en PDF.
     *
     * @param  array  $orderItemIds  IDs de los ítems de la orden
     * @param  string $type          shippingLabel | invoice | carrierManifest
     * @return string|null           Contenido binario del PDF, o null si no disponible
     */
    public function getDocument(array $orderItemIds, string $type = 'shippingLabel'): ?string
    {
        try {
            $data = $this->get('GetDocument', [
                'OrderItemIds' => '[' . implode(',', $orderItemIds) . ']',
                'DocumentType' => $type,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $mime = data_get($data, 'SuccessResponse.Body.Documents.Document.MimeType');
        $file = data_get($data, 'SuccessResponse.Body.Documents.Document.File');

        if (!$file) {
            return null;
        }

        // El documento viene en base64.
        return base64_decode($file) ?: null;
    }

    // ---- Catálogo y feeds (publicación) ----

    /**
     * Petición firmada con manejo de errores propio. La firma se calcula solo sobre los
     * parámetros de la URL: el body XML de los POST no entra en ella. Un ErrorResponse o un
     * HTTP de error se convierte en FalabellaApiException con el mensaje que da Falabella.
     */
    public function request(string $method, string $action, array $extra = [], ?string $xml = null): array
    {
        $url = $this->baseUrl . '/?' . http_build_query($this->buildParams($action, $extra), '', '&', PHP_QUERY_RFC3986);

        $response = $method === 'POST'
            ? $this->client()->timeout(60)->withBody((string) $xml, (string) config('services.falabella.post_content_type'))->post($url)
            : $this->client()->timeout(30)->get($url);

        $json = $response->json();

        if ($response->failed() || isset($json['ErrorResponse'])) {
            $head = $json['ErrorResponse']['Head'] ?? [];

            throw new FalabellaApiException(
                (string) ($head['ErrorMessage'] ?? "Falabella respondió HTTP {$response->status()} ({$action})."),
                (string) ($head['ErrorCode'] ?? ''),
                $response->status(),
            );
        }

        return is_array($json) ? $json : [];
    }

    public function getCategoryTree(): array
    {
        return $this->request('GET', 'GetCategoryTree');
    }

    public function getCategoryAttributes(string $categoryId): array
    {
        return $this->request('GET', 'GetCategoryAttributes', ['PrimaryCategory' => $categoryId]);
    }

    public function getBrands(): array
    {
        return $this->request('GET', 'GetBrands');
    }

    public function feedStatus(string $feedId): array
    {
        return $this->request('GET', 'FeedStatus', ['FeedID' => $feedId]);
    }

    /** Las cuatro llamadas que generan feed: devuelven el ID del feed para seguirlo con FeedStatus. */
    public function productCreate(string $xml): string
    {
        return $this->asyncPost('ProductCreate', $xml);
    }

    public function productUpdate(string $xml): string
    {
        return $this->asyncPost('ProductUpdate', $xml);
    }

    public function updateStock(string $xml): string
    {
        return $this->asyncPost('UpdateStock', $xml);
    }

    public function image(string $xml): string
    {
        return $this->asyncPost('Image', $xml);
    }

    protected function asyncPost(string $action, string $xml): string
    {
        $limiter = app(FalabellaRateLimiter::class);
        $limiter->assertAvailable();

        $json = $this->request('POST', $action, [], $xml);
        $limiter->record($action);

        return $this->feedIdFrom($json, $action);
    }

    /** UpdateStock informa el feed en otro campo que el resto de endpoints (así lo advierte la documentación). */
    protected function feedIdFrom(array $json, string $action): string
    {
        $id = data_get($json, 'SuccessResponse.Head.RequestId')
            ?: data_get($json, 'SuccessResponse.Body.Feed')
            ?: data_get($json, 'SuccessResponse.Body.feed')
            ?: data_get($json, 'SuccessResponse.Body.FeedId');

        if (!is_string($id) || $id === '') {
            throw new FalabellaApiException("Falabella aceptó {$action} pero no devolvió el ID del feed.");
        }

        return $id;
    }

    /**
     * Normaliza respuestas que pueden venir como objeto único o como lista.
     */
    protected function normalizeList(mixed $value): array
    {
        if (empty($value)) {
            return [];
        }

        // Si es un array asociativo (un solo elemento), envolverlo en lista.
        if (array_is_list($value)) {
            return $value;
        }

        return [$value];
    }

    /**
     * Extrae una lista de elementos repetidos desde un contenedor que puede venir
     * en dos formatos distintos según el endpoint/momento (la API de Falabella es
     * inconsistente en cómo serializa listas al convertir de XML a JSON):
     *
     *   Formato A ("clásico"):  { "Order": [ {...}, {...} ] }         → 2+ elementos
     *                           { "Order": {...} }                    → 1 elemento
     *   Formato B ("wrapper"):  [ { "Order": {...} }, { "Order": {...} } ]
     *
     * @param  mixed  $container  Ej: SuccessResponse.Body.Orders
     * @param  string $itemKey    Ej: 'Order', 'OrderItem', 'Product'
     */
    protected function extractRepeated(mixed $container, string $itemKey): array
    {
        if (empty($container) || !is_array($container)) {
            return [];
        }

        // Formato A: el contenedor tiene la clave del ítem directamente.
        if (array_key_exists($itemKey, $container)) {
            return $this->normalizeList($container[$itemKey]);
        }

        // Formato B: lista de wrappers de un solo elemento cada uno.
        if (array_is_list($container)) {
            return collect($container)
                ->map(fn ($el) => (is_array($el) && array_key_exists($itemKey, $el)) ? $el[$itemKey] : $el)
                ->filter(fn ($el) => is_array($el))
                ->values()
                ->all();
        }

        return [];
    }

    /**
     * Confirma el envío (pending → ready_to_ship), igual que "Confirmar envío" en el panel de Falabella.
     * Acción real y no reversible. Prueba combinaciones de parámetros de menor a mayor simpleza,
     * pero solo reintenta cuando el error es de parámetros; ante cualquier otro error se detiene.
     *
     * @return array{ok:bool,code:?string,message:?string}
     */
    public function setStatusToReadyToShip(array $orderItemIds, ?string $shippingProvider = null, ?string $packageId = null): array
    {
        $ids = '[' . implode(',', $orderItemIds) . ']';
        $attempts = array_values(array_unique([
            json_encode(array_filter(['OrderItemIds' => $ids, 'DeliveryType' => 'dropship', 'ShippingProvider' => $shippingProvider, 'PackageId' => $packageId])),
            json_encode(array_filter(['OrderItemIds' => $ids, 'DeliveryType' => 'dropship', 'PackageId' => $packageId])),
            json_encode(['OrderItemIds' => $ids, 'DeliveryType' => 'dropship']),
        ]));

        // Errores de parámetros: vale la pena probar la siguiente combinación.
        $retryable = ['E001', 'E024', 'E025', 'E091', 'E121', 'E094', 'E095'];
        $last = ['ok' => false, 'code' => null, 'message' => 'Sin respuesta de Falabella.'];

        foreach ($attempts as $json) {
            $params = $this->buildParams('SetStatusToReadyToShip', json_decode($json, true));
            $url = $this->baseUrl . '/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

            $response = $this->client()->withBody('', 'application/x-www-form-urlencoded')->post($url);
            $data = $response->json() ?? [];

            if (isset($data['SuccessResponse'])) {
                return ['ok' => true, 'code' => null, 'message' => null];
            }

            $message = (string) data_get($data, 'ErrorResponse.Head.ErrorMessage', 'HTTP ' . $response->status());
            $code = preg_match('/E\d{3}/', $message, $m) ? $m[0] : null;
            $last = ['ok' => false, 'code' => $code, 'message' => $message];

            if (!in_array($code, $retryable, true)) {
                break;
            }
        }

        return $last;
    }

    /**
     * Confirma una orden pendiente tras volver a consultar su estado real en Falabella
     * (no hace nada si ya no está pendiente). Lo usan el botón "Confirmar envío" y la
     * confirmación automática del sync. Acción real e irreversible.
     *
     * @return array{ok:bool,status:int,error:?string}
     */
    public function confirmOrder(\App\Models\Order $order, string $via = 'manual'): array
    {
        try {
            $items = $this->getOrderItems($order->platform_order_id);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'error' => 'No se pudo consultar Falabella: ' . $e->getMessage()];
        }

        if (empty($items)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Falabella no devolvió ítems para esta orden.'];
        }

        $notPending = collect($items)->pluck('Status')->unique()->reject(fn ($s) => $s === 'pending')->values();
        if ($notPending->isNotEmpty()) {
            return ['ok' => false, 'status' => 422, 'error' => 'Esta orden ya no está pendiente en Falabella (estado: ' . $notPending->implode(', ') . '). Se actualizó la lista.'];
        }

        $result = $this->setStatusToReadyToShip(
            collect($items)->pluck('OrderItemId')->map(fn ($i) => (int) $i)->all(),
            $items[0]['ShipmentProvider'] ?? null,
            $items[0]['PackageId'] ?? null,
        );

        if (!$result['ok']) {
            return ['ok' => false, 'status' => 422, 'error' => 'Falabella rechazó la confirmación: ' . $result['message'] . ' No se cambió nada; puedes confirmarla en el panel de Falabella.'];
        }

        $order->update(['status' => 'ready_to_ship', 'confirmed_at' => now(), 'confirmed_via' => $via]);

        return ['ok' => true, 'status' => 200, 'error' => null];
    }
}
