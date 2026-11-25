# API pública del catálogo (para el sitio web nuevo)

API **de solo lectura** que entrega al sitio los productos publicados desde el Publicador IA / Catálogo. Versión `v1`. Código: [`SiteCatalogController`](../app/Http/Controllers/Api/V1/SiteCatalogController.php) y [`SiteCatalog`](../app/Services/Site/SiteCatalog.php) (todo lo que sale pasa por ahí).

## Base y acceso

- **Base:** `https://sistema.gycconfecciones.cl/api/v1`
- **Autenticación:** una clave compartida, `SITE_API_TOKEN` del `.env` del sistema. Se envía en cada request:
  - `Authorization: Bearer <clave>` (recomendado), o
  - `X-Api-Key: <clave>`
- **La clave debe vivir solo en el servidor del sitio** (variable de entorno de Next.js/Laravel/…, llamadas desde el servidor). **Nunca** en JavaScript del navegador: cualquiera podría leerla. Para páginas con SEO esto además es lo correcto (renderizado en servidor).
- Sin `SITE_API_TOKEN` configurada la API responde `503` (queda cerrada, no abierta). Clave incorrecta: `401`.
- Límite: 120 solicitudes por minuto (`429` si se supera).
- Siempre responde JSON, también en errores (`{"message": "..."}`).
- **CORS:** solo para pruebas desde un navegador; se permite el/los origen(es) de `SITE_ALLOWED_ORIGIN` (separados por coma, sin comodín). Métodos `GET` y `OPTIONS`.

## Qué productos se ven

Solo los del catálogo maestro que estén **activos** (`status = active`), con slug y, por defecto, **con al menos una variante con stock** (`SITE_HIDE_OUT_OF_STOCK=true`). Un producto en borrador, archivado, sin stock, del POS o sincronizado de otras plataformas responde `404` en el detalle y no aparece en los listados.

Un producto pasa a estar visible al **publicarlo en el sitio** desde el Publicador IA (o al ponerlo `Activo` en Catálogo).

**Nunca se entregan:** costos, precio mayorista, stock exacto (solo `in_stock`), IDs de otras plataformas ni datos internos.

## Endpoints

### `GET /products`

Listado paginado de productos.

| Parámetro | Valores |
|---|---|
| `page` | entero ≥ 1 |
| `per_page` | 1–50 (por defecto 24) |
| `q` | texto; busca en nombre y marca |
| `gender` | `niña`, `niño`, `unisex` |
| `age_group` | `recien_nacido`, `bebe`, `ninos` |
| `category` | slug de categoría (ver `/facets`), p. ej. `bodys-manga-corta` |
| `size`, `color` | valor exacto (ver `/facets`); solo cuenta variantes con stock |
| `min_price`, `max_price` | CLP enteros; sobre variantes con stock |
| `sort` | `newest` (por defecto), `name`, `price_asc`, `price_desc` |

Un parámetro inválido responde `422`.

```json
{
  "data": [
    {
      "slug": "body-bebe-algodon-manga-larga",
      "name": "Body Algodón Manga Larga",
      "brand": "GYC",
      "gender": "unisex",
      "age_group": "bebe",
      "categories": [{ "slug": "bodys", "name": "BODYS" }],
      "price_from": 9990,
      "price_to": 11990,
      "in_stock": true,
      "image": { "url": "https://…/storage/catalog/12/….jpg", "alt": "Body blanco", "width": 800, "height": 800 },
      "canonical_path": "/producto/body-bebe-algodon-manga-larga",
      "updated_at": "2026-11-26T15:04:05-03:00"
    }
  ],
  "meta": { "page": 1, "per_page": 24, "total": 1, "last_page": 1 }
}
```

`price_from`/`price_to` consideran solo variantes con stock (o todas si ninguna tiene). Precios en CLP, enteros.

### `GET /products/{slug}`

Ficha completa. Además de los campos del listado:

```json
{
  "data": {
    "…": "campos del listado",
    "material": "100% algodón",
    "description": "Texto plano…",
    "description_html": "<h2>Body para bebé</h2><p>…</p>",
    "bullets": ["Manga larga", "Cierre cómodo"],
    "faq": [{ "question": "¿Qué tallas hay?", "answer": "De 0 a 12 meses." }],
    "images": [{ "url": "…", "alt": "…", "width": 800, "height": 800 }],
    "variants": [
      { "id": 41, "sku": "BODY-RN", "size": "0-3 meses", "color": "Blanco", "price": 9990, "in_stock": true },
      { "id": 42, "sku": null, "size": "3-6 meses", "color": null, "price": 11990, "in_stock": false }
    ],
    "seo": {
      "title": "Body Bebé Algodón Manga Larga | GYC",
      "description": "Meta description…",
      "canonical_path": "/producto/body-bebe-algodon-manga-larga",
      "canonical_url": "https://gycconfecciones.cl/producto/body-bebe-algodon-manga-larga",
      "json_ld": { "@context": "https://schema.org", "@type": "Product", "…": "…" }
    }
  }
}
```

- `description_html` **ya viene saneado** (solo `h2 h3 h4 p ul ol li strong b em i br`, sin atributos): se puede incrustar tal cual (`dangerouslySetInnerHTML` / `{!! !!}`). Si el producto no tiene contenido HTML propio se genera desde `description` (texto plano escapado).
- `variants[].id` es el identificador estable de la variante (lo necesitará el carro de compras). `color` es `null` si no aplica.
- `seo.json_ld` es un `schema.org/Product` válido (`Offer` si hay un precio, `AggregateOffer` si hay varios), listo para `<script type="application/ld+json">`. `canonical_url` y la URL del JSON-LD solo existen si `SITE_PUBLIC_URL` está configurada.
- `seo.title` / `seo.description` caen al nombre y a un extracto si el producto no los tiene.

### `GET /categories` y `GET /categories/{slug}`

Categorías **activas**, para el menú y las páginas de categoría. Orden: el definido en el sistema. `product_count` cuenta solo productos visibles en el sitio (así puedes ocultar las vacías).

```json
{ "data": [{
  "slug": "bodys", "name": "BODYS", "description": "Bodys de algodón para bebé",
  "parent": { "slug": "ropa", "name": "Ropa" },
  "product_count": 17,
  "seo": { "title": "Bodys para bebé", "description": "…", "canonical_path": "/categoria/bodys", "canonical_url": "https://…/categoria/bodys" }
}] }
```

El detalle agrega `children` (subcategorías activas). Una categoría oculta o inexistente responde `404`. Para listar sus productos usa `GET /products?category={slug}`.

### `GET /facets`

Valores disponibles para armar filtros (solo de productos visibles y variantes con stock):

```json
{ "data": {
  "genders": [{ "value": "niña", "label": "Niña" }],
  "age_groups": [{ "value": "bebe", "label": "Bebé" }],
  "categories": [{ "value": "bodys", "label": "BODYS" }],
  "sizes": ["0-3 meses", "3-6 meses"],
  "colors": ["Blanco", "Rosado"],
  "price": { "min": 7990, "max": 15990 }
} }
```

> Las categorías vienen de WooCommerce (`php artisan catalog:import-woocommerce`) o de las que se asignen después; un producto puede tener varias.

### `GET /sitemap`

Para generar `sitemap.xml` sin paginar todo el catálogo:

```json
{ "data": [{ "slug": "…", "canonical_path": "/producto/…", "updated_at": "2026-11-26T15:04:05-03:00" }] }
```

## Caché

Las respuestas llevan `ETag` y `Cache-Control: private, max-age=60`. Envía `If-None-Match` con el ETag recibido y, si nada cambió, la API responde `304` sin cuerpo. Recomendación: que el sitio cachee las fichas (ISR/caché de servidor) y se renueve con el aviso de abajo.

## Aviso al sitio cuando se publica (opcional)

Si defines `SITE_REVALIDATE_URL`, al **publicar o actualizar** un producto desde el Publicador IA el sistema hace:

```
POST <SITE_REVALIDATE_URL>
X-Revalidate-Secret: <SITE_REVALIDATE_SECRET>
Content-Type: application/json

{ "event": "product.published", "slug": "…", "path": "/producto/…" }
```

El sitio debe comprobar el secreto y renovar esa página (por ejemplo `revalidatePath(path)` en Next.js). Si el aviso falla, el producto igual queda publicado y el sistema lo informa como aviso: el sitio se pondrá al día cuando renueve su caché por su cuenta.

## Variables de entorno

```env
SITE_ASSETS_URL=              # opcional: de dónde salen las fotos (p. ej. http://localhost:8010 en desarrollo o un CDN); por defecto APP_URL
SITE_API_TOKEN=               # clave que usa el sitio (genera una larga y aleatoria: openssl rand -hex 32)
SITE_PUBLIC_URL=https://gycconfecciones.cl
SITE_PRODUCT_PATH=/producto/{slug}
SITE_HIDE_OUT_OF_STOCK=true
SITE_ALLOWED_ORIGIN=          # opcional, solo para pruebas desde navegador
SITE_REVALIDATE_URL=          # opcional
SITE_REVALIDATE_SECRET=
```

## Reglas que conviene respetar en el sitio

- **El slug de un producto ya publicado no cambia** (aunque se edite en el borrador): así no se rompen los enlaces ni el SEO.
- Renderizar las fichas **en el servidor** (SSR/SSG) y usar `seo.title`, `seo.description`, `canonical_url` y `json_ld`; así Google ve el contenido completo.
- Precio y stock cambian: mostrar siempre lo que entrega la API y no copiarlos a otro lado.
- Las fotos se sirven desde el dominio del sistema (`/storage/catalog/...`); si se agrega un CDN, reescribir las URL en el sitio.
- Versionado: los cambios que rompan este contrato saldrán como `/api/v2`; en `v1` solo se agregan campos.
