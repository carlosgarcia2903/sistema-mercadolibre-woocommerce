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

Cada categoría es una **página de catálogo** propia. La lista trae solo las categorías **activas con al menos un producto visible** (la principal cuenta además los de sus subcategorías), en el orden del menú. `GET /categories/{slug}` responde `404` si la categoría está oculta o no existe (una activa pero vacía sí responde).

```json
{ "data": [{
  "slug": "bodys", "name": "BODYS", "title": "Bodys para bebé",
  "description": "Texto plano de la introducción",
  "description_html": "<p>Introducción <strong>saneada</strong></p>",
  "image": { "url": "https://…/storage/site/….jpg", "alt": "Bodys" },
  "parent_slug": "ropa",
  "product_count": 17, "sort_order": 1,
  "seo": { "title": "Bodys para bebé", "description": "…", "canonical_path": "/categoria/bodys", "canonical_url": "https://…/categoria/bodys" },
  "parent": { "slug": "ropa", "name": "Ropa" }
}] }
```

- `title` = título de la página (cae al nombre). `image` es `null` si no hay banner. `description_html` solo lleva `h2 h3 h4 p ul ol li strong b em i br` (sin atributos).
- `parent` (con nombre) se mantiene por compatibilidad; para código nuevo basta `parent_slug`.
- El detalle agrega `children` (subcategorías activas).
- `GET /products?category={slug}` incluye los productos de las subcategorías cuando la categoría es principal.
- **`sort=featured`** (nuevo en `/products`): primero los productos **destacados**, luego el **orden manual** de la categoría (los sin orden al final) y por último las novedades. Con `category` rige el orden de esa categoría; sin ella, basta estar destacado en cualquiera. Se administra en el sistema (Categorías → *Orden y destacados*). El orden por defecto (`newest`) no cambia.

### `GET /menu`

```json
{ "data": {
  "header": [
    { "label": "Inicio", "href": "/", "children": [] },
    { "label": "Bebés", "href": "/categoria/bebes", "children": [{ "label": "Bodys", "href": "/categoria/bodys" }] }
  ],
  "footer": [{ "label": "Información", "children": [{ "label": "Cambios y devoluciones", "href": "/paginas/cambios" }] }]
} }
```

- El sistema **resuelve el `href`**: inicio `/`, categoría `/categoria/{slug}`, género `/catalogo?gender=niña`, edad `/catalogo?age_group=bebe`, catálogo `/catalogo`, promos `/promos`, página `/paginas/{slug}` (rutas configurables con `SITE_CATEGORY_PATH` / `SITE_PAGE_PATH`) o enlace libre. Un `href` es siempre una ruta relativa (no `//`) o `http(s)://`; se valida al guardar y se vuelve a comprobar al entregar.
- Se omiten los ítems ocultos, los que apuntan a una categoría oculta o a una página inactiva, y las columnas del footer sin enlaces. Máximo 2 niveles en el header; el footer son columnas (`label` = título, `children` = enlaces).
- **`404`** mientras nunca se haya guardado un menú: el sitio usa el suyo por defecto.

### `GET /home`

Solo trae los bloques que se personalizaron (el sitio completa el resto con sus valores por defecto); sin nada configurado responde `{ "data": {} }`.

```json
{ "data": {
  "site": { "announcement": "…", "footer_about": "…", "whatsapp": "56928760819", "whatsapp_label": "+56 9 2876 0819", "footer_note": "…" },
  "hero": { "eyebrow": "…", "title": "…", "title_accent": "…", "text": "…", "image": "https://…",
            "primary_cta": { "label": "…", "href": "/categoria/bebes" }, "secondary_cta": { "label": "…", "href": "https://wa.me/…" } },
  "categories": { "eyebrow": "…", "title": "…", "items": [{ "label": "Bebés", "tagline": "…", "image": "https://…", "href": "/categoria/bebes" }] },
  "sections": [
    { "eyebrow": "Recién llegados", "title": "Novedades", "limit": 8, "source": { "type": "latest" }, "cta": { "label": "Ver catálogo", "href": "/catalogo" } },
    { "eyebrow": "Lo más lindo", "title": "Bodys", "limit": 4, "source": { "type": "category", "value": "bodys" } }
  ],
  "benefits": [{ "icon": "🚚", "title": "Envíos a todo Chile", "text": "…" }]
} }
```

- Los textos son texto plano (sin HTML). Las claves vacías no se envían (p. ej. `hero.image` sin imagen). Las imágenes salen con URL absoluta.
- `sections[].source.type`: `latest` · `category` (slug) · `gender` · `age_group`. `limit` de 1 a 24. **`cta` solo existe si la sección tiene botón** (etiqueta no vacía); su `href` se resuelve como en los menús. Un array vacío (`sections`, `categories.items`, `benefits`) significa «ocultar el bloque».
- Las tarjetas de categorías omiten las categorías que ya no están activas; sin imagen propia usan el banner de la categoría.

### `GET /pages` y `GET /pages/{slug}`

Páginas de contenido **activas** (cambios y devoluciones, términos, envíos…). Destino de ítems de menú y botones.

```json
{ "data": { "slug": "cambios", "title": "Cambios y devoluciones", "body_html": "<h2>Plazo</h2><p>…</p>",
            "seo": { "title": "…", "description": "…", "canonical_path": "/paginas/cambios", "canonical_url": "https://…" },
            "updated_at": "2026-12-02T10:00:00-03:00" } }
```

`body_html` solo lleva `h2 h3 h4 p ul ol li strong b em i br` (se limpia al guardar y otra vez al entregar). Una página inactiva o inexistente responde `404`.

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

Para generar `sitemap.xml` sin paginar todo el catálogo. `data` sigue siendo la lista de **productos**; las categorías y las páginas van en claves aparte (así el sitio actual no se rompe):

```json
{ "data": [{ "slug": "…", "canonical_path": "/producto/…", "updated_at": "2026-11-26T15:04:05-03:00" }],
  "categories": [{ "slug": "bodys", "canonical_path": "/categoria/bodys", "updated_at": "…" }],
  "pages": [{ "slug": "cambios", "canonical_path": "/paginas/cambios", "updated_at": "…" }] }
```

## Cuentas de clientes (`/api/v1/customers`)

Única parte de la API que **escribe**. La llama **solo el servidor del sitio** (mismo `SITE_API_TOKEN`). Los clientes se guardan en `customers`, separados de los usuarios del panel.

**Headers:** `Authorization: Bearer <SITE_API_TOKEN>` siempre; `X-Customer-Token: <token del cliente>` en las rutas con sesión; `X-Client-Ip: <IP del visitante>` siempre (los límites de intentos se aplican por visitante; sin él todos comparten la IP del servidor del sitio).

| Método y ruta | Cuerpo | Respuesta |
|---|---|---|
| `POST /customers/register` | `name`, `email`, `password` (8 a 72), `phone`?, `accept_terms: true` | `201 {data:{token, expires_at, customer}}` |
| `POST /customers/login` | `email`, `password` | `200` igual que arriba · `401` |
| `GET /customers/me` 🔒 | — | `200 {data: customer}` |
| `PATCH /customers/me` 🔒 | `name`?, `phone`? | `200 {data: customer}` |
| `PUT /customers/password` 🔒 | `current_password`, `password` | `200` (cierra las demás sesiones) |
| `DELETE /customers/me` 🔒 | `password` | `200` (borra la cuenta) |
| `POST /customers/logout` 🔒 | — | `200` (siempre) |
| `POST /customers/password/forgot` | `email` | `202` siempre, exista o no la cuenta |
| `POST /customers/password/reset` | `token`, `password` | `200 {data:{token, expires_at, customer}}` |

`customer` = `{ id, name, email, phone, created_at }`.

**Errores:** `422 {message, errors:{campo:[…]}}` · `401` sin sesión válida (`code: "session_expired"`; con credenciales malas en login solo `message`; un `401` sin `X-Customer-Token` de por medio puede ser la clave del sitio) · `429 {message, retry_after}` con `Retry-After` · mensajes en español, listos para mostrar.

**Sesión:** el token es opaco, dura `SITE_CUSTOMER_SESSION_DAYS` (30) y se renueva con el uso. El sitio debe guardarlo en una cookie `httpOnly`, `Secure`, `SameSite=Lax`; nunca en `localStorage` ni exponer `SITE_API_TOKEN` al navegador.

**Recuperar clave:** el sistema envía el correo con un enlace `SITE_PUBLIC_URL` + `SITE_PASSWORD_RESET_PATH` (`/cuenta/restablecer?token={token}`), de un solo uso y 60 minutos. Requiere `SITE_PUBLIC_URL` y correo SMTP configurados.

**Límites:** login 5 fallos por correo+visitante (20 por correo, 30 por visitante) cada 15 min; registro 10 cuentas/hora por visitante; recuperación 3/hora por correo. No hay verificación de correo.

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


### Avisos de «Sitio web»

Al guardar menús, home, ajustes, una categoría (datos, orden o destacados) o una página, el sistema hace el mismo `POST` (con `X-Revalidate-Secret`) con `{ "event": "menu.updated" | "home.updated" | "category.updated" | "page.updated", "path": "/" | "/categoria/{slug}" | "/paginas/{slug}" }`. Los ajustes del sitio avisan con `home.updated`. Si el aviso falla, el guardado igual se completa y la pantalla muestra una advertencia.
