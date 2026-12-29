# Paso a producción: tienda nueva

Estado al 29-12-2026: 524 pruebas pasan y 1 falla antigua (`ExampleTest`); el sistema y la tienda compilan.

## Antes de empezar (bloqueos)

1. **Catálogo.** Las uniones por color, el orden y las fotos están solo en la base local. Producción no los recibe con el deploy.
2. **Hosting de la tienda.** `gyc-tienda` es Next.js: necesita Node (cPanel «Setup Node.js App», Vercel en plan comercial u otro).
3. **Código de la tienda.** Está sin commit y sin repositorio remoto: hoy existe solo en este computador.
4. **Webpay.** Falta la aprobación de Transbank y el código de comercio y llave de producción.
5. **Stock.** Todo el catálogo está en 0. La tienda vende igual con `IGNORE_STOCK` distinto de `false`.

## 1. Sistema

1. `git push origin main`
2. cPanel → Git Version Control → Update from Remote → Deploy HEAD Commit.
3. En la Terminal, en `/home2/carl1309/sistema.gycconfecciones.cl`:
   - `php artisan migrate --force`
   - `php artisan storage:link` (si no existe)
   - `php artisan config:clear && php artisan route:clear`
4. Confirmar el cron `php artisan schedule:run` cada minuto.

## 2. `.env` de producción del sistema

```env
APP_URL=https://sistema.gycconfecciones.cl
SITE_API_TOKEN=            # clave larga y nueva
SITE_PUBLIC_URL=https://gycconfecciones.cl
SITE_ALLOWED_ORIGIN=https://gycconfecciones.cl
SITE_REVALIDATE_URL=https://gycconfecciones.cl/api/revalidate
SITE_REVALIDATE_SECRET=    # igual al de la tienda
MERCADOPAGO_ACCESS_TOKEN=  # producción
MERCADOPAGO_WEBHOOK_SECRET=
MERCADOPAGO_SANDBOX=false
MERCADOPAGO_NOTIFICATION_URL=https://sistema.gycconfecciones.cl/api/webhooks/mercadopago
MERCADOPAGO_RETURN_BASE_URL=https://gycconfecciones.cl
WEBPAY_ENVIRONMENT=production
WEBPAY_COMMERCE_CODE=
WEBPAY_API_SECRET=
WEBPAY_RETURN_URL=https://sistema.gycconfecciones.cl/webpay/return
WEBPAY_FEE_PERCENT=        # comisión del contrato
MAIL_MAILER=smtp           # en local es «log»: no envía
```

## 3. `.env` de la tienda

```env
SYSTEM_API_URL=https://sistema.gycconfecciones.cl/api/v1
SYSTEM_API_TOKEN=          # igual a SITE_API_TOKEN
SITE_URL=https://gycconfecciones.cl
SITE_REVALIDATE_SECRET=
PAYMENT_METHODS=mercadopago,webpay
IGNORE_STOCK=true          # false cuando el stock esté cargado
```

No se usa `NODE_EXTRA_CA_CERTS` en producción.

## 4. Día del cambio

1. Respaldar la base de producción y el WordPress completo.
2. Sincronizar las órdenes de WooCommerce (historial).
3. Cargar el catálogo (después de desplegar y migrar):
   - Local: `php artisan catalog:export` crea `storage/app/private/catalogo-AAAAMMDD-HHMMSS.zip`.
   - Subir ese zip con el Administrador de archivos de cPanel a `storage/app/private/` del sitio.
   - Producción, simular: `php artisan catalog:import storage/app/private/EL-ARCHIVO.zip --dry-run`
   - Si el resumen está bien, repetir sin `--dry-run` y revisar en Productos → Sitio Web.
   - No pisa el stock ni el costo que ya existan. No incluye menús, home, páginas ni métodos de envío.
4. Publicar la tienda en un dominio temporal y probar: ficha, carrito, envío, correo, comprobante.
5. Apuntar `gycconfecciones.cl` a la tienda nueva.
6. `WOOCOMMERCE_RETIRED=true` y `php artisan config:clear`.
7. Una compra real pequeña con cada medio de pago y su reembolso.

## 5. Pendientes de contenido y SEO

- Descripciones de los productos unidos: aún nombran un solo color.
- Redirecciones de las direcciones antiguas de WordPress (`/producto/slug/` se conserva; categorías y páginas hay que revisarlas).
