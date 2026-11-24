# Plan de Trabajo — Publicador IA multicanal (Sitio web · Mercado Libre · Falabella · Paris)

> **Estado:** plan (nada implementado).
> **Objetivo:** un chat dentro del dashboard donde se adjuntan fotos y se describe un producto; Claude propone una publicación optimizada (SEO, categoría, atributos) para cada canal, el usuario ve una **vista previa por canal**, la aprueba y el sistema publica por API. El mismo catálogo maestro alimenta el **sitio web nuevo** (vía API de lectura) y, en una fase posterior, el **stock centralizado**.
> **Cómo ejecutar este plan:** una fase por sesión. Planificación/diseño con Opus; ejecución con Sonnet salvo donde se indique "Opus". Al terminar cada fase: tests verdes, commit, y marcar la casilla de la fase.

---

## 0. Decisiones ya tomadas (no re-discutir)

1. **Claude se integra por la API de Anthropic desde Laravel** (SDK oficial PHP), con *tool use*. No se crea un MCP ni un skill: la "especialización" es el prompt de sistema + herramientas propias. Un MCP queda como extra futuro.
2. **Claude nunca publica solo.** Flujo obligatorio: `borrador → vista previa → aprobación explícita (botón) → publicación`. La publicación la dispara un endpoint que valida en servidor que el borrador está `approved` y que el payload no cambió desde la aprobación (hash).
3. **La clave de Anthropic vive solo en `.env`** del servidor. Todas las llamadas salen del backend; el navegador nunca la ve.
4. **Fuente de verdad del catálogo = este sistema** (`products` / `product_variants`). WooCommerce actual se trata como un canal más hasta que el sitio nuevo lo reemplace.
5. **Alcance actual (decisión del usuario): solo Sitio web, Mercado Libre y Falabella.** Orden: Mercado Libre → Sitio web (API propia) → Falabella. **Paris queda fuera por ahora** (sin documentación de publicación, ver §3): no se construye `ParisPublisher`, ni pestaña de vista previa, ni campo `paris` en el borrador; la interfaz `ChannelPublisher` queda lista para sumarlo después sin rehacer nada. Las menciones a Paris en el resto del documento son referencia futura, no trabajo actual.
6. **Modelo:** configurable por `.env` (`ANTHROPIC_MODEL`), por defecto `claude-opus-5-5` para el chat de publicación. Se puede bajar a Sonnet 5.5 si la calidad medida lo permite. Thinking adaptativo; esfuerzo configurable (`ANTHROPIC_EFFORT`, por defecto `high`).
7. **Ejecución asíncrona:** HostGator (hosting compartido) corta requests largos. Cada turno del chat corre en un **job de cola** (`QUEUE_CONNECTION=database` ya existe) y el frontend consulta (polling) el avance. Worker por cron: `queue:work --stop-when-empty --max-time=55` cada minuto vía `schedule:run`.
8. Convenciones del repo: PHP PSR-4 sin tipos en propiedades de modelo, React funcional sin TypeScript, Tailwind puro, CLP sin decimales, sin comentarios innecesarios.

---

## 1. Qué existe hoy (verificado en el repo)

- `Product` (`fillable`: sku, name, description, image_path, price, stock, source, source_id) y `ProductVariant` (size, sort_order, sku, sale_price, wholesale_price, cost_price). **No hay stock por variante**, ni color, ni marca, ni múltiples imágenes.
- Servicios cliente ya existentes: `MercadoLibreService` (OAuth + auto-refresh, solo lectura de órdenes/envíos/reclamos), `FalabellaService` (firma HMAC, `getOrders/getOrderItems/getProducts/getDocument`), `ParisService` (solo `getOrders` y `downloadLabel`), `WooCommerceService`. **Ninguno publica productos todavía.**
- Cola configurada en `database` (tabla `jobs` ya migrada). Sin tests de dominio (solo los de Breeze).
- Layout con menú lateral en `AuthenticatedLayout.jsx`; componentes UI en `resources/js/Components/ui` (badge, button, card).
- El POS usa `products.source = 'presencial'` y `product_variants.sale_price`; **no romper ese módulo**.

---

## 2. Arquitectura objetivo

```
Chat (React) ──POST mensaje──▶ PublisherChatController
                                   │ crea PublisherMessage, despacha job
                                   ▼
                          RunPublisherTurn (job)
                                   │
                          PublisherAgent (servicio)
                  ┌────────────────┼──────────────────┐
                  ▼                ▼                  ▼
          Claude Messages API   Herramientas      ListingDraft (BD)
          (visión + tools)      (PHP, ver §2.2)   JSON estructurado por canal
                                   │
                    ChannelPublisher (interfaz) ── MercadoLibre / Site / Falabella / Paris
                                   │
                           channel_listings (estado por canal)
```

### 2.1 Modelo de datos (migraciones nuevas, todas aditivas)

| Tabla | Campos clave |
|---|---|
| `products` (alter) | `brand`, `material`, `gender`, `age_group`, `status` (`draft/active/archived`), `seo_title`, `seo_description`, `slug` (único), `attributes` (json) |
| `product_variants` (alter) | `color` nullable, `stock` int default 0, `ean` nullable. **Unique pasa a `(product_id, size, color)`** (cuidado: hoy es `(product_id, size)`; migrar sin romper POS) |
| `product_images` | `product_id`, `path`, `sort_order`, `alt_text`, `width`, `height` |
| `publisher_conversations` | `user_id`, `title`, `product_id` nullable, `status` |
| `publisher_messages` | `conversation_id`, `role` (`user/assistant/tool`), `content` (json: bloques tal cual la API), `images` (json), `status` (`pending/running/done/error`), `tokens_in`, `tokens_out`, `cost_usd`, `error` |
| `listing_drafts` | `conversation_id`, `product_id` nullable, `version`, `payload` (json por canal), `status` (`draft/approved/publishing/published/failed`), `approved_by`, `approved_at`, `payload_hash` |
| `channel_listings` | `product_id`, `variant_id` nullable, `platform`, `external_id`, `external_url`, `status` (`pending/validating/live/paused/error`), `last_payload` (json), `last_error` (text), `published_at` |
| `channel_catalog_cache` | `platform`, `kind` (`category/attributes/brands`), `key`, `data` (json), `fetched_at` — caché de árbol de categorías y atributos (evita llamadas repetidas y rate limits) |
| `stock_movements` (Fase 9) | `variant_id`, `delta`, `reason` (`sale/adjust/sync`), `ref` |

### 2.2 Herramientas que Claude puede llamar (PHP, una clase por herramienta en `app/Services/Publisher/Tools`)

| Herramienta | Qué hace | Canal |
|---|---|---|
| `suggest_category(channel, query)` | ML: `domain_discovery/search`; Falabella/Paris: búsqueda sobre `channel_catalog_cache` | todos |
| `get_required_attributes(channel, category_id)` | Atributos obligatorios/recomendados con valores permitidos | todos |
| `find_similar_products(query)` | Busca en el catálogo propio para evitar duplicados y reutilizar marca/atributos | interno |
| `check_title(channel, title)` | Valida largo/palabras prohibidas/caracteres según reglas del canal | todos |
| `save_draft(payload)` | Guarda el borrador estructurado (schema validado). **Única vía de salida del agente**; no existe herramienta `publish` | interno |

Regla clave: **no hay herramienta de publicar**. La publicación solo ocurre por el botón del usuario.

### 2.3 Borrador estructurado (salida de Claude)

Se pide con *structured outputs* (`output_config.format` JSON schema) y se valida otra vez en PHP. Forma:

```json
{
  "product": {"name": "", "brand": "", "material": "", "gender": "", "age_group": "",
              "variants": [{"size": "", "color": "", "price": 0, "sku": ""}]},
  "channels": {
    "site":  {"title": "", "seo_title": "", "meta_description": "", "slug": "", "description_html": "", "bullets": [], "faq": [], "json_ld": {}},
    "mercadolibre": {"title": "", "category_id": "", "attributes": [], "description": "", "listing_type_id": "", "warnings": []},
    "falabella": {"name": "", "category_id": "", "brand": "", "attributes": {}, "description": "", "warnings": []},
    "paris": {"name": "", "category_id": "", "attributes": {}, "description": "", "warnings": []}
  },
  "open_questions": ["lo que Claude necesita saber del usuario antes de publicar"]
}
```

`open_questions` es importante: si faltan datos (material, medidas, precio, peso/medidas de paquete para Falabella), Claude **pregunta en el chat** en lugar de inventar.

### 2.4 Llamada a la API de Claude

- Mensajes con imágenes (base64 o URL pública): bloques `image` + `text`.
- Bucle de herramientas manual en el job (control total, sin depender de helpers beta): ejecutar `tool_use` → devolver **todos** los `tool_result` en un solo mensaje de usuario → repetir hasta `end_turn`. Tope de iteraciones (p. ej. 8) y de tokens por turno.
- **Modelos 5.5: `tool_choice` forzado (`any`/`tool`) devuelve 400.** Usar `auto` + `strict: true` en las herramientas, e instrucción explícita de llamar a `save_draft`.
- Revisar `stop_reason`: `refusal` (ofrecer reintento/mensaje claro), `max_tokens`, `pause_turn`.
- Prompt caching: system prompt + definición de herramientas estables al inicio; contenido variable después. Verificar `usage.cache_read_input_tokens`.
- Guardar en cada `publisher_messages` los bloques de contenido **tal cual** (incluidos bloques `thinking`) para poder reenviar el historial sin alterarlo.
- Registrar tokens y costo por mensaje; **tope diario de gasto** configurable (`PUBLISHER_DAILY_BUDGET_USD`) que bloquea nuevos turnos al superarse.
- Usar el nombre de modelo exacto de `.env`; opcionalmente activar el parámetro `fallbacks` del lado servidor si se desea resiliencia ante rechazos de seguridad.

---

## 3. Qué se sabe y qué NO se sabe de cada API (importante)

| Canal | Estado | Detalle |
|---|---|---|
| **Falabella** | Verificado en docs oficiales (developers.falabella.com) | `ProductCreate` (POST, XML, asíncrono con `RequestId`), `ProductUpdate` (precio vía `BusinessUnits`), `UpdateStock` (acción aparte, lotes ≤500), `Image` (solo **URLs**, 500×500 a 2000×2000, máx 8, reemplaza todas), `GetCategoryTree` (solo se publica en hojas), `GetBrands`, `GetCategoryAttributes` (define obligatorios y si admite variaciones). Obligatorios: `SellerSku, Name, PrimaryCategory, Description (6–25.000), Brand, BusinessUnits{OperatorCode, Price, Stock, Status}, ProductData{ConditionType, Package Height/Width/Length/Weight}`. Límite: tras 50 llamadas, ≥2 min entre llamadas a las 5 APIs asíncronas y ≤770/día (429 si no). Estados de feed: `Queued/Processing/Finished/Error/Canceled`. **Sin leer aún:** `GetCategoryAttributes`, `FeedStatus`, `FeedList`, página de firma (ya implementada en `FalabellaService`). Valores como `ConditionType` (`New` vs `Nuevo`) se confirman con la API en Fase 0. |
| **Mercado Libre** | **No verificado con docs en esta sesión** (el portal respondió 403 a la herramienta de lectura). Lo que sigue es conocimiento previo y debe confirmarse en Fase 0 | `POST /items` (title ≤60, `category_id`, `price`, `currency_id=CLP`, `available_quantity`, `buying_mode`, `listing_type_id`, `condition`, `pictures[].source`, `attributes[]`, `variations[]` con `attribute_combinations` para talla/color), `GET /sites/MLC/domain_discovery/search?q=`, `GET /categories/{id}/attributes`, `POST /items/{id}/description`, `PUT /items/{id}` (stock/precio), `POST /items/validate` (validar sin publicar). **Riesgos a confirmar:** (a) si MLC usa el modelo *user products* / `family_name` en vez de `title` libre; (b) guía de tallas obligatoria en ropa; (c) permisos de la app (scope de escritura de publicaciones; hoy solo se usa lectura). |
| **Paris** | **Sin documentación de publicación encontrada** | `developers.ecomm.cencosud.com` es una SPA que no se pudo leer sin JavaScript; los endpoints `/docs`, `/api-docs`, `/swagger` del host de la API devuelven 404. Solo se conoce `GET /v1/orders` (ver `plan-integracion-paris.md`). **Acción del usuario:** abrir el portal con navegador, navegar la documentación y compartir URLs/OpenAPI o pedirla al contacto de integraciones de Paris. Hasta entonces Paris queda en modo "borrador y exportación" (el chat genera el contenido, se copia manualmente). |
| **Sitio web nuevo** | Diseño propio | API de lectura (§ Fase 6). |

---

## 4. Fases

Formato: **Objetivo · Entregables · Criterios de aceptación · Notas**. `[ ]` se marca al terminar.

### [ ] Fase 0 — Verificación y bases (1 sesión, **Opus** para el diseño de pruebas)
**Objetivo:** eliminar las incógnitas antes de construir.
**Entregables:**
- Comando `php artisan publisher:probe {ml|falabella}` (solo lectura / validación, sin publicar) que guarda respuestas crudas en `storage/app/probes/` (patrón igual a `simpleapi:probe`).
- ML: confirmar permisos de escritura de la app (si falta scope, regenerar token vía `MercadoLibreAuthController`), probar `domain_discovery`, `categories/{id}/attributes` y `POST /items/validate` con un payload real de body de bebé; documentar si MLC exige guía de tallas y si usa `family_name`.
- Falabella: probar `GetCategoryTree`, `GetBrands`, `GetCategoryAttributes` de la categoría de ropa de bebé, `FeedList`; confirmar valores exactos (`ConditionType`, `OperatorCode`).
- Registrar hallazgos en una sección nueva al final de este archivo ("Hallazgos Fase 0") y ajustar las fases siguientes si algo contradice lo supuesto.
- Pedir al usuario la documentación de Paris (§3).
**Aceptación:** documento de hallazgos con payloads de ejemplo válidos para ML y Falabella; lista cerrada de campos obligatorios por canal para ropa de bebé.
**Notas:** ninguna llamada de escritura real en esta fase salvo `validate`.

### [x] Fase 1 — Catálogo maestro (hecha 23-nov-2026) (1–2 sesiones, Sonnet)
**Objetivo:** modelo de datos único para todos los canales, sin romper el POS.
**Entregables:**
- Migraciones del §2.1 (alter de `products`, `product_variants`; nuevas `product_images`, `channel_listings`, `channel_catalog_cache`). Migración de la unique key `(product_id, size)` → `(product_id, size, color)` probada contra datos existentes del POS (color null permitido; recordar que en MySQL NULL no choca en unique).
- Modelos `ProductImage`, `ChannelListing`, relaciones en `Product`/`ProductVariant`.
- Pantalla `Catalogo/Index.jsx` + `CatalogController` (listar/editar producto maestro, subir varias fotos con orden y alt, editar variantes con stock, precio, SKU). Reutiliza estilos de `Pos/Index.jsx`.
- Servicio `ImageService`: valida formato/dimensiones, guarda en `storage/app/public/catalog/`, genera variantes de tamaño (el mínimo de Falabella es 500×500, máximo 2000×2000).
- Ruta y entrada de menú "Catálogo".
- Tests: modelos, validación de imágenes, que `PosController` sigue funcionando.
**Aceptación:** crear producto con 3 fotos y 2 tallas con stock; POS sin regresiones; `php artisan migrate` idempotente.
**Notas:** actualizar `documentacion/deploy-sql/migraciones-idempotente.sql` para producción.

### [x] Fase 2 — Capa de canales (hecha 23-nov-2026) (1–2 sesiones, Sonnet; revisión de diseño **Opus**)
**Objetivo:** una interfaz común y adaptadores, empezando por ML.
**Entregables:**
- Interfaz `App\Services\Channels\ChannelPublisher`: `categories()`, `attributes($categoryId)`, `validate(array $payload)`, `publish(array $payload)`, `updateStock($listing, $qty)`, `updatePrice($listing, $price)`, `status($listing)`.
- `MercadoLibrePublisher`: extiende `MercadoLibreService` con `createItem`, `validateItem`, `setDescription`, `updateItem`, `domainDiscovery`, `categoryAttributes` (todas con el auto-refresh existente). Subida de fotos por URL pública (requiere `storage:link` y dominio accesible).
- `CatalogCache`: lectura/escritura de `channel_catalog_cache` con TTL (categorías 7 días, atributos 24 h).
- Stubs de `FalabellaPublisher`, `ParisPublisher`, `SitePublisher` lanzando `NotImplementedException` (se implementan en sus fases).
- Tests con `Http::fake()` para cada método de ML (incluidos 401→refresh y errores de validación de ML mapeados a mensajes legibles en español).
**Aceptación:** `validate()` de ML acepta el payload de ejemplo de Fase 0 y rechaza uno inválido con errores por campo.

### [x] Fase 3 — Motor de IA (construida 24-nov-2026; falta la prueba con Claude real, ver nota) (2 sesiones, **Opus** para prompt/schema/herramientas; Sonnet para el resto)
**Objetivo:** el agente que entiende fotos + texto y devuelve un borrador validado.
**Entregables:**
- Dependencia: SDK oficial PHP de Anthropic (verificar el nombre de paquete e imports en la documentación del SDK antes de instalar; en el servidor se instala con `php -d memory_limit=-1 ~/composer.phar ...`). Config en `config/services.php` (`anthropic.key`, `model`, `effort`, `daily_budget_usd`).
- `PublisherAgent` con el bucle de herramientas del §2.4, límite de iteraciones y de tokens, captura de `usage`, manejo de `refusal`/`max_tokens`/errores tipados (rate limit → reintento con backoff en el job).
- Las 5 herramientas del §2.2 con JSON schema estricto y tests unitarios individuales.
- `PublisherPrompt` (archivo único versionado): rol, reglas de SEO por canal (título con palabra clave principal al inicio, atributos completos, sin keyword stuffing, sin inventar medidas/materiales/certificaciones — **preguntar**), tono en español de Chile, formato del borrador, política de `open_questions`.
- Schema del borrador (§2.3) + validador PHP; si falla validación se le devuelve el error al modelo una vez para corregir.
- Job `RunPublisherTurn` + modelo `PublisherMessage` (estados) + `BudgetGuard` (tope diario).
- Comando `publisher:try "texto" --image=ruta.jpg` para probar sin UI, imprimiendo el borrador y el costo.
- **Evaluación mínima:** 10 casos de producto reales (fotos + texto) en `tests/Fixtures/publisher/` y un script que mide: ¿JSON válido?, ¿categoría correcta (revisión manual)?, ¿título ≤ límite?, ¿hizo preguntas cuando faltaban datos?. Repetir al cambiar modelo/prompt.
**Aceptación:** con 10 casos, ≥9 borradores válidos al primer o segundo intento; costo promedio por borrador registrado y razonable; ningún texto inventa datos no presentes en la entrada.

### [x] Fase 4 — Chat y vistas previas (construida 25-nov-2026; falta revisión visual en navegador) (2 sesiones, Sonnet)
**Objetivo:** la experiencia de usuario.
**Entregables:**
- Rutas: `GET /publicador` (chat), `POST /publicador/conversations`, `POST /publicador/conversations/{c}/messages` (multipart con imágenes), `GET /publicador/conversations/{c}/messages` (polling), `PATCH /publicador/drafts/{d}` (edición manual de campos), `POST /publicador/drafts/{d}/approve`, `POST /publicador/drafts/{d}/publish`.
- `Publicador/Index.jsx`: lista de conversaciones, hilo, adjuntar/arrastrar fotos con miniaturas, estado "pensando…" con polling, indicador de costo del turno.
- Panel de vista previa con pestañas **Sitio / Mercado Libre / Falabella / Paris**: componentes React que imitan cada plataforma (tarjeta de producto con galería, título, precio, atributos, descripción; ML con ficha técnica; sitio con snippet de Google SERP: título/URL/meta, con contadores de caracteres y semáforo SEO). Campos editables en línea además de pedir cambios por chat ("hazlo más corto en ML").
- Indicadores de validación por canal (faltantes, warnings, límites) usando `ChannelPublisher::validate()` en vivo.
- Botón **Aprobar** (bloquea edición, guarda `payload_hash`) y **Publicar en…** por canal, con confirmación que lista exactamente lo que se enviará.
- Entrada de menú "Publicador IA".
**Aceptación:** flujo completo hasta "aprobado" con un producto real y fotos, sin publicar; el borrador editado a mano invalida la aprobación previa.

### [x] Fase 5 — Publicación real en Mercado Libre (construida 26-nov-2026; falta la primera publicación real de prueba) (1 sesión, Sonnet; **revisión Opus** antes de producción)
**Objetivo:** primer canal de punta a punta.
**Entregables:**
- Job `PublishToChannel` (cola) que: re-valida con `POST /items/validate`, publica, sube descripción, guarda `channel_listings` (`external_id`, `external_url`), maneja errores por campo y deja el estado `failed` con mensaje legible; **idempotente** (no duplica si ya existe `external_id`).
- Variaciones por talla/color mapeadas desde `product_variants`; stock inicial = `product_variants.stock`.
- Vista de estado por canal en el chat y en `Catalogo` (live/paused/error, link a la publicación).
- Prueba controlada: publicar 1 producto real de bajo riesgo, verificar en ML, pausarlo/cerrarlo.
**Aceptación:** publicación visible en ML con fotos, atributos, variaciones y stock correctos; reintento tras error no duplica; todos los errores de ML se muestran en español.

### [x] Fase 6 — API pública para el sitio nuevo (construida 27-nov-2026) (1–2 sesiones, Sonnet)
**Objetivo:** que el sitio nuevo se alimente del sistema.
**Entregables:**
- API de **solo lectura** versionada: `GET /api/v1/products`, `/products/{slug}`, `/categories`, filtros y paginación; token de acceso (Sanctum o API key propia), CORS restringido al dominio del sitio, caché HTTP (ETag) y respuesta con SEO listo (`seo_title`, `meta_description`, `slug`, `json_ld`, imágenes con alt).
- Solo expone productos `active` con stock > 0 (configurable) y **nunca** costos ni datos internos.
- `SitePublisher`: "publicar en sitio" = marcar `active` + canonical/slug + (opcional) invalidar caché del sitio por webhook.
- Documento `documentacion/api-sitio.md` con el contrato.
- (El front del sitio es un proyecto aparte; este plan solo deja la API lista. Para SEO el sitio debe renderizar en servidor — Blade+Livewire o Inertia SSR —, decisión a tomar al iniciar ese proyecto.)
**Aceptación:** `curl` con token devuelve catálogo paginado sin campos internos; sin token → 401.

### [~] Fase 7 — Falabella (base construida 27-nov-2026; conexión al chat/Publicar BLOQUEADA, ver notas) (2 sesiones, Sonnet; diseño del XML **Opus**)
**Entregables:**
- `FalabellaPublisher`: `ProductCreate` (XML con CDATA en descripción, `BusinessUnits`, `ProductData` incluyendo medidas/peso del paquete — campos nuevos en el catálogo o preguntados por el agente), `Image` (URLs públicas, 500–2000 px, ≤8, la principal primero), `ProductUpdate` (precio), `UpdateStock` (lotes ≤500), `GetBrands`/`GetCategoryTree`/`GetCategoryAttributes` con `CatalogCache`.
- Seguimiento de feeds: `RequestId` → `FeedStatus` por job programado hasta `Finished/Error`; los errores del feed se bajan al `last_error` de `channel_listings`.
- **Limitador** de llamadas (≥2 min entre llamadas asíncronas pasadas las primeras 50; ≤770/día) con cola dedicada y reintentos.
- Variaciones solo si `GetCategoryAttributes` lo permite (`ParentSku` compartido).
- **Bloqueo conocido:** Cloudflare puede bloquear la IP de HostGator (ver `CLAUDE.md`); si ocurre, las pruebas se hacen en local y la publicación en producción depende de la lista blanca de Falabella.
**Aceptación:** un producto creado en Falabella con imágenes y stock, feed en `Finished`.

### [ ] Fase 8 — Paris (depende de la documentación; Sonnet)
- **Pre-requisito:** documentación de la API de publicación de Paris (ver §3). Sin ella, esta fase no empieza.
- Entregables esperados: `ParisPublisher` con categorías/atributos, creación, imágenes, stock/precio y consulta de estado; misma interfaz `ChannelPublisher`.
- Mientras tanto: el borrador de Paris se genera en el chat y se puede copiar/exportar.

### [x] Fase 9 — Stock centralizado (construida 28-nov-2026; falta revisión visual y puesta en marcha con datos reales) (2–3 sesiones, **Opus** para el diseño de concurrencia, Sonnet para la implementación)
**Objetivo:** el sistema controla el inventario de todas las plataformas.
**Entregables:**
- `StockService` con `adjust(variant, delta, reason, ref)` transaccional (bloqueo de fila) y `stock_movements`.
- Descuento automático en: checkout del POS, sync de órdenes de ML/Falabella/Paris/WooCommerce (una sola vez por orden: idempotencia por `order_id`), cancelaciones/devoluciones (reponer según política).
- Empuje de stock a cada canal tras cada movimiento (job con *debounce* por variante), respetando límites de cada API (Falabella 2 min/lote, ver Fase 7).
- Pantalla de ajuste manual de stock y conciliación (stock del sistema vs. stock reportado por cada canal, con diferencias resaltadas).
- Alertas de stock bajo por variante (reemplaza `products.stock` en el Dashboard).
**Aceptación:** una venta en cualquier canal baja el stock y se refleja en los demás canales en minutos; dos ventas simultáneas de la última unidad no generan stock negativo.

---

## 5. Seguridad, costos y operación

- **Aprobación humana obligatoria** y hash del payload (Fase 4–5). Registro de auditoría: quién aprobó/publicó qué y cuándo.
- **Rate limiting** de rutas del chat (`throttle`), tamaño máximo y tipo de imágenes, límite de imágenes por mensaje.
- **Tope de gasto diario** y por conversación; logs de uso (`tokens_in/out`, cache hits) visibles en el panel.
- **Datos:** no enviar a Claude costos, márgenes ni datos de clientes; el agente solo ve datos de producto.
- **Secretos:** `ANTHROPIC_API_KEY` solo en `.env` (nunca en git); `.env.example` actualizado con las nuevas variables.
- **Producción (HostGator):** worker de cola por cron, `storage:link`, verificar que `public/storage` sirva imágenes por HTTPS (ML/Falabella las descargan desde ahí), `php artisan config:clear && route:clear` tras cada deploy, migraciones por SQL idempotente si no hay terminal.
- **Observabilidad:** canal de log `publisher` con request/response (sin imágenes en base64) de cada turno y de cada llamada a canales.

## 6. Variables de entorno nuevas

```env
ANTHROPIC_API_KEY=
ANTHROPIC_MODEL=claude-opus-5-5
ANTHROPIC_EFFORT=high
PUBLISHER_DAILY_BUDGET_USD=5
PUBLISHER_MAX_TOOL_ITERATIONS=8
CATALOG_IMAGE_DISK=public
SITE_API_TOKEN=
SITE_ALLOWED_ORIGIN=https://tu-sitio.cl
```

## 7. Preguntas abiertas (resolver antes o durante la Fase 0)

1. ¿Documentación/acceso de Paris para publicar productos? (bloquea Fase 8)
2. ¿La app de Mercado Libre tiene permiso de **escritura** de publicaciones? (si no, regenerar autorización)
3. ¿Tipo de publicación por defecto en ML (clásica/premium) y política de precio por canal (mismo precio o con recargo por comisión)?
4. ¿Medidas y peso de paquete por producto? Falabella los exige; ¿se piden siempre en el chat o hay valores por defecto por tipo de producto?
5. ¿Dominio y hosting del sitio nuevo (afecta CORS, SSR y URLs públicas de imágenes)?
6. ¿Qué hacer con el catálogo ya publicado hoy en ML/Falabella/Paris/WooCommerce? (importarlo al catálogo maestro y enlazarlo por SKU: sub-fase de la Fase 9)
7. Presupuesto mensual aceptable para IA (define modelo y esfuerzo por defecto).

## 8. Orden recomendado de sesiones

`Fase 0 (Opus) → Fase 1 → Fase 2 → Fase 3 (Opus) → Fase 4 → Fase 5 → Fase 6 → Fase 7 → Fase 9`. La Fase 8 (Paris) queda en pausa hasta que haya documentación y se decida retomarla.
Cada fase termina con commit propio y, antes de producción (5, 7, 9), revisión con `/code-review`.

---

## 9. Hallazgos Fase 0 (23-nov-2026)

Ejecutado con `php artisan publisher:probe` (solo lectura). Respuestas crudas en `storage/app/private/probes/` (no versionadas).

**Falabella (probado en vivo desde local, sin bloqueo de Cloudflare):**
- Firma, `GetCategoryTree`, `GetBrands`, `GetCategoryAttributes` y `FeedList` funcionan con las credenciales actuales. `FeedList` vuelve vacío (la cuenta nunca ha creado productos por API).
- `GetCategoryTree` devuelve 2.645 categorías hoja en 20 raíces. **No existe ninguna raíz de Moda/Vestuario**: bajo "Bebés" solo hay alimentación, higiene, juguetes, lactancia, muebles, salud, seguridad y transporte. No hay categoría para body, polera, pantalón ni ajuar.
- Conclusión: **con el árbol actual no se puede publicar ropa de bebé en Falabella por API.** Posibles causas: la cuenta no tiene habilitada la categoría de Moda (suele requerir activación con Falabella) o el árbol llega filtrado por unidad de negocio. **Acción del usuario:** preguntar a soporte de Seller Center si la cuenta tiene Moda habilitada y por qué `GetCategoryTree` no la lista; revisar en Seller Center dónde se publica hoy la ropa.
- `GetCategoryAttributes` devuelve por atributo: `Label, Name, FeedName, isMandatory, IsGlobalAttribute, GroupName, InputType, AttributeType, Options, MaxLength` (base para la herramienta `get_required_attributes`).

**Mercado Libre:** pendiente. El token del `.env` está vencido (401 en `/users/me`). El probe no refresca a propósito (el refresh token es de un solo uso y renovarlo desde otro entorno podría invalidar el de producción). Falta decidir cómo renovarlo.

**Mercado Libre (probado en vivo, token renovado el 23-nov):**
- Cuenta `GCCONFECCIONES` (id 3740919495), sitio MLC. El token de escritura funciona: `POST /items/validate` responde con errores de validación (400), no con 403.
- `domain_discovery` acierta: "body bebe algodon" → **MLC10209 "Bodys y Enteritos"** (Bebés > Vestuario para Bebés). Las otras sugerencias (Pijamas MLC31419, Body MLC440352) sirven de alternativas.
- Reglas de MLC10209: título ≤60 caracteres, precio mínimo $1.100, hasta 12 fotos, descripción ≤50.000, modos `buy_it_now`, condición `new`, `listing_allowed: true`, `immediate_payment: required`.
- **Cambio de diseño crítico — MLC usa el modelo de *user products*:** el cuerpo exige `family_name` (reemplaza a `title`) y **`variations` es inválido** junto con `family_name` (errores 369 y 374). Por lo tanto **cada combinación talla+color se publica como un ítem separado** (con `COLOR` y `SIZE` como atributos normales), agrupados por el mismo `family_name`. Esto afecta a la Fase 2 (`MercadoLibrePublisher`), a la Fase 5 y al esquema del borrador: el borrador de ML tiene `family_name` + lista de ítems (uno por variante), no una sola publicación con variaciones. El stock y el precio también se actualizan por ítem.
- Atributos obligatorios: `BRAND`, `MODEL`, `COLOR`, `SIZE`, `GENDER` (valor fijo por la categoría: "Bebés", el valor "Sin género" se descarta) y `GTIN` o, si no hay código de barras, `EMPTY_GTIN_REASON` (con el **id** de un valor de la lista, no texto libre: el texto "El producto no tiene código" se rechazó). Opcionales útiles para calidad/SEO: `BABY_BODYSUIT_MATERIAL`, `SLEEVE_TYPE`, `LEG_TYPE`, `BABY_BODYSUITS_NUMBER_BY_PACK`, `CHARACTER`, `FABRIC_DESIGN`, `COMPOSITION`.
- Pendiente de confirmar: guía de tallas (no apareció como atributo obligatorio en esta categoría), y la validación con fotos reales (se usó una URL falsa y no hubo error de imagen en `validate`; se comprobará al publicar la primera vez).
- Consecuencia para las herramientas del agente: `get_required_attributes` debe devolver los **ids de valores** permitidos (listas) y marcar los atributos fijos, para que Claude no invente valores.

**Fase 1 — notas de implementación:** los productos maestros usan `products.source='catalogo'`; la unicidad de variantes pasó a `(product_id, size, color)` con `color=''` por defecto (migración probada en MySQL con datos previos, rollback incluido; el rollback falla si ya existen dos variantes con la misma talla y distinto color, por diseño). SQL idempotente para producción añadido y verificado dos veces sobre una base vacía. `channel_catalog_cache` existe como tabla; su modelo se crea en la Fase 2.

**Fase 2 — notas de implementación y verificación en vivo (23-nov-2026):**
- Contrato `App\Services\Channels\ChannelPublisher` (+ `ChannelResult`, `ChannelManager`, `CatalogCache`). Difiere del plan en dos nombres: `categories()` pasó a `suggestCategories($query)` + `categoryRules($id)` (el árbol de ML es enorme y se consulta por texto), y los métodos de escritura devuelven `ChannelResult` con errores/avisos ya en español. Paris queda fuera de `ChannelManager::CHANNELS`.
- `MercadoLibrePublisher` + 5 métodos nuevos en `MercadoLibreService` (`domainDiscovery`, `getCategory`, `getCategoryAttributes`, `validateItem`, `createItem`, `setItemDescription`, `updateItem`). `MercadoLibreErrorTranslator` traduce los `cause[]` reales de ML. Falabella y sitio son stubs que lanzan `ChannelNotImplementedException`.
- **Comprobado contra la API real** (solo lectura + `/items/validate`, sin publicar): sugerencia de categoría, reglas, 75 atributos (16 editables; obligatorios BRAND, MODEL, COLOR, SIZE, GENDER) y un payload con `family_name`, `GENDER` por `value_id 371795` y `EMPTY_GTIN_REASON` por `value_id 17055160` **ya no da errores de atributos**. El único error fue la foto de prueba inexistente: **`validate` sí verifica que la foto exista en ML**, así que se debe validar con URLs reales y públicas (requisito de `storage:link` + dominio accesible).
- Aviso real de la cuenta: «User has not mode me1» (el vendedor no tiene activado Mercado Envíos 1 para estas publicaciones). Revisar la configuración de envíos de la cuenta antes de publicar en serio.
- Sin verificar en vivo (se usan por conocimiento previo de la API): `POST /items` real, `POST /items/{id}/description` (`plain_text`), `PUT /items/{id}` para stock/precio. Se verifican en la primera publicación de prueba (Fase 5).
- Los tests no pueden simular un 401: el cliente reaccionaría renovando el token y escribiéndolo en el `.env` real.

**Fase 3 — notas de implementación (24-nov-2026):**
- Piezas: `PublisherAgent`, `PublisherPrompt`, `DraftSchema`, `DraftValidator`, 5 herramientas (`Tools/`), `BudgetGuard`, `Cost`, `ApiErrorMapper`, job `RunPublisherTurn`, comando `publisher:try`, tablas `publisher_conversations`, `publisher_messages`, `listing_drafts`. Configuración en `config/publisher.php`.
- **Decisiones y hallazgos:** el SDK serializa los bloques de respuesta a su forma de cable (`json_encode`) y acepta reenviarlos tal cual: así el historial se guarda y se reenvía sin tocar los bloques `thinking` (en Opus 5.5 están atados a la conversación). `strict` en las herramientas queda **apagado por defecto** (`PUBLISHER_STRICT_TOOLS`) porque el `DraftValidator` ya valida todo en PHP y un esquema estricto muy anidado podría ser rechazado por la API; se puede activar tras probarlo. Opus 5.5 rechaza `tool_choice` forzado, `temperature` y `thinking` explícito: no se envían. Se usa caché de prompts (system + historial) y `effort` configurable.
- **Bug que encontraron los tests:** `PublisherConversation::messages()` ya viene ordenado ascendente, por lo que `latest('id')` devolvía el primer mensaje; el agente usa `reorder('id','desc')`. También: en ML `hidden` NO significa «no se puede enviar» (EMPTY_GTIN_REASON, SELLER_SKU son `hidden` y se envían); solo `read_only` es intocable.
- Tests: 40 nuevos (agente, herramientas, validador, job, comando) con un transporte HTTP falso para Claude (cero créditos). **Pendiente:** primera corrida real con `php artisan publisher:try` — requiere `ANTHROPIC_API_KEY` en el `.env` (no estaba configurada al construir esta fase). Con ella se medirá costo real por borrador, calidad de títulos/SEO y los 10 casos de evaluación del plan.

**Fase 4 — notas de implementación (25-nov-2026):**
- Rutas `publisher.*` (`/publicador`): `index`, `store`, `show` (JSON; sirve también de polling con `after` y `draft`), `destroy`, `send` (multipart, `throttle:30,1`), `drafts.update`, `drafts.approve`. **No hay ruta de publicar** (Fase 5). Modo de ejecución configurable (`PUBLISHER_RUN_MODE`), y el worker de cola se agregó al scheduler (`queue:work --stop-when-empty --max-time=55`).
- Diferencias con el plan: la validación en vivo por canal usa `DraftValidator::validateGrouped()` (reglas reales de ML en caché + SEO) en vez de `ChannelPublisher::validate()`, porque este último necesita el cuerpo final del ítem (se construye en la Fase 5). La pestaña Falabella aparece deshabilitada. El historial de versiones se guarda y se informa, pero la pantalla solo muestra la vigente.
- Edición: guardar crea la versión `manual` siguiente (o actualiza la misma si ya es manual y sigue en borrador); una versión de Claude o aprobada nunca se pisa. `listing_drafts.source` y `seen_by_ai` (migración `2026_11_25_120000`, con SQL idempotente) permiten avisar a Claude de las ediciones.
- Seguridad: el HTML del sitio lo escribe la IA → validación en PHP (sin script/style/iframe/on*) + re-saneo en el navegador con lista de etiquetas sin atributos (`sanitizeHtml`).
- Tests: 20 nuevos de backend (`PublisherControllerTest`). **Pendiente:** revisión visual en el navegador y una conversación real con Claude (requiere `ANTHROPIC_API_KEY`).

**Fase 5 — notas de implementación (26-nov-2026):**
- Piezas: `CatalogMaterializer`, `MlItemBuilder`, `MlPictureResolver`, `DraftPublisher`, job `PublishDraft`, endpoint `publisher.drafts.publish`, `listing_drafts.publish_state` (migración `2026_11_26`, con SQL idempotente) y, en la pantalla, botón *Publicar en Mercado Libre* con confirmación, estado y lista de publicaciones por variante con enlace.
- Seguridad de la publicación: solo borradores `approved` con hash intacto; se valida TODO antes de crear el primer ítem; una variante rechazada detiene todo; idempotente por variante; sin reintentos automáticos del job; un segundo clic mientras publica responde 409; editar después de aprobar crea otra versión que debe aprobarse otra vez.
- Decisiones: el producto queda en `draft` en el catálogo (el sitio solo mostrará `active`, Fase 6); stock obligatorio (≥1) por variante; fotos de la conversación → catálogo (mínimo 500 px, si no, bloquea con un mensaje claro y no deja nada creado); no se envía `shipping` (se respeta la configuración de la cuenta; ML ya avisó que la cuenta no tiene Mercado Envíos 1 activado).
- **Sin verificar contra Mercado Libre real** (se probó con respuestas simuladas): `POST /items` real con `family_name` y fotos por `id`, la subida `POST /pictures/items/upload` (forma de la respuesta), `POST /items/{id}/description`. Se confirman en la primera publicación real de prueba, que se hará solo con la autorización explícita del usuario (producto de bajo riesgo, precio y stock indicados por él) y se pausará/cerrará después.
- Tests: 19 nuevos (`PublishToMercadoLibreTest`) que cubren materialización, cuerpos de ítem, fotos (URL y subida), bloqueos, validación previa, fallo parcial con reintento, idempotencia, job y endpoint.

**Fase 6 — notas de implementación (27-nov-2026):**
- API `/api/v1` (`products`, `products/{slug}`, `facets`, `sitemap`) con clave `SITE_API_TOKEN`, ETag/304, CORS por `SITE_ALLOWED_ORIGIN`, throttle y respuestas JSON siempre; contrato en `documentacion/api-sitio.md`. `SiteCatalog` centraliza qué sale (y qué no); `HtmlSanitizer` limpia el HTML de la IA (11 vectores de ataque probados). `SitePublisher` + rama `site` en `DraftPublisher`: publicar en el sitio activa el producto y avisa por webhook opcional; republicar actualiza la ficha y conserva el slug.
- Diferencias con el plan: no hay `/categories` (el catálogo maestro aún no tiene categorías; se ofrece `/facets` y se avisa en el contrato); se usa clave propia en vez de Sanctum (el sitio la usa solo desde su servidor); el stock se expone solo como `in_stock`.
- El contenido propio de la ficha (HTML, bullets, FAQ, palabra clave) se guarda en `products.attributes.site` al materializar el borrador.
- Tests: 22 de la API, 15 del saneador, 11 de publicación en el sitio (incluye el recorrido borrador aprobado → producto activo → API).
- **Pendiente:** el front del sitio es un proyecto aparte (usar SSR/SSG y `documentacion/api-sitio.md`); definir `SITE_API_TOKEN`, `SITE_PUBLIC_URL` y, si se quiere, el webhook en el `.env` de producción.

**Fase 7 — notas de implementación y hallazgos (27-nov-2026):**
- **Construido y verificado:** `FalabellaService` (POST firmado con body XML, errores de API como excepción con su código, ID de feed desde `RequestId` o `Body.Feed`), `FalabellaRateLimiter`, `FalabellaXmlBuilder`, `FalabellaCatalog`, `FalabellaPublisher` (`validate` local, `publish`, `updateStock`, `updateStockBatch`, `updatePrice`, `status`), `FalabellaFeedTracker` + `falabella:poll-feeds` (cada 5 min) y tablas `channel_feeds`/`falabella_api_calls` (con SQL idempotente). 57 tests nuevos con respuestas reales (árbol, atributos de la categoría 2757, marcas).
- **Comprobado en vivo (solo lectura):** la firma del nuevo `request()`, 2.645 categorías hoja, 37 atributos de la 2757, 41.927 marcas, `FeedList` vacío y el error real `E012: Invalid Feed ID` (código 12).
- **Hallazgos reales:** (1) el árbol sigue **sin categorías de ropa ni moda** (repetido hoy): no se puede categorizar ni publicar un body hoy; la búsqueda «ropa bebe body» devuelve portabebés y columpios. (2) La marca **«GYC» no existe** en Falabella; existe «GENERICO» (hay que pedir a Falabella que cree la marca para usar la propia). (3) `ConditionType` = «Nuevo» (otras opciones: Open Box, Reacondicionado). (4) Algunas categorías exigen un atributo `Variation` (texto libre) y, según la documentación, eso significa que **no admiten multivariación**: cada talla/color es un producto. (5) Falabella exige alto, ancho, largo (cm) y peso (kg) del paquete en cada producto, y descarga las fotos por URL: **no se puede publicar desde local**, solo con la `APP_URL` pública.
- **Sin verificar contra Falabella real** (se escribió contra su documentación): el `Content-Type` del POST (la documentación solo muestra el XML crudo con `application/x-www-form-urlencoded`; configurable con `FALABELLA_POST_CONTENT_TYPE`), la forma JSON de `FeedStatus` (solo documentan XML), la lectura de «las primeras 50 llamadas» del límite (se aplica en ventana móvil de 24 h) y que el XML del body no entra en la firma. Se confirman con la primera carga de prueba, que la documentación recomienda hacer con un producto de test de bajo valor.
- **Pendiente (a propósito, no se hizo):** conectar Falabella al borrador/agente/pantalla/`DraftPublisher` (esquema del borrador con `falabella`, medidas del paquete, constructor de payload desde el catálogo, vista previa y botón). No tiene sentido hacerlo mientras no exista una categoría de ropa donde publicar y no se pueda probar. **Para desbloquear:** (a) pedir a soporte de Seller Center que habilite la categoría de Moda/Vestuario para la cuenta (o confirmar dónde se publica hoy la ropa); (b) pedir la creación de la marca «GYC»; (c) definir las medidas y el peso del paquete por producto; (d) tener el sitio con dominio público para las fotos.

**Fase 9 — notas de implementación (28-nov-2026):**
- **Piezas:** `StockService`, `StockLinker`, `StockOrderSync`, `StockPusher`, `StockReconciler`, comando `stock:push` (cada 5 min), tablas `stock_movements` y `stock_links`, columnas de estado en `channel_listings` (`synced_stock`, `stock_synced_at`, `stock_error`, `reported_stock`, `reported_at`), pantalla `/stock` y conteo de «bajo stock» del Dashboard. SQL idempotente verificado dos veces en MySQL; migraciones y sobreventa verificadas en MySQL real.
- **Decisión de diseño clave:** las ventas de los canales NO apuntan al catálogo maestro (los syncs crean productos «sincronizados» aparte), así que se agregó una tabla de enlaces. La clave de una venta es (canal, ID de publicación = `products.source_id`, talla, color); en el POS la «publicación» es la variante del POS. Las publicaciones creadas desde el sistema se enlazan solas; las antiguas se enlazan por SKU (solo si es único) o a mano. **Sin enlace, una venta no toca el stock** (se ve en la pestaña *Sin enlazar*).
- **Reglas que se eligieron a propósito:** idempotencia por orden (`order:{id}`: los syncs recrean las ventas con otros ids); solo cuentan pedidos posteriores al enlace (el stock que se ingresa en el catálogo ya refleja lo vendido antes: si no, se descontaría dos veces); cancelación/devolución/reembolso total devuelve lo realmente descontado (sin inventar stock tras una sobreventa); reembolso parcial no devuelve unidades; una falla de stock jamás corta el sync de órdenes ni un cobro del POS; el stock nunca queda negativo (la sobreventa se registra con cuánto faltó).
- **Cómo se empuja:** por comparación (`synced_stock` ≠ lo que se debe ofrecer), no por eventos: lo que falla o se pierde se reintenta solo. ML publicación por publicación; Falabella un feed por pasada (límite de la API); un feed de stock rechazado deja la publicación pendiente de nuevo. Colchón de seguridad opcional.
- **Límites conocidos (no resueltos):** (1) no se envía stock a las publicaciones **antiguas** de ML con variaciones (hay que migrarlas al modelo de un ítem por variante o escribir ese envío), ni a WooCommerce ni a Paris; (2) el sistema se entera de una venta cuando corre el sync de órdenes (cada 30 min, salvo que se usen notificaciones de ML) y de ahí al canal pasan hasta 5 min más: **la sobreventa en ese intervalo puede ocurrir**; (3) Falabella no informa stock por esta vía (GetStock pendiente) y su cola de feeds es asíncrona; (4) las ventas del POS solo descuentan si cada variante del POS está enlazada a una del catálogo maestro.
- **Puesta en marcha recomendada:** (a) cargar en Catálogo el stock real de cada variante (conteo físico, con *Contar* en `/stock`); (b) en la pestaña *Sin enlazar* enlazar cada producto vendido con su variante (primero «Enlazar automáticamente por SKU»); (c) recién entonces las ventas nuevas descontarán; (d) revisar `/stock` unos días con *Consultar el stock real en los canales* antes de confiar en el envío automático.
- Tests: 61 nuevos (`StockCoreTest`, `StockPushTest`, `StockHooksTest`, `StockControllerTest`).
