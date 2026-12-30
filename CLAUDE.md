# Sistema GYC — Documentación del Proyecto

Sistema de gestión de e-commerce que centraliza órdenes de **WooCommerce**, **Mercado Libre**, **Falabella Seller Center**, **Paris Marketplace** y ventas **presenciales** (tienda física) en un único panel. Permite ver ventas, sincronizar órdenes, descargar etiquetas de envío, gestionar inventario, cobrar ventas en tienda y analizar rentabilidad.

> La columna `orders.platform` admite `'web'` (tienda online propia, ver «Tienda online»), `'woocommerce'`, `'mercadolibre'`, `'falabella'`, `'paris'` y `'presencial'`. Las primeras cuatro sincronizan automáticamente desde APIs externas; `'presencial'` se genera manualmente desde el módulo **Venta en Tienda** (`/pos`, ver sección homónima más abajo). Ver el detalle de Falabella en [`documentacion/plan-integracion-falabella.md`](documentacion/plan-integracion-falabella.md) y de Paris en [`documentacion/plan-integracion-paris.md`](documentacion/plan-integracion-paris.md).

---

## Stack Tecnológico

| Capa | Tecnología |
|------|-----------|
| Backend | PHP 8.2 · Laravel 12 |
| Frontend | React 18 · Inertia.js 2 · Tailwind CSS 3 |
| Build | Vite 7 |
| Base de datos | MySQL (producción en HostGator) |
| Comunicación back↔front | Inertia.js (sin API REST separada) |
| Gráficos | Recharts 3.8 |
| Animaciones | Framer Motion 12 |
| Routing frontend | Ziggy (genera `route()` desde rutas de Laravel) |
| Email | Laravel Mail (SMTP) |
| HTTP client | Laravel Http (Guzzle) |

---

## Estructura de Directorios

```
sistemagyc/
├── app/
│   ├── Console/Commands/
│   │   ├── SyncMercadoLibre.php     # Artisan: sync:mercadolibre
│   │   ├── SyncFalabella.php        # Artisan: sync:falabella
│   │   ├── SyncParis.php            # Artisan: sync:paris
│   │   └── SyncWooCommerce.php      # Artisan: sync:woocommerce
│   ├── Http/Controllers/
│   │   ├── OrdersController.php     # Listado y sync de órdenes (agrupa packs ML)
│   │   ├── ProductsController.php   # Listado de productos
│   │   ├── PosController.php        # Venta en Tienda: catálogo, carrito, checkout
│   │   ├── RentabilidadController.php # Dashboard rentabilidad + updateCost
│   │   ├── ReportsController.php    # Inventario con edición de costos
│   │   ├── MlPdfsController.php     # Descarga de etiquetas ML
│   │   └── MercadoLibreAuthController.php # OAuth callback ML
│   ├── Mail/
│   │   ├── NuevasOrdenesMl.php      # Email de nueva orden ML (agrupa packs)
│   │   ├── EtiquetaDisponibleMl.php # Email cuando etiqueta se habilita
│   │   └── NuevaOrdenWooCommerce.php
│   ├── Models/
│   │   ├── Order.php
│   │   ├── Sale.php
│   │   ├── Product.php
│   │   ├── ProductVariant.php
│   │   └── MlPdf.php
│   └── Services/
│       ├── MercadoLibreService.php  # Cliente API ML
│       ├── FalabellaService.php     # Cliente API Falabella (firma HMAC-SHA256)
│       ├── ParisService.php         # Cliente API Paris Marketplace (API REST propia Cencosud)
│       └── WooCommerceService.php   # Cliente API WC
├── database/migrations/             # Ver sección "Base de datos"
├── resources/js/
│   ├── app.jsx                      # Entry point React/Inertia
│   └── Pages/
│       ├── Dashboard.jsx
│       ├── Orders/Index.jsx         # Tabla de órdenes con modal de detalle
│       ├── Pos/Index.jsx            # Venta en Tienda: grilla + carrito + gestión de catálogo
│       ├── Rentabilidad/Index.jsx   # Dashboard con gráficos Recharts
│       ├── Reports/
│       │   └── Inventory.jsx        # Tabla de productos + edición de costo
│       └── Products/Index.jsx
└── routes/web.php                   # Todas las rutas de la app
```

---

## Base de Datos — Esquema

### `orders`
Órdenes de WooCommerce y MercadoLibre.

| Columna | Tipo | Descripción |
|---------|------|-------------|
| `id` | bigint PK | |
| `platform` | string | `'woocommerce'` o `'mercadolibre'` |
| `platform_order_id` | string | ID en la plataforma de origen |
| `pack_id` | string nullable | Agrupa órdenes ML que son una sola compra |
| `status` | string nullable | `paid`, `cancelled`, `delivered`, etc. |
| `fulfillment_status` | string(20) | Estado **interno de bodega**: `pending` (por preparar, default), `prepared`, `dispatched` (entregado al repartidor). Independiente del estado de la plataforma. Se cambia con un clic en la columna *Bodega* de `/orders` (`PATCH /orders/{order}/fulfillment`); en packs ML actualiza todas las órdenes del pack |
| `fulfillment_updated_at` | timestamp nullable | Cuándo se cambió el estado de bodega |
| `total` | decimal(12,2) | Monto bruto de la orden |
| `shipping_cost` | decimal(12,2) | Costo de envío neto para el vendedor (puede ser negativo = bonificación Flex) |
| `sale_fees` | decimal(12,2) | Comisión ML total (sale_fee por unidad × cantidad) |
| `received_amount` | decimal(12,2) | `total - sale_fees - shipping_cost` |
| `currency` | string(3) | Ej: `'CLP'` |
| `ordered_at` | timestamp | Fecha de la orden |
| `customer_name` | string nullable | |
| `customer_email` | string nullable | |
| `raw_json` | json nullable | Respuesta completa de la API (debug) |

**Clave única:** `(platform, platform_order_id)`

### `sales`
Ítems individuales dentro de una orden.

| Columna | Tipo | Descripción |
|---------|------|-------------|
| `id` | bigint PK | |
| `order_id` | FK → orders | |
| `product_id` | FK → products nullable | |
| `variant_id` | FK → product_variants nullable | |
| `size` | string nullable | Talla vendida (S, M, L, etc.) |
| `quantity` | integer | |
| `unit_price` | decimal(12,2) | Precio unitario |
| `sale_fee` | decimal(12,2) | Comisión ML por unidad |
| `total` | decimal(12,2) | `unit_price × quantity` |

### `products`
Productos sincronizados desde WooCommerce/ML, o creados manualmente para Venta en Tienda.

| Columna | Tipo | Descripción |
|---------|------|-------------|
| `id` | bigint PK | |
| `source` | string nullable | `'woocommerce'`, `'mercadolibre'` o `'presencial'` (catálogo de tienda física) |
| `source_id` | string nullable | ID del producto en la plataforma (null si `source='presencial'`) |
| `sku` | string nullable | |
| `name` | string | |
| `description` | text nullable | |
| `image_path` | string nullable | Ruta en `storage/app/public/pos/…` (foto de producto, solo POS). Servida vía `Storage::disk('public')->url()` — requiere `php artisan storage:link` |
| `price` | decimal(12,2) | Precio de venta general (no usado por productos `presencial`, que usan `product_variants.sale_price`) |
| `stock` | integer nullable | |

### `product_variants`
Variantes por talla de cada producto. El costo se ingresa manualmente.

| Columna | Tipo | Descripción |
|---------|------|-------------|
| `id` | bigint PK | |
| `product_id` | FK → products | |
| `size` | string nullable | Talla; `null` si el producto no tiene variantes (ej. productos únicos en POS) |
| `sort_order` | integer | Orden manual (arrastrable en `/pos`); por defecto 0 |
| `variant_source_id` | string nullable | ID de la variación en WC/ML |
| `sku` | string nullable | |
| `sale_price` | decimal(12,2) | Precio de venta unitario de la talla |
| `wholesale_price` | decimal(12,2) nullable | Precio especial al comprar 3+ unidades de **la misma talla** en Venta en Tienda (umbral en `PosController::WHOLESALE_MIN_QTY`). `null` = sin precio mayorista |
| `cost_price` | decimal(12,2) nullable | **Ingresado manualmente** en `/inventario` |

**Clave única:** `(product_id, size)`

### `ml_pdfs`
Historial de etiquetas de envío de ML y sus estados logísticos.

| Columna | Tipo | Descripción |
|---------|------|-------------|
| `id` | bigint PK | |
| `order_id` | FK → orders nullable | |
| `platform_shipment_id` | string | ID del shipment en ML |
| `logistic_type` | string nullable | `'self_service'` (Flex) o null (ML normal) |
| `shipment_status` | string nullable | `ready_to_ship`, `shipped`, `delivered`, etc. |
| `shipment_substatus` | string nullable | Subestado detallado |
| `pdf_path` | string nullable | Ruta local en `storage/app/mercadolibre/labels/` |
| `downloaded_at` | timestamp nullable | |

> Cada cambio de estado genera una nueva fila (historial). La relación `Order::latestMlPdf()` devuelve siempre la más reciente.

---

## Rutas

```
GET  /                          → redirect a /dashboard
GET  /dashboard                 → Dashboard con stats y gráfico 7 días
GET  /orders                    → Tabla de órdenes (tab: woocommerce | mercadolibre)
POST /orders/sync               → Dispara Artisan sync en tiempo real
PATCH /orders/{order}/status    → Actualiza estado en WC (solo WooCommerce)
PATCH /orders/{order}/fulfillment → Estado interno de bodega (todas las plataformas salvo presencial)
GET  /products                  → Listado de productos
GET  /rentabilidad              → Dashboard de rentabilidad
PATCH /variants/{variant}/cost  → Guarda cost_price de una variante
GET  /ml-pdfs/{mlPdf}/download  → Descarga PDF de etiqueta (usada desde la tabla de Órdenes)
GET  /reports/inventory         → Inventario con edición de costos
GET  /catalogo                  → Catálogo maestro: productos, fotos y variantes con stock
GET  /publicador                → Publicador IA: chat con Claude + vistas previas por canal
GET  /stock                     → Stock centralizado: variantes, ajustes, estado por canal y enlaces de ventas
GET  /api/v1/products           → API pública (solo lectura) para el sitio nuevo; ver documentacion/api-sitio.md
GET  /sitio-web                 → Sitio web: menús, home, ajustes y páginas de contenido (solo admin)
GET  /pos                       → Venta en Tienda: grilla de productos + carrito
POST /pos/checkout               → Cobra el carrito y genera Order (platform='presencial')
POST /pos/products               → Crea un producto del catálogo presencial
POST /pos/products/{product}     → Actualiza nombre/foto de un producto presencial
DELETE /pos/products/{product}   → Elimina un producto presencial
POST /pos/products/{product}/variants          → Agrega una talla/precio
POST /pos/products/{product}/variants/reorder  → Guarda el orden (drag & drop) de las tallas
PATCH /pos/variants/{variant}    → Edita talla/precio/precio mayorista
DELETE /pos/variants/{variant}   → Elimina una talla
GET  /reclamos                   → Reclamos y devoluciones de Mercado Libre
GET  /facturacion                → Facturación: ventas/compras del SII por mes
POST /facturacion/sync           → Actualiza un mes desde SimpleAPI (gasta cuota)
GET  /facturacion/export         → CSV del mes (sin gastar cuota)
POST /orders/{order}/webpay/refund → Reembolso Webpay (solo admin)
GET  /ml/callback               → OAuth callback de ML
```

Todas las rutas (excepto `/ml/callback`) requieren autenticación (`auth` middleware).

---

## Comandos Artisan

### `php artisan sync:mercadolibre`

Sincroniza órdenes de Mercado Libre.

```bash
# Solo últimas 24 horas (default)
php artisan sync:mercadolibre

# Desde una fecha específica (resync histórico)
php artisan sync:mercadolibre --after=2024-01-01T00:00:00Z

# Con offset y límite (paginación manual)
php artisan sync:mercadolibre --offset=100 --limit=50
```

**Qué hace:**
1. Llama a `/orders/search` paginando hasta agotar resultados
2. Por cada orden: calcula `sale_fees` (fee × qty), obtiene `shipping_cost` desde `/shipments/{id}/costs`
3. Guarda/actualiza `Order` y recrea `Sale`s
4. Descarga PDF de etiqueta si está disponible
5. Envía email agrupado por `pack_id` si hay órdenes nuevas

### `php artisan sync:falabella`

Sincroniza órdenes de Falabella Seller Center.

```bash
php artisan sync:falabella                              # últimas 24 h
php artisan sync:falabella --after=2026-06-01T00:00:00Z # histórico
```

**Qué hace:** `GetOrders` paginado → por cada orden `GetOrderItems` (precios, SKU, envío) → persiste `Order`/`Sale`/`Product` con `platform='falabella'` → descarga etiqueta vía `GetDocument` (guardada en `ml_pdfs` con `platform='falabella'`) → email de orden nueva. La API usa firma HMAC-SHA256 (ver `FalabellaService`). El `received_amount` es estimado (`total − envío`); la comisión de venta queda en 0 hasta integrar la API de finanzas.

**Confirmar envío desde el sistema:** en `/orders?tab=falabella`, las órdenes `pending` ("Por confirmar") tienen un botón *Confirmar envío* (`POST /orders/{order}/falabella/confirm` → `OrdersController::confirmFalabella` → `FalabellaService::setStatusToReadyToShip`) equivalente a "Confirmar" del panel: pasa la orden de `pending` a `ready_to_ship`. Antes de enviar vuelve a consultar el estado real en Falabella (si ya no está pendiente, no hace nada), prueba combinaciones de parámetros (`DeliveryType=dropship`, `ShippingProvider`, `PackageId`) solo ante errores de parámetros, y tras confirmar relanza `sync:falabella` y abre la etiqueta PDF. Es una acción **real e irreversible**; en el panel Falabella pide confirmarla solo con la etiqueta ya impresa (la etiqueta de las pendientes ya se descarga con el sync). Los parámetros exactos de `SetStatusToReadyToShip` **no estaban documentados del todo**: validar con la primera orden real. "Cancelar" no está integrado. **Confirmación automática:** con `FALABELLA_AUTO_CONFIRM=true` el propio `sync:falabella` confirma (misma lógica, `FalabellaService::confirmOrder`) toda orden que quede `pending` tras guardarla; apagada por defecto porque es irreversible y la etiqueta definitiva se descarga en el sync siguiente. **Forma de envío:** la tabla de Falabella marca cada orden como «Envío Falabella» (punto de entrega o domicilio/Next day) o «Envío directo por seller», según `ShippingProviderType`/`ShipmentProvider` guardados en `raw_json` ([`FalabellaShipping`](app/Support/FalabellaShipping.php); `direct`/`falaflex` = directo por seller). Toda confirmación (botón o automática) queda registrada en `orders.confirmed_at` y `confirmed_via` (`manual`|`auto`) y la tabla de Falabella muestra «✓ Confirmada automáticamente» o «✓ Confirmada desde el sistema» bajo el estado. Las órdenes llegan por `GetOrders` solo con las credenciales de la cuenta correcta (si la lista viene sin órdenes nuevas, revisar que `FALABELLA_USER_ID`/`FALABELLA_API_KEY` sean los de la cuenta que ve las ventas).

### `php artisan sync:paris`

Sincroniza órdenes de Paris Marketplace.

```bash
php artisan sync:paris                              # últimas 24 h
php artisan sync:paris --after=2026-06-01T00:00:00Z # histórico
```

**Qué hace:** trae **todas** las órdenes desde `GET /v1/orders` (la API de Paris **no** es Mirakl, es una API REST propia de Cencosud — ver [`documentacion/plan-integracion-paris.md`](documentacion/plan-integracion-paris.md) para el detalle de cómo se descubrió). Cada orden ya incluye sus ítems (`subOrders[].items[]`) y su etiqueta de envío (`subOrders[].label[]`, URL directa a PDF/ZPL) — sin llamadas extra. El filtrado por `--after` se hace del lado del cliente porque la API ignora los parámetros de fecha/paginación. Persiste `Order`/`Sale`/`Product` con `platform='paris'` → descarga etiqueta (`ml_pdfs` con `platform='paris'`) → email de orden nueva. Autenticación: header `Authorization: Bearer {API_KEY}` (ver `ParisService`). El `received_amount` usa `total - comisión - envío`, tomando `commission` (real, por ítem) y `shippingCost`/`cost` que la propia orden expone — más preciso que la estimación de Falabella.

### `php artisan sync:woocommerce`

Sincroniza órdenes de WooCommerce desde la API REST de WC.

**Aviso por correo:** `NuevaOrdenWooCommerce` (con PDF) se envía **solo cuando la orden está pagada** (`processing` o `completed`, `SyncWooCommerce::PAID_STATUSES`), una sola vez (`orders.new_order_notified_at`, reclamada atómicamente; si el correo falla se reintenta en el siguiente sync). Las órdenes `pending`, `on-hold`, canceladas o fallidas no avisan, porque pueden no pagarse nunca.

**Retirar WooCommerce:** con `WOOCOMMERCE_RETIRED=true` (tras reemplazar la tienda por el sitio nuevo) no hay sincronización (programada, manual ni por botón) y el cambio de estado de sus órdenes antiguas se guarda solo aquí (el correo de entrega sigue saliendo). En `/orders` desaparece su pestaña y la de la tienda nueva pasa a llamarse «Sitio Web» con ambas (cada fila trae `platform` y el detalle se decide por ella). Las órdenes se conservan. Antes: sincronizar el historial e importar el catálogo.

### Sync programado (scheduler)

Definido en `routes/console.php`. Todos los syncs corren **cada 30 minutos** (`everyThirtyMinutes()`), trayendo órdenes desde las 00:00 del día anterior:

```php
Schedule::command('sync:woocommerce')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('sync:mercadolibre')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('sync:falabella')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('sync:paris')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('ml:refresh-token')->cron('0 */5 * * *');
```

> En producción (HostGator/cPanel) requiere un cron job que ejecute `php artisan schedule:run` cada minuto. Verificar con `php artisan schedule:list`.

---

## Servicios

### `MercadoLibreService`

Cliente para la API de ML. Maneja auto-refresh del token OAuth.

| Método | Descripción |
|--------|-------------|
| `searchOrders($sellerId, $offset, $limit, $after)` | Lista órdenes paginadas |
| `getItem($itemId)` | Datos de un ítem (variaciones, tallas) |
| `getShipment($shipmentId)` | Estado del envío |
| `getShipmentNetCost($shipmentId, $logisticType)` | Costo neto de envío para el vendedor |
| `getShipmentLabel($shipmentId)` | PDF de etiqueta (binario) |
| `refreshAccessToken($persistInEnv)` | Renueva tokens y opcionalmente los persiste en `.env` |

#### Cálculo de `shipping_cost` (lógica crítica)

```
No Flex:  shipping_cost = senders[0].cost
Flex:     shipping_cost = senders[0].cost - receiver.save
          (puede ser negativo → bonificación para el vendedor)
```

El endpoint es `GET /shipments/{id}/costs`. **No viene en la orden directamente.**

### `WooCommerceService`

Cliente REST para WooCommerce. Usa Basic Auth con consumer key/secret del `.env`.

**Cambio de estado:** `updateOrderStatus($orderId, $status)` actualiza el estado directamente en WooCommerce vía `PUT /wc/v3/orders/{id}`. Se dispara desde el selector de estado en el detalle de una orden WooCommerce en `/orders` (`PATCH /orders/{order}/status` → `OrdersController::updateStatus`), que primero actualiza en WooCommerce y luego localmente — si la API falla, no se guarda el cambio local. El slug que viaja a la API es siempre el original de WooCommerce (`pending`, `processing`, `on-hold`, `completed`, `cancelled`, `refunded`, `failed`); en el frontend ([`Orders/Index.jsx`](resources/js/Pages/Orders/Index.jsx)) esos slugs se traducen a español solo para mostrar (`toSpanishOrderStatus`), nunca se envía ni se guarda el texto traducido.

**Correo de entrega:** al cambiar el estado a `completed` (y no venía ya de `completed`, para no reenviar en cada guardado), `OrdersController::updateStatus` envía [`PedidoEntregadoWooCommerce`](app/Mail/PedidoEntregadoWooCommerce.php) al `customer_email` de la orden, avisando que su pedido fue entregado. Es un correo nuestro, independiente de los correos nativos de WooCommerce (confirmación de compra, etc.), que WooCommerce sigue enviando por su cuenta según su propia configuración de Ajustes → Correos electrónicos — este sistema no los reemplaza ni los controla.

---

## Variables de Entorno (`.env`)

```env
# Base de datos
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sistemagyc
DB_USERNAME=root
DB_PASSWORD=

# MercadoLibre
MERCADOLIBRE_CLIENT_ID=
MERCADOLIBRE_CLIENT_SECRET=
MERCADOLIBRE_TOKEN=           # access_token (se renueva automáticamente)
MERCADOLIBRE_REFRESH_TOKEN=   # se actualiza automáticamente en .env
MERCADOLIBRE_USER_ID=         # seller ID numérico
MERCADOLIBRE_URL=https://api.mercadolibre.com

# WooCommerce
WOOCOMMERCE_URL=https://tu-tienda.com
WOOCOMMERCE_KEY=ck_...
WOOCOMMERCE_SECRET=cs_...

# Falabella Seller Center
FALABELLA_URL=https://sellercenter-api.falabella.com
FALABELLA_USER_ID=          # email del usuario Seller Center
FALABELLA_API_KEY=          # API key (secreto de la firma HMAC)
FALABELLA_OPERATOR_CODE=facl  # código de operación de Chile para publicar productos

# Paris Marketplace (API REST propia de Cencosud, NO Mirakl)
PARIS_URL=https://api-developers.ecomm.cencosud.com
PARIS_API_KEY=               # se genera en Mi Cuenta → Integraciones

# Publicador IA (Claude)
ANTHROPIC_API_KEY=            # clave de console.anthropic.com
ANTHROPIC_MODEL=claude-opus-5-5
PUBLISHER_DAILY_BUDGET_USD=5

# Email
MAIL_MAILER=smtp
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
```

---

## Flujo de Datos — Inertia.js

No existe una API REST separada. El backend pasa datos directamente a los componentes React via Inertia:

```php
// Controller
return Inertia::render('Orders/Index', [
    'orders' => $orders,      // datos paginados
    'filters' => $filters,
]);
```

```jsx
// Componente React — los props vienen del controller
export default function Index({ auth, orders, filters }) { ... }
```

Para mutaciones (guardar costo, cambiar status), se usa `axios.patch()` o `router.post()` de Inertia.

---

## Módulo: Venta en Tienda (POS)

Pantalla (`/pos`, [`PosController`](app/Http/Controllers/PosController.php) → [`Pos/Index.jsx`](resources/js/Pages/Pos/Index.jsx)) para registrar ventas presenciales (tienda física) como una plataforma más del sistema.

**Catálogo:** productos con `source='presencial'` (independientes de WooCommerce/ML). El catálogo inicial (Body, Body Beatle, Camiseta, Camiseta Beatle Panty, Polera, Polera Beatle, Pantalón buzo, Ajuar) se crea vía migración solo con el nombre — talla, precio y foto se cargan después desde la propia pantalla (botón ⚙️ en cada tarjeta), porque son datos del negocio que no correspondía inventar en el código. Un producto sin tallas configuradas (`variants` vacío) abre directo el modal de gestión al hacer clic. Un producto con una sola variante de `size = null` se agrega al carro directo, sin selector de talla (para productos únicos, sin variantes, que se irán agregando después).

**Precio mayorista:** cada `product_variant` puede tener `wholesale_price`. Se aplica cuando el carrito acumula 3+ unidades (`PosController::WHOLESALE_MIN_QTY`) de **la misma talla** — no se mezclan tallas distintas del mismo producto para alcanzar el umbral. El cálculo se hace en el frontend para la vista previa del carrito y se **recalcula en el backend** al cobrar (`PosController::checkout`), nunca se confía en el precio que manda el cliente.

**Orden de tallas:** `product_variants.sort_order` define el orden en que aparecen las tallas en el selector y en el modal de gestión; se reordena arrastrando (`framer-motion` `Reorder`) y se persiste vía `POST /pos/products/{product}/variants/reorder`.

**Al cobrar:** se crea un `Order` con `platform='presencial'`, `platform_order_id` correlativo tipo `PDV-00001` (`PosController::nextOrderNumber()`), `shipping_cost=0`, `sale_fees=0` y `received_amount = total` (no hay comisión ni envío en venta presencial). Cada línea del carrito genera un `Sale` con el precio unitario efectivo ya calculado (normal o mayorista). El nombre del cliente es opcional y no se pide email.

**Dónde se ven estas ventas:** al ser `Order`/`Sale` reales, `presencial` es un tab más en **Órdenes** (`/orders?tab=presencial`) y en **Rentabilidad** (`/rentabilidad?tab=presencial`) — igual que Falabella/Paris, sin botón de "Sincronizar" (no hay API externa, se carga solo al cobrar desde `/pos`). También se suman a los totales agregados del Dashboard (no filtra por plataforma).

**Imágenes:** se guardan en `storage/app/public/pos/` vía `Storage::disk('public')`. Requiere `php artisan storage:link` (symlink `public/storage` → `storage/app/public`) — verificar que exista en producción, ya que ahí no hay migraciones automáticas de este paso.

> **Fuera de alcance (v1):** no se descuenta stock (no hay columna de stock por talla, solo `products.stock` a nivel de producto general, no aplica a POS), no se registra método de pago, no hay boleta/comprobante imprimible.

---

## Módulo: Catálogo maestro (base del publicador multicanal)

Pantalla `/catalogo` ([`CatalogController`](app/Http/Controllers/CatalogController.php) → [`Catalogo/Index.jsx`](resources/js/Pages/Catalogo/Index.jsx)). Es la fuente de verdad de los productos que se publicarán en el sitio nuevo, Mercado Libre y Falabella (plan completo en [`documentacion/plan-publicador-ia.md`](documentacion/plan-publicador-ia.md)). Los productos del catálogo tienen `products.source = 'catalogo'` (constante `Product::SOURCE_CATALOG`, scope `Product::catalog()`); **no** mezcla los sincronizados desde WooCommerce/ML ni los del POS.

- **Producto:** nombre, marca, material, género, edad, estado (`draft/active/archived`), descripción y SEO (`seo_title`, `seo_description`, `slug` único autogenerado).
- **Variantes:** talla + color (cada combinación es una variante) con SKU, código de barras (`ean`), precio y **stock** (`product_variants.stock`). La clave única es `(product_id, size, color)`; `color` es `''` (no null) cuando no aplica, para que el POS conserve el comportamiento anterior de `(product_id, size)`. El costo se sigue ingresando en `/inventario`. Aún **no** se descuenta stock por ventas (Fase 9 del plan).
- **Fotos** (`product_images`): [`ImageService`](app/Services/ImageService.php) exige mínimo 500x500 px, reduce a máximo 2000 px, corrige la rotación EXIF, quita metadatos y guarda siempre JPG en `storage/app/public/catalog/{product_id}/` (límites de Falabella; máx. 12 por producto, ver `config/catalog.php`). Arrastrables; la primera es la principal. Requiere `php artisan storage:link` y que `public/storage` sea accesible por HTTPS (los canales descargan las fotos desde ahí).
- **Tablas preparadas para fases siguientes:** `channel_listings` (estado de publicación por variante y canal) y `channel_catalog_cache` (categorías/atributos de cada canal).
- **Capa de canales** (`app/Services/Channels`): interfaz `ChannelPublisher` (sugerir categoría, atributos, validar, publicar, stock, precio, estado) con adaptador `MercadoLibrePublisher` y stubs de Falabella/sitio; `ChannelManager::for('mercadolibre')`. En Mercado Libre Chile cada talla+color es un ítem propio con `family_name` (no admite `variations`). Catálogos de categorías/atributos cacheados en `channel_catalog_cache`.
- **Motor de IA** (`app/Services/Publisher`, Fase 3 del plan): `PublisherAgent` corre el bucle de herramientas con Claude (SDK `anthropic-ai/sdk`, modelo `ANTHROPIC_MODEL`, por defecto `claude-opus-5-5`) y guarda cada mensaje de la API tal cual en `publisher_messages` (de solo agregado, para no invalidar los bloques `thinking`). Herramientas: `find_similar_products`, `suggest_category`, `get_required_attributes`, `check_title` y `save_draft` (única salida: guarda una versión en `listing_drafts` tras validarla con `DraftValidator` contra las reglas reales de cada canal). **No existe herramienta de publicar**: eso será solo el botón del usuario tras aprobar. `RunPublisherTurn` ejecuta cada turno en cola (reintenta errores transitorios de la API; tope diario y por conversación en `BudgetGuard`). Prueba por consola: `php artisan publisher:try "texto" --image=foto.jpg --show-draft` (gasta créditos). Requiere `ANTHROPIC_API_KEY` en el `.env`; configuración en `config/publisher.php`.
- **Pantalla `/publicador`** (Fase 4, [`PublisherController`](app/Http/Controllers/PublisherController.php) → [`Publicador/Index.jsx`](resources/js/Pages/Publicador/Index.jsx) + `Components/Publisher/*`): chat con adjuntos (arrastrar, pegar o 📎) a la izquierda y, a la derecha, el borrador vigente con pestañas Producto / Sitio web / Mercado Libre, vista previa aproximada de cada canal (Google + ficha del sitio; ficha de ML), modo Editar y botón **Aprobar**. El turno corre según `PUBLISHER_RUN_MODE`: `queue` (por defecto; en producción lo procesa `queue:work --stop-when-empty` desde `schedule:run` cada minuto; en local hay que correr `php artisan queue:work`), `after_response` o `sync`. La pantalla consulta cada 2 s solo lo nuevo. Una edición manual crea una versión `source='manual'` y, al siguiente mensaje, Claude recibe una nota oculta con esa versión para no pisarla. Aprobar congela `payload_hash`; editar después quita la aprobación. **Producto manual (sin IA):** el botón *＋ Producto manual (formulario)* (`POST /publicador/manual`) crea una conversación con un borrador en blanco (`source='manual'`, `ManualDraft::blank()`) que se llena en las pestañas Producto / Sitio web / Mercado Libre: fotos subidas desde el formulario (`POST /publicador/conversations/{id}/images`, mínimo 500 px, quedan en un mensaje oculto y solo esas se pueden quitar), buscador de categorías reales (`GET /publicador/channels/{canal}/categories?q=`) que al elegir una trae sus atributos obligatorios, y el mismo recorrido de validar → aprobar → publicar. Si después se le escribe a Claude en esa conversación, recibe el borrador (nota oculta) y ve las fotos, así que el formulario y el chat se pueden combinar. **Precio por plataforma:** en cada variante del borrador, `price` es el precio del **sitio** y `channel_prices.mercadolibre` el de Mercado Libre (null = igual al del sitio); los fija el dueño en la pestaña *Producto* y la IA no los calcula ni los pierde (`App\Support\ChannelPrices`, `SaveDraftTool` conserva los de la versión anterior). Mercado Libre publica cada ítem a su precio propio y valida el mínimo de la categoría contra él; el catálogo maestro, el sitio y su API siguen con el precio del sitio. Hoy no se envían cambios de precio a los canales después de publicar. Cada borrador tiene casillas «Publicar en:» (`listing_drafts.enabled_channels`, por defecto todas, mínimo una): no es contenido, así que cambiarlas no quita la aprobación; una plataforma apagada no bloquea la aprobación con sus errores, no se puede publicar ahí (422) y la elección pasa a las versiones nuevas (de Claude o manuales). El HTML del sitio escrito por la IA se re-sanea en el navegador con una lista corta de etiquetas sin atributos. 
- **Publicar en Mercado Libre** (Fase 5): botón *Publicar* en un borrador **aprobado** y sin cambios (`POST /publicador/drafts/{draft}/publish`, solo por clic del usuario; el agente de IA no puede llamarlo). [`DraftPublisher`](app/Services/Publisher/DraftPublisher.php): (1) comprueba aprobación y `payload_hash`; (2) [`CatalogMaterializer`](app/Services/Publisher/CatalogMaterializer.php) pasa el borrador al catálogo maestro (producto en estado `draft`, variantes por talla+color, fotos del chat adoptadas con mínimo 500 px); (3) [`MlItemBuilder`](app/Services/Channels/MlItemBuilder.php) arma **un ítem por variante** (mismo `family_name`, sin `variations`; precio, stock y SKU salen de la variante; atributos fijos como GENDER se completan solos; EAN → GTIN); (4) **valida todas** las variantes con `POST /items/validate` y, si una falla, **no crea ninguna**; (5) crea de a una y guarda `channel_listings` (ID, URL, estado, error). Es **idempotente por variante** (lo ya publicado no se repite) y `PublishDraft` no reintenta solo (una respuesta perdida duplicaría la publicación). Fotos: por URL pública si `APP_URL` lo es, o subidas a ML con `/pictures/items/upload` en local (`PUBLISHER_ML_PICTURE_MODE`). Sin actualizar publicaciones existentes todavía (precio/stock: Fase 9).
- **API del sitio web y publicar en el sitio** (Fase 6): API de **solo lectura** en `/api/v1` (`products`, `products/{slug}`, `facets`, `sitemap`) protegida con `SITE_API_TOKEN` (Bearer o `X-Api-Key`; sin clave responde 503), con ETag/304, CORS solo para `SITE_ALLOWED_ORIGIN` y 120 req/min. Contrato completo en [`documentacion/api-sitio.md`](documentacion/api-sitio.md). [`SiteCatalog`](app/Services/Site/SiteCatalog.php) es el único punto por donde sale información: solo productos `catalogo` + `active` + (por defecto) con stock; **nunca** costos, mayorista, stock exacto ni IDs de otros canales; el HTML escrito por la IA se re-sanea con [`HtmlSanitizer`](app/Support/HtmlSanitizer.php). `SitePublisher` es el canal «sitio»: publicar = dejar el producto `active` (el sitio lee precio/stock en vivo), con `SITE_ASSETS_URL` opcional para fijar de dónde salen las fotos que entrega la API (por defecto `APP_URL`) y aviso opcional `SITE_REVALIDATE_URL` (si falla, no deshace la publicación). Republicar actualiza la ficha pero **no cambia el slug** ya publicado. El contenido propio de la ficha (HTML, bullets, FAQ) se guarda en `products.attributes.site`.
- **Falabella — base de publicación** (Fase 7, **aún sin conectar al chat ni a «Publicar»**): [`FalabellaPublisher`](app/Services/Channels/FalabellaPublisher.php) con `FalabellaCatalog` (árbol de 2.645 categorías hoja, atributos y 41.000 marcas en caché), `FalabellaXmlBuilder` (ProductCreate/Image/UpdateStock/ProductUpdate), POST firmado en `FalabellaService::request()`, `FalabellaRateLimiter` (límite documentado: tras 50 llamadas ≥2 min entre llamadas y ≤770 al día) y seguimiento de feeds (`channel_feeds`, `FalabellaFeedTracker`, `php artisan falabella:poll-feeds` cada 5 min): producto creado → se envían las fotos → `live`. Falabella no tiene «validar sin publicar»: `validate()` revisa todo en local (categoría hoja, marca existente, atributos obligatorios, medidas del paquete, fotos https públicas, descripción 6–25.000). Cada talla/color va como producto aparte si la categoría tiene el atributo `Variation` (no admite multivariación). **Bloqueo real:** el árbol de la cuenta no trae ninguna categoría de ropa/moda y la marca «GYC» no existe en Falabella (existe «GENERICO»); ver `documentacion/plan-publicador-ia.md` §9 y Fase 7.
- **Stock centralizado** (Fase 9, pantalla `/stock`): el stock de verdad vive en `product_variants.stock` del catálogo maestro y **solo cambia por [`StockService`](app/Services/Stock/StockService.php)** (transacción con la fila bloqueada, bitácora `stock_movements`, idempotente por `ref`; nunca negativo: una **venta** que supera lo que hay —sobreventa real— baja a 0 y anota lo que faltó, un ajuste manual negativo se rechaza). Cada venta se asocia con una variante por `stock_links` = (canal, ID de la publicación [`products.source_id`; en el POS, la variante del POS], talla, color), gana el enlace más específico; las publicaciones hechas desde el Publicador IA se enlazan solas (`ChannelListing::booted`), las demás se enlazan por SKU o a mano en la pestaña *Sin enlazar* (o se *ignoran*). [`StockOrderSync`](app/Services/Stock/StockOrderSync.php)`::applySafely($order)` se llama tras guardar las ventas en **los cuatro syncs**, en `sync:ml-updates`, al cambiar el estado de una orden WooCommerce y al cobrar en el POS: descuenta una vez (clave `order:{id}`) si la orden sigue vigente (`Order::isCounted()`, misma regla que los reportes) y devuelve lo descontado si se cancela/devuelve/reembolsa por completo; solo cuentan los pedidos hechos **después** de crearse el enlace. [`StockPusher`](app/Services/Stock/StockPusher.php) (`php artisan stock:push`, cada 5 min) envía a Mercado Libre y Falabella solo lo que cambió (compara con `channel_listings.synced_stock`; ML por publicación, Falabella en un solo feed) respetando `STOCK_SAFETY_BUFFER`; `StockReconciler` consulta el stock real en ML. El Dashboard cuenta «bajo stock» sobre estas variantes (`STOCK_LOW_THRESHOLD`). **Límites:** no se envía stock a publicaciones antiguas de ML con variaciones, a WooCommerce ni a Paris (sin adaptador de escritura); el sistema se entera de una venta cuando corre el sync de órdenes (cada 30 min) y de ahí al canal pasan hasta 5 min más; la sobreventa en ese intervalo puede ocurrir.
- **Precios después de publicar** (pestaña *Precios* de `/stock`): cada publicación (`channel_listings`) tiene `price` propio (null = sigue el precio del sitio, `product_variants.sale_price`) y `synced_price` (lo último enviado). [`PricePusher`](app/Services/Stock/PricePusher.php) (`php artisan price:push`, cada 5 min; `--dry-run`, `--force`; apagable con `PRICE_AUTO_PUSH=false`) envía a Mercado Libre (`PUT /items/{id}`, uno por publicación) y Falabella (un solo feed `ProductUpdate`) solo lo que difiere. Protecciones: precio > 0, no bajo el mínimo de la categoría de ML, y un cambio mayor a `PRICE_MAX_CHANGE_PCT` (50 %) queda **retenido** hasta que el dueño lo confirma (`POST /stock/listings/{id}/price/confirm`). Si Falabella rechaza el feed, `synced_price` se borra y se reenvía. Republicar un borrador ya no pisa el stock ni el precio del sitio de variantes existentes. **Sin validar en vivo:** el `PUT` de precio en ML. No aplica a publicaciones antiguas con variaciones, WooCommerce ni Paris.
- **Importar el catálogo de WooCommerce** (`php artisan catalog:import-woocommerce`, [`WooCommerceImporter`](app/Services/Catalog/WooCommerceImporter.php)): lee (solo lectura) productos y variaciones de la tienda actual y los pasa al catálogo maestro que alimenta la API del sitio nuevo. Trae nombre, **slug igual al de WooCommerce** (para no perder URLs/SEO), descripción (texto plano + HTML saneado en `attributes.site.description_html`), SEO de Yoast (título, meta descripción, palabra clave), **categorías** (`attributes.categories`, expuestas en la API como `categories` y filtro `?category=`), tallas con el orden de la tienda, precios, fotos (descargadas y normalizadas por `ImageService`, con su texto alternativo) y el ID/permalink original en `attributes.woocommerce`. Idempotente (por `attributes.woocommerce.id`): `--update` refresca contenido y suma tallas nuevas pero **nunca** toca precio, stock, costo, estado ni slug; `--dry-run` no guarda nada; `--activate` deja activos los publicados (por defecto todo entra como **borrador**, así nada sale al sitio sin revisar); `--only=ID`, `--limit=N`, `--no-images`. **WooCommerce de G&C no guarda cantidades de stock**, por eso todo entra con stock 0 y hay que cargarlo en `/stock`; el contador «bajo stock» del Dashboard solo cuenta productos activos. Las variaciones desactivadas se omiten; las fotos bajo 500 px o ilegibles se informan sin detener la importación.
- **Productos → Sitio Web = editor del catálogo maestro** (`/products`, [`ProductsController`](app/Http/Controllers/ProductsController.php), [`Products/Index.jsx`](resources/js/Pages/Products/Index.jsx)): esa pestaña lista los productos `catalogo` (lo importado de WooCommerce y lo publicado para el sitio nuevo; **no** los `source='woocommerce'` que solo sirven para ligar ventas) con foto, categorías, precio, stock y estado, buscador y filtro por estado. Al hacer clic se abre el mismo editor de **Catálogo** (`Components/Catalog/ProductEditor.jsx`, compartido): *Datos y SEO* (incluye el origen de WooCommerce: ID, estado, dirección anterior, etiquetas), *Contenido del sitio* (categorías, palabra clave, descripción HTML saneada al guardar, puntos destacados, preguntas frecuentes), *Fotos* y *Variantes*. Desde el encabezado: **Activar / Desactivar** (`PATCH /catalogo/products/{product}/status`: active ↔ draft, lo que decide si la API del sitio lo muestra) y **Eliminar** (producto, variantes y fotos). `CatalogController::update` solo toca categorías/contenido del sitio si vienen en la petición y siempre conserva el resto de `attributes`; las fotos de estas pantallas van con dirección relativa (`/storage/…`) para verse desde cualquier host; `CatalogPresenter` arma los datos para ambas pantallas. Las pestañas Mercado Libre / Falabella / Paris siguen siendo listas de solo lectura de lo sincronizado.
- **Llevar el catálogo a otra instalación** (`catalog:export` / `catalog:import {zip} --dry-run`, [`CatalogTransfer`](app/Services/Catalog/CatalogTransfer.php)): empareja por slug, copia fotos y categorías, conserva stock y costo del destino y archiva los productos que ya se unieron por color.
- **Colores (un producto, varios colores):** el color es de la variante y de la foto (`product_images.color`; al asignarlo se renombra el archivo `slug-color-xxxxxx.jpg` y se completa el texto alternativo). Tono del puntito: `config/colors.php` o `products.attributes.colors`. En Productos se seleccionan varios y *Unir como colores* ([`ColorMerger`](app/Services/Catalog/ColorMerger.php)): el primero conserva todo, las variantes mantienen su id, los demás quedan archivados y sus slugs (`attributes.previous_slugs`) siguen respondiendo en la API; respaldo JSON en `storage/app/private`. El importador de WooCommerce no toca productos unidos. Separar un producto solo si cambia precio o tela.
- **Contenido inicial del sitio** (`php artisan site:defaults [--dry-run] [--force]`): carga menús, home (con su imagen) y métodos de envío desde `database/data/`; solo completa lo que falta.
- **Banco de imágenes** (`/banco-imagenes`, [`ImageBank`](app/Services/Catalog/ImageBank.php)): todas las fotos de productos y del sitio, con buscador; en el editor del producto, Fotos → *Elegir del banco* copia el archivo (no lo comparte).
- **Orden de productos:** Productos → *↕ Ordenar* (arrastrar) guarda `products.site_position`; rige el orden por defecto de la API (`newest`) y desempata `featured` después del orden de la categoría. Los productos sin posición (nuevos) salen primero.
- **Categorías propias** (`/categorias`, [`CategoriesController`](app/Http/Controllers/CategoriesController.php), tablas `categories` + `category_product`, modelo [`Category`](app/Models/Category.php)): entidad aparte de los productos, pensada para filtros y páginas del sitio. Campos: nombre, slug único (URL), descripción, SEO (título y meta), categoría padre (**solo dos niveles**), orden y activa/oculta. Un producto tiene varias. Se administran desde Productos → *Categorías*; el editor del producto las asigna (escribir un nombre nuevo la crea) y el importador de WooCommerce las crea sin pisar las ya editadas. Eliminar una categoría **no** borra productos (solo se desligan; las hijas quedan principales). La migración `create_categories_table` pasó las que estaban como texto en `products.attributes.categories` a la tabla. **API:** `GET /api/v1/categories` (activas, orden del menú, con `product_count` de productos visibles y SEO) y `/categories/{slug}` (+ subcategorías); `?category=slug` en `/products` y `categories` en `/facets` usan solo las activas; ruta pública configurable con `SITE_CATEGORY_PATH` (`/categoria/{slug}`).
- **Sitio web** (`/sitio-web`, solo administradores: `users.is_admin` + gate `manage-site`; los usuarios que existían al migrar quedan admin, los registrados después no): administra todo el contenido público además de los productos. El sitio (Next.js, repo `gyc-tienda`) no tiene BD, así que todo sale por la API. Pestañas: *Menús* (header con un nivel de submenú y footer en columnas), *Home* (hero, tarjetas de categorías, secciones de productos con botón opcional `cta`, beneficios; cada bloque puede dejarse «sin personalizar» y el sitio usa su valor por defecto), *Ajustes* (anuncio, texto del footer, WhatsApp, nota final) y *Páginas* (contenido HTML saneado, activar/ocultar). Todo vive en [`SiteContent`](app/Services/Site/SiteContent.php) (único punto de lectura y escritura; valida, limpia y resuelve) con documentos JSON en `site_settings` (`menu_header`, `menu_footer`, `home`, `site`) y la tabla `site_pages`. Los destinos de enlace son siempre {tipo, valor} (`SiteLinks`: inicio, categoría, género, edad, catálogo, promos, página, enlace libre) y el sistema resuelve el `href`; solo se aceptan rutas relativas o `http(s)` (se rechaza `javascript:` al guardar y se vuelve a comprobar al entregar). Las imágenes se suben a `storage/app/public/site/` (`POST /sitio-web/imagenes`, JPG normalizado, mínimo 300 px) y se guarda solo la ruta `site/…jpg`. **Categorías = páginas de catálogo:** `categories` suma `title`, `banner_path/alt`; `category_product` suma `position` y `is_featured` (*Orden y destacados* en `/categorias`; `GET /products?sort=featured`). El slug de una categoría o página **publicada** no cambia (hay que ocultarla antes). Cada guardado avisa al sitio con `SiteNotifier` (`menu|home|category|page.updated` + `path`); si falla, se guarda igual y se muestra una advertencia. Endpoints nuevos de la API: `/menu` (404 si nunca se configuró), `/home`, `/pages`, `/pages/{slug}`, `/categories` (solo con productos visibles), `sort=featured` y categorías/páginas en `/sitemap`; contrato en [`documentacion/api-sitio.md`](documentacion/api-sitio.md).
- **Cuentas de clientes del sitio** (`/api/v1/customers`, [`CustomerController`](app/Http/Controllers/Api/V1/CustomerController.php) + [`CustomerAuth`](app/Services/Site/CustomerAuth.php)): registro, login con correo y clave, perfil, cambio y recuperación de clave y borrado de cuenta; única parte de la API que escribe. Tablas `customers` (separada de `users`: un cliente nunca entra al panel), `customer_sessions` y `customer_password_resets` (solo hash de los tokens). La llama el servidor del sitio con `SITE_API_TOKEN`; sesión en `X-Customer-Token`, IP del visitante en `X-Client-Ip` para los límites. Sin Google ni verificación de correo; sin pantalla de clientes en el panel. Contrato en `documentacion/api-sitio.md`.
- **Tienda online** (`orders.platform='web'`, número `WEB-00001`; datos propios en `web_orders`, métodos de envío en `shipping_methods`, pestaña *Envíos* de `/sitio-web`): compra en el sitio con Mercado Pago Checkout Pro. [`CheckoutService`](app/Services/Web/CheckoutService.php) calcula todos los montos (precio normal, sin mayorista) y es idempotente por `idempotency_key`; solo [`PaymentProcessor`](app/Services/Web/PaymentProcessor.php) cambia el estado de pago, siempre a partir del pago consultado a la API (webhook firmado `/api/webhooks/mercadopago` o `web:reconcile`). Estados `pending_payment|paid|rejected|cancelled|expired|refunded`: **solo `paid` cuenta** como venta (`Order::scopeCounted()`/`isCounted()`) y entra a bodega; al despachar se envía correo con el seguimiento. El correo de pago confirmado al cliente lleva adjunto un **comprobante PDF** (`pdfs/comprobante-pedido-web`, dompdf; si falla generarlo el correo sale igual sin adjunto; aclara que no es boleta ni factura). `received_amount = total − comisión MP − costo de envío de la tienda`. El stock maestro se descuenta directo por `variant_id` (sin enlaces) y no bloquea la venta salvo `SITE_HIDE_OUT_OF_STOCK=true`. **Tarifa por región** (`shipping_methods.region_rates` + `rate_tier`, editada en *Sitio web → Envíos*, datos públicos de Blue Express en [`BlueExpressRates`](app/Support/BlueExpressRates.php)): un método puede cobrar según región y un **tramo de peso fijo por pedido** (XS hasta 0,5 kg · S hasta 3 · M hasta 6 · L hasta 20; el sistema no guarda pesos; la guía vigente es por zonas con origen Santiago, a domicilio o a punto Blue/Copec, ambas cargables con un botón), el cliente paga esa tarifa y es también el costo de la tienda (con más de `bulk_over_units` unidades en el pedido se cobra `bulk_rate_tier`; por defecto, más de 30 → M, y la descripción del método en la API lo explica; `/shipping-methods` recibe `units`); solo se ofrece en regiones con tarifa y exige región. No hay integración por API con Blue (sin etiquetas ni seguimiento automáticos). `review_note` marca pagos a revisar (monto distinto, duplicado, tardío, mediación, contracargo). «Mis compras» solo muestra órdenes hechas con sesión. Sin boleta electrónica. **Boleta o factura:** `POST /checkout` recibe `document_type` (`boleta` por defecto | `factura`) e `invoice` (RUT con módulo 11 vía [`Rut`](app/Support/Rut.php), razón social, giro, dirección, comuna, ciudad, correo opcional); se guarda en columnas `document_type` e `invoice_*` de `web_orders` (aparte del envío), se muestra en `/orders` con la marca FACTURA y botón *Copiar datos*, y `WebOrder::invoiceData()`/`scopeInvoiceRequested()` los dejan listos para Facturación. La API pública solo expone `document_type`; los datos tributarios únicamente a la cuenta dueña en «Mis compras». Emitir la factura es manual (ojo: el pago con Mercado Pago ya puede tener comprobante tipo 48 en el SII). Config y pruebas en `documentacion/api-sitio.md`.
- **Webpay Plus (Transbank), segunda pasarela de la tienda online**: el checkout acepta `payment_method` (`mercadopago` | `webpay`) y `GET /api/v1/payment-methods` lista solo las configuradas (`WEBPAY_COMMERCE_CODE` + `WEBPAY_API_SECRET`; `WEBPAY_ENVIRONMENT=integration|production`; `WEBPAY_FEE_PERCENT` estima la comisión para `received_amount`, 0 = no descuenta; `WEBPAY_RETURN_URL` por defecto `APP_URL/webpay/return`). [`Webpay`](app/Services/Web/Webpay.php) es el cliente REST v1.2 (crear, confirmar/commit, consultar); [`WebpayPayments`](app/Services/Web/WebpayPayments.php) arma el ciclo: `start()` crea un intento (`webpay_transactions`, uno por token, `buy_order` = `WEB-00001`, `-2`… en reintentos) y entrega `payment_url` (la de Transbank) + `payment_token`, que el sitio envía por POST como `token_ws`; [`WebpayController`](app/Http/Controllers/WebpayController.php) recibe la vuelta del cliente (`/webpay/return`, GET o POST, fuera de CSRF) con `token_ws` (pagó/rechazado → `settle()`), `TBK_TOKEN` (anuló) o solo `TBK_ORDEN_COMPRA` (venció) y lo redirige al resultado del sitio. **El navegador solo aporta el token**: el pago existe cuando `PUT commit` (o la consulta de estado) responde `AUTHORIZED` con `response_code` 0 y el monto de la orden, aplicado por `PaymentProcessor::applyWebpay` (idempotente, con bloqueo por orden; una orden ya pagada por otra vía **no se confirma**, así un segundo intento no cobra). `web:reconcile` consulta el estado de los intentos sin resolver (7 días) y recoge pagos que no llegaron a registrarse. No necesita webhook ni túnel en local (todo es por la vuelta del navegador). **Reembolsos:** un administrador los hace desde el detalle de la orden en `/orders` (`POST /orders/{order}/webpay/refund` → `WebpayPayments::refund`, total o parcial, irreversible; en cuotas Transbank solo permite el total). Parcial: sigue `paid` con `refunded_amount`; total: `refunded` y vuelve el stock. Los hechos en el portal de Transbank los recoge `web:reconcile --paid` solo dentro de los 7 días. No se avisa al cliente por correo. **Sin implementar:** captura diferida y Oneclick.
- **Exploración de APIs:** `php artisan publisher:probe {ml|falabella}` (solo lectura/validación) guarda respuestas crudas en `storage/app/private/probes/`. No renueva el token de ML a propósito.

## Módulo: Facturación (RCV del SII vía SimpleAPI)

Pantalla `/facturacion` ([`FacturacionController`](app/Http/Controllers/FacturacionController.php) → [`Facturacion/Index.jsx`](resources/js/Pages/Facturacion/Index.jsx)) que muestra boletas, facturas, liquidaciones y notas de crédito de **ventas y compras** tal como las tiene el SII. Usa **SimpleAPI-RCV** variante *Clave SII* (`POST {SIMPLEAPI_URL}/api/RCVEmpresas/{ventas|compras}/{mes}/{año}`, multipart con campo `input` JSON, header `Authorization: <API key>`). Solo **lista** documentos: no descarga XML/PDF.

**Cuota (lo importante):** el plan gratis da 10 consultas/mes (se renuevan el día 1); cada consulta = un lado (ventas *o* compras) de un mes, así que actualizar un mes completo cuesta 2. Respuestas sin documentos no gastan. Para no gastarla, todo se **guarda en BD** (`tax_documents`) y la pantalla nunca consulta sola:
- `tax_period_syncs`: última sincronización por lado+mes y `is_final` (mes ya cerrado → no se vuelve a consultar salvo forzar). Un mes está *abierto* durante el mes y hasta el día 20 del siguiente (el SII aún puede recibirle documentos).
- `tax_api_calls`: libro de consultas; `consumed=true` solo si trajo documentos. De ahí sale el medidor "X de N".
- Pausa mínima (`SIMPLEAPI_COOLDOWN_HOURS`, 6 h) entre consultas del mismo mes abierto; lock para evitar doble clic; si el SII devuelve un mes vacío teniendo datos guardados, **no se borran**; errores/respuestas inválidas no cuentan cuota.
- `FacturacionSyncService::ingest()` carga una respuesta ya descargada sin gastar consultas.

**Sincronización automática** (opcional, desactivada): `SIMPLEAPI_AUTO_SYNC=true` activa `facturacion:sync --auto` los domingos 23:30 en `routes/console.php` (el cron de cPanel solo corre en :00/:30, por eso no 23:59); respeta `SIMPLEAPI_AUTO_MIN_HOURS` (72 h) y deja `SIMPLEAPI_RESERVE` (4) consultas libres para uso manual. Con el plan gratis conviene dejarla apagada; al subir de plan, subir `SIMPLEAPI_MONTHLY_QUOTA` y bajar `AUTO_MIN_HOURS`. Manual: `php artisan facturacion:sync [--period=202610] [--force]`. `php artisan simpleapi:probe {ventas|compras} {mes} {año}` guarda la respuesta cruda (gasta 1 consulta).

**Cálculos:** notas de crédito (tipos 60/61/112) **restan** en totales; `vat_amount` en ventas = `montoIva`, en compras = `montoIvaRecuperable`; "IVA estimado a pagar" = IVA ventas − IVA compras (referencial, el F29 lo calcula el SII). Las boletas vienen una a una (RUT cliente `66666666-6` = sin identificar); las liquidaciones de Mercado Libre (tipo 43) aparecen como ventas.

**Variables `.env`:**
```env
SIMPLEAPI_KEY=
SII_RUT_EMPRESA=        # con guion, ej. 78517062-8
SII_RUT_USUARIO=        # usuario autorizado en el SII
SII_PASSWORD=           # clave SII (solo en el .env, nunca en git)
SIMPLEAPI_MONTHLY_QUOTA=10
```

---

## Cancelaciones, devoluciones y reclamos (Mercado Libre)

**Fuente única de verdad de los montos** — [`Order`](app/Models/Order.php): `scopeCounted()` deja fuera las órdenes con estado cancelado/devuelto/fallido (`EXCLUDED_STATUSES`) y las **reembolsadas por completo** (`refunded_amount >= total`); `EFFECTIVE_TOTAL_SQL` = `total − refunded_amount`; `keptFraction()` es la fracción vigente de una devolución parcial. Lo usan el **Dashboard** (`routes/web.php`), **Rentabilidad** (bruto y recibido escalados, recibido = `received_amount − refunded_amount`; avisa cuántas órdenes se descartaron y cuánto se devolvió), los contadores de bodega y la campana. Si se agrega una vista con totales, usar `counted()`.

**`orders.refunded_amount`:** suma de `payments[].transaction_amount_refunded` de la orden de ML (`Order::refundedFromMl`). Lo escribe `sync:mercadolibre` y, para órdenes antiguas, `php artisan sync:ml-updates` (cada hora; revisa los últimos 45 días y solo actualiza estado/reembolso/`raw_json`, sin recrear ventas ni enviar correos). Es conservador: no suma la comisión que ML pueda devolver al vendedor.

**Reclamos:** tabla `ml_claims` (modelo [`MlClaim`](app/Models/MlClaim.php), con los textos en español y `present()`), `php artisan sync:ml-claims [--debug]` cada 30 min contra `/post-purchase/v1/claims/search` (abiertos y cerrados últimos 90 días), `/claims/{id}` y `/post-purchase/v2/claims/{id}/returns`; el detalle solo se pide cuando el reclamo cambió. Cada reclamo se asocia a su venta por `resource` (order/shipment/payment). Pantalla `/reclamos` ([`ClaimsController`](app/Http/Controllers/ClaimsController.php) → `Claims/Index.jsx`), badge en Órdenes ("Reclamo: te toca actuar"/"Devolución en curso"…), detalle en el modal de la orden, contador en el menú y en la campana. Si la API responde 403, falta el permiso de Post-venta en la app de ML; `--debug` imprime el primer reclamo crudo para validar campos.

> Los endpoints de reclamos se implementaron con la estructura documentada por ML pero **aún no se validaron con un reclamo real**: la primera vez, correr `sync:ml-claims --debug` en producción y revisar `/reclamos`.

---

## Lógica de Negocio Importante

### Pack de ML
Una compra con múltiples productos en ML genera **N órdenes** con el mismo `pack_id`. En la UI se muestran agrupadas en **una sola fila**.

- `OrdersController::index()` agrupa en memoria por `pack_id` antes de paginar
- `total` del pack = suma de todos los `order.total`
- `shipping_cost` del pack = `max()` de los shipping_cost (el mismo shipment aparece en todas)
- `received_amount` del pack = `total_pack - sale_fees_pack - shipping_cost_pack`

### Rentabilidad — Received proporcional
Para distribuir el `received_amount` de una orden entre sus productos:

```
received_por_sale = order.received_amount × (sale.total / suma_totals_en_esa_orden)
```

### Flex (self_service) vs ML normal
- `logistic_type = 'self_service'` → envío Flex (el vendedor lleva el paquete)
- Para Flex: `receiver.save` en `/costs` es una bonificación que recibe el vendedor
- El costo neto puede ser **negativo** (el vendedor gana dinero con el envío)

### Cálculo de `sale_fees`
La API de ML devuelve `sale_fee` **por unidad**. Se debe multiplicar por `quantity`:

```php
$saleFees = collect($order_items)->sum(
    fn ($i) => (float) $i['sale_fee'] * (int) $i['quantity']
);
```

### Estados excluidos en rentabilidad
`cancelled`, `canceled`, `refunded`, `returned`

---

## Producción

- **Hosting:** HostGator (cPanel), sitio en `/home2/carl1309/sistema.gycconfecciones.cl` (docroot = `public/`)
- **Usuario cPanel:** `carl1309` · **IP:** `69.6.225.245`
- **Deploy:** cPanel → *Git™ Version Control* (repo `sistema-gyc`, clon en `~/repositories/sistema-mercadolibre-woocommerce`, remoto GitHub por SSH con llave del servidor sin passphrase)
- **Terminal:** cPanel → Terminal (no hay SSH externo). Composer no está instalado: se usa `php -d memory_limit=-1 ~/composer.phar ...`
- **DB:** MySQL, administrar vía phpMyAdmin

### Deploy (cada actualización)

1. Local: `npm run build`, commit y `git push origin main` (`public/build` **está versionado**: el servidor no tiene Node).
2. cPanel → Git Version Control → Administrar → *Pull or Deploy*: **Update from Remote**, verificar que *Last commit* sea el último, luego **Deploy HEAD Commit**. Si el clon no se actualiza: `cd ~/repositories/sistema-mercadolibre-woocommerce && git pull origin main`.
3. `.cpanel.yml` copia el repo al sitio con `rsync -rlt` (sin permisos), excluyendo `.env`, `storage/`, `vendor/`; crea las carpetas de `storage/`, hace `chmod 755` a la raíz y borra `bootstrap/cache/*.php`.
4. Si hay migraciones nuevas: `php artisan migrate --force` en la Terminal (o `documentacion/deploy-sql/migraciones-idempotente.sql` en phpMyAdmin, seguro de re-ejecutar).
5. `php artisan config:clear && php artisan route:clear`.

### Cosas que ya fallaron (no repetir)

- **403 en todo el sitio:** la raíz del sitio quedó en permisos 700 (con `rsync -a` se copiaban los permisos del clon). Arreglo: `chmod 755 /home2/carl1309/sistema.gycconfecciones.cl`. Nunca desplegar si el clon está desactualizado: usaría un `.cpanel.yml` viejo.
- **`vendor/`, `.env` y `storage/` no están en git.** Si se vacía la carpeta del sitio hay que reponerlos: `composer install --no-dev --optimize-autoloader`, el `.env`, y `mkdir` de `storage/...` + `php artisan storage:link`.
- **Llave SSH de GitHub:** debe estar **sin passphrase** (si no, git falla con `Permission denied (publickey)`) y registrada como *Deploy key* del repo (solo lectura), no en la cuenta personal.
- **API de Falabella:** Cloudflare bloquea la IP de HostGator (403 con HTML). Requiere que Falabella la agregue a su lista blanca; en local funciona.
- **Registro (`/register`):** exige `REGISTRATION_CODE` del `.env`; si está vacío, el registro responde 404.
- No importar la BD local a producción (datos distintos); solo estructura.

## Convenciones de Código

- **PHP:** PSR-4, sin tipos en propiedades de modelo (se usan `$fillable` y `$casts`)
- **React:** Componentes funcionales, sin TypeScript
- **Estilos:** Tailwind CSS puro, sin CSS custom salvo excepciones
- **Formato de moneda:** `Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP' })` en el frontend; `round()` en el backend (sin decimales para CLP)
- **Sin comentarios innecesarios:** solo se comentan invariantes no obvias o workarounds de la API de ML
- **Costo de variantes:** se ingresa manualmente en `/inventario`, nunca se sobreescribe en el sync
