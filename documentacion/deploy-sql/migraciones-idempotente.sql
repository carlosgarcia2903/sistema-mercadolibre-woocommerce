-- ============================================================================
-- Sistema GYC — SQL de migraciones (idempotente)
-- ============================================================================
-- Seguro de ejecutar sin importar qué exista ya en producción: cada tabla usa
-- CREATE TABLE IF NOT EXISTS, y cada columna/índice se agrega solo si no
-- existe (verificado contra information_schema). No borra ni modifica datos
-- existentes, solo agrega estructura faltante.
--
-- Cómo usar: pega este archivo completo en phpMyAdmin → pestaña SQL → Ejecutar,
-- sobre la base de datos de producción. Puedes correrlo más de una vez sin
-- riesgo (por eso es idempotente).
-- ============================================================================

-- ── Tablas base de Laravel (framework) ─────────────────────────────────────

CREATE TABLE IF NOT EXISTS `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `payload` longtext NOT NULL,
  `last_activity` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cache` (
  `key` varchar(255) NOT NULL,
  `value` mediumtext NOT NULL,
  `expiration` int NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cache_locks` (
  `key` varchar(255) NOT NULL,
  `owner` varchar(255) NOT NULL,
  `expiration` int NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` tinyint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `job_batches` (
  `id` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `total_jobs` int NOT NULL,
  `pending_jobs` int NOT NULL,
  `failed_jobs` int NOT NULL,
  `failed_job_ids` longtext NOT NULL,
  `options` mediumtext,
  `cancelled_at` int DEFAULT NULL,
  `created_at` int NOT NULL,
  `finished_at` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `failed_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Tablas de la app (Sistema GYC) ──────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `orders` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `platform` varchar(255) NOT NULL,
  `platform_order_id` varchar(255) NOT NULL,
  `status` varchar(255) DEFAULT NULL,
  `total` decimal(12,2) NOT NULL DEFAULT '0.00',
  `currency` varchar(3) NOT NULL DEFAULT 'CLP',
  `ordered_at` timestamp NULL DEFAULT NULL,
  `customer_name` varchar(255) DEFAULT NULL,
  `customer_email` varchar(255) DEFAULT NULL,
  `raw_json` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `orders_platform_index` (`platform`),
  KEY `orders_platform_order_id_index` (`platform_order_id`),
  UNIQUE KEY `orders_platform_platform_order_id_unique` (`platform`,`platform_order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `sku` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `description` text,
  `price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `stock` int DEFAULT NULL,
  `source` varchar(255) DEFAULT NULL,
  `source_id` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `products_sku_index` (`sku`),
  KEY `products_source_index` (`source`),
  KEY `products_source_id_index` (`source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ml_pdfs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned DEFAULT NULL,
  `platform_shipment_id` varchar(255) DEFAULT NULL,
  `pdf_url` varchar(255) DEFAULT NULL,
  `pdf_path` varchar(255) DEFAULT NULL,
  `downloaded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ml_pdfs_platform_shipment_id_index` (`platform_shipment_id`),
  KEY `ml_pdfs_order_id_foreign` (`order_id`),
  CONSTRAINT `ml_pdfs_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sales` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned DEFAULT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `unit_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `total` decimal(12,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sales_order_id_foreign` (`order_id`),
  KEY `sales_product_id_foreign` (`product_id`),
  CONSTRAINT `sales_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sales_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_variants` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint unsigned NOT NULL,
  `size` varchar(255) DEFAULT NULL,
  `variant_source_id` varchar(255) DEFAULT NULL,
  `sku` varchar(255) DEFAULT NULL,
  `sale_price` decimal(12,2) NOT NULL DEFAULT '0.00',
  `cost_price` decimal(12,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_variants_size_index` (`size`),
  KEY `product_variants_variant_source_id_index` (`variant_source_id`),
  KEY `product_variants_product_id_foreign` (`product_id`),
  UNIQUE KEY `product_variants_product_id_size_unique` (`product_id`,`size`),
  CONSTRAINT `product_variants_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- A partir de aquí: ALTER TABLE condicionales (solo si la columna/índice no
-- existe todavía). Necesario por si algunas de las tablas de arriba ya
-- existían en producción SIN estas columnas (creadas antes de esta migración).
-- ============================================================================

-- ml_pdfs.logistic_type
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ml_pdfs' AND COLUMN_NAME = 'logistic_type') = 0,
  'ALTER TABLE `ml_pdfs` ADD COLUMN `logistic_type` VARCHAR(255) NULL AFTER `platform_shipment_id`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- ml_pdfs.shipment_status
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ml_pdfs' AND COLUMN_NAME = 'shipment_status') = 0,
  'ALTER TABLE `ml_pdfs` ADD COLUMN `shipment_status` VARCHAR(255) NULL AFTER `logistic_type`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- ml_pdfs.shipment_substatus
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ml_pdfs' AND COLUMN_NAME = 'shipment_substatus') = 0,
  'ALTER TABLE `ml_pdfs` ADD COLUMN `shipment_substatus` VARCHAR(255) NULL AFTER `shipment_status`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- ml_pdfs.platform (Falabella / Paris etiquetas)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ml_pdfs' AND COLUMN_NAME = 'platform') = 0,
  'ALTER TABLE `ml_pdfs` ADD COLUMN `platform` VARCHAR(255) NOT NULL DEFAULT ''mercadolibre'' AFTER `order_id`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ml_pdfs' AND INDEX_NAME = 'ml_pdfs_platform_index') = 0,
  'ALTER TABLE `ml_pdfs` ADD INDEX `ml_pdfs_platform_index` (`platform`)',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- sales.size
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = 'size') = 0,
  'ALTER TABLE `sales` ADD COLUMN `size` VARCHAR(255) NULL AFTER `product_id`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- sales.color (nueva — permite guardar el color de la variante vendida en ML)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = 'color') = 0,
  'ALTER TABLE `sales` ADD COLUMN `color` VARCHAR(255) NULL AFTER `size`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- sales.variant_id (FK a product_variants)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = 'variant_id') = 0,
  'ALTER TABLE `sales` ADD COLUMN `variant_id` BIGINT UNSIGNED NULL AFTER `product_id`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND CONSTRAINT_NAME = 'sales_variant_id_foreign') = 0,
  'ALTER TABLE `sales` ADD CONSTRAINT `sales_variant_id_foreign` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE SET NULL',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- sales.sale_fee (comisión ML por venta)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = 'sale_fee') = 0,
  'ALTER TABLE `sales` ADD COLUMN `sale_fee` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `unit_price`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- orders.pack_id (agrupa órdenes de un mismo pack ML)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'pack_id') = 0,
  'ALTER TABLE `orders` ADD COLUMN `pack_id` VARCHAR(255) NULL AFTER `platform_order_id`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'orders_pack_id_index') = 0,
  'ALTER TABLE `orders` ADD INDEX `orders_pack_id_index` (`pack_id`)',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- orders.shipping_cost
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'shipping_cost') = 0,
  'ALTER TABLE `orders` ADD COLUMN `shipping_cost` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `total`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- orders.sale_fees
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'sale_fees') = 0,
  'ALTER TABLE `orders` ADD COLUMN `sale_fees` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `shipping_cost`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- orders.received_amount
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'received_amount') = 0,
  'ALTER TABLE `orders` ADD COLUMN `received_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `sale_fees`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- products.image_path (foto del producto en el módulo "Venta en Tienda")
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'image_path') = 0,
  'ALTER TABLE `products` ADD COLUMN `image_path` VARCHAR(255) NULL AFTER `description`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- product_variants.wholesale_price (precio al comprar 3+ de la misma talla)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND COLUMN_NAME = 'wholesale_price') = 0,
  'ALTER TABLE `product_variants` ADD COLUMN `wholesale_price` DECIMAL(12,2) NULL AFTER `sale_price`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- product_variants.sort_order (orden manual de tallas, arrastrable en /pos)
SET @stmt := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND COLUMN_NAME = 'sort_order') = 0,
  'ALTER TABLE `product_variants` ADD COLUMN `sort_order` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `size`',
  'SELECT 1'
));
PREPARE p FROM @stmt; EXECUTE p; DEALLOCATE PREPARE p;

-- Catálogo inicial de "Venta en Tienda" (source = 'presencial'). Solo nombres;
-- talla/precio/foto se cargan después desde /pos. No duplica si ya existen.
INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Body' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Body Beatle' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Camiseta' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Camiseta Beatle Panty' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Polera' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Polera Beatle' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Pantalón buzo' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

INSERT INTO `products` (`name`, `source`, `price`, `created_at`, `updated_at`)
SELECT * FROM (SELECT 'Ajuar' AS name, 'presencial' AS source, 0 AS price, NOW() AS created_at, NOW() AS updated_at) t
WHERE NOT EXISTS (SELECT 1 FROM `products` WHERE source = 'presencial' AND name = t.name);

-- ── Registrar las migraciones como "ejecutadas" en la tabla `migrations` ────
-- (para que si en el futuro tienes SSH y corres `php artisan migrate`, Laravel
-- no intente re-ejecutar estas migraciones que ya aplicamos a mano aquí)

CREATE TABLE IF NOT EXISTS `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '0001_01_01_000000_create_users_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '0001_01_01_000001_create_cache_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '0001_01_01_000002_create_jobs_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_14_191235_create_orders_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_14_191235_create_products_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_14_191236_create_ml_pdfs_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_14_191236_create_sales_table' AS migration, 1 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_15_200449_add_logistic_type_to_ml_pdfs_table' AS migration, 2 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_15_201727_add_shipment_status_to_ml_pdfs_table' AS migration, 2 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_03_15_212834_add_size_to_sales_table' AS migration, 2 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_06_17_120000_create_product_variants_table' AS migration, 3 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_06_17_120100_add_cost_fields_to_sales_table' AS migration, 3 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_06_22_120000_add_pack_id_to_orders_table' AS migration, 4 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_07_02_120000_add_platform_to_ml_pdfs_table' AS migration, 5 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_07_28_120000_add_color_to_sales_table' AS migration, 6 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_08_10_120000_add_image_path_to_products_table' AS migration, 7 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_08_10_120100_add_wholesale_price_to_product_variants_table' AS migration, 7 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_08_10_120200_seed_pos_initial_products' AS migration, 7 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_08_10_130000_add_sort_order_to_product_variants_table' AS migration, 7 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-10-24: estado interno de bodega (Por preparar / Preparado / Despachado)
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'fulfillment_status');
SET @q := IF(@c = 0, "ALTER TABLE `orders` ADD COLUMN `fulfillment_status` VARCHAR(20) NOT NULL DEFAULT 'pending' AFTER `status`, ADD INDEX `orders_fulfillment_status_index` (`fulfillment_status`)", 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'fulfillment_updated_at');
SET @q := IF(@c = 0, 'ALTER TABLE `orders` ADD COLUMN `fulfillment_updated_at` TIMESTAMP NULL AFTER `fulfillment_status`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_10_24_120000_add_fulfillment_status_to_orders_table' AS migration, 8 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-10-27: Facturación (RCV del SII vía SimpleAPI)
CREATE TABLE IF NOT EXISTS `tax_documents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `direction` VARCHAR(10) NOT NULL,
  `period` VARCHAR(6) NOT NULL,
  `tipo_dte` SMALLINT UNSIGNED NOT NULL,
  `tipo_label` VARCHAR(255) NULL,
  `folio` VARCHAR(30) NOT NULL,
  `counterparty_rut` VARCHAR(15) NOT NULL DEFAULT '',
  `counterparty_name` VARCHAR(255) NULL,
  `operation_type` VARCHAR(255) NULL,
  `issued_at` DATE NULL,
  `received_at` DATETIME NULL,
  `exempt_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `net_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `vat_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `status` VARCHAR(255) NULL,
  `raw` JSON NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tax_documents_unique` (`direction`,`tipo_dte`,`folio`,`counterparty_rut`),
  KEY `tax_documents_direction_period_index` (`direction`,`period`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tax_period_syncs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `direction` VARCHAR(10) NOT NULL,
  `period` VARCHAR(6) NOT NULL,
  `synced_at` TIMESTAMP NULL,
  `is_final` TINYINT(1) NOT NULL DEFAULT 0,
  `documents_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `summary` JSON NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tax_period_syncs_direction_period_unique` (`direction`,`period`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tax_api_calls` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `direction` VARCHAR(10) NOT NULL,
  `period` VARCHAR(6) NOT NULL,
  `http_status` SMALLINT UNSIGNED NULL,
  `consumed` TINYINT(1) NOT NULL DEFAULT 0,
  `note` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  KEY `tax_api_calls_created_at_index` (`created_at`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_10_27_120000_create_facturacion_tables' AS migration, 8 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-10-28: reembolsos en órdenes + reclamos de Mercado Libre
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'refunded_amount');
SET @q := IF(@c = 0, 'ALTER TABLE `orders` ADD COLUMN `refunded_amount` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `received_amount`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS `ml_claims` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `claim_id` VARCHAR(30) NOT NULL,
  `order_id` BIGINT UNSIGNED NULL,
  `resource` VARCHAR(20) NULL,
  `resource_id` VARCHAR(30) NULL,
  `type` VARCHAR(30) NULL,
  `stage` VARCHAR(20) NULL,
  `status` VARCHAR(20) NULL,
  `reason_id` VARCHAR(30) NULL,
  `needs_action` TINYINT(1) NOT NULL DEFAULT 0,
  `resolution_reason` VARCHAR(255) NULL,
  `resolution_benefited` VARCHAR(255) NULL,
  `resolution_closed_by` VARCHAR(255) NULL,
  `return_status` VARCHAR(255) NULL,
  `return_subtype` VARCHAR(255) NULL,
  `opened_at` TIMESTAMP NULL,
  `last_updated_at` TIMESTAMP NULL,
  `raw` JSON NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ml_claims_claim_id_unique` (`claim_id`),
  KEY `ml_claims_status_needs_action_index` (`status`,`needs_action`),
  CONSTRAINT `ml_claims_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_10_28_120000_add_refunds_and_ml_claims' AS migration, 9 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-23: catálogo maestro (publicador multicanal) — fase 1
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'brand');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `brand` VARCHAR(255) NULL AFTER `name`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'material');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `material` VARCHAR(255) NULL AFTER `brand`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'gender');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `gender` VARCHAR(30) NULL AFTER `material`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'age_group');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `age_group` VARCHAR(30) NULL AFTER `gender`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'status');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT ''active'' AFTER `age_group`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'seo_title');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `seo_title` VARCHAR(255) NULL AFTER `status`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'seo_description');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `seo_description` VARCHAR(320) NULL AFTER `seo_title`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'slug');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `slug` VARCHAR(255) NULL AFTER `seo_description`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'attributes');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD COLUMN `attributes` JSON NULL AFTER `slug`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'products_slug_unique');
SET @q := IF(@c = 0, 'ALTER TABLE `products` ADD UNIQUE `products_slug_unique` (`slug`)', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND COLUMN_NAME = 'color');
SET @q := IF(@c = 0, 'ALTER TABLE `product_variants` ADD COLUMN `color` VARCHAR(60) NOT NULL DEFAULT '''' AFTER `size`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND COLUMN_NAME = 'stock');
SET @q := IF(@c = 0, 'ALTER TABLE `product_variants` ADD COLUMN `stock` INT NOT NULL DEFAULT 0 AFTER `wholesale_price`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND COLUMN_NAME = 'ean');
SET @q := IF(@c = 0, 'ALTER TABLE `product_variants` ADD COLUMN `ean` VARCHAR(20) NULL AFTER `sku`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

-- El índice nuevo se crea antes de borrar el viejo (product_id tiene una FK que necesita un índice).
SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND INDEX_NAME = 'product_variants_product_size_color_unique');
SET @q := IF(@c = 0, 'ALTER TABLE `product_variants` ADD UNIQUE `product_variants_product_size_color_unique` (`product_id`, `size`, `color`)', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variants' AND INDEX_NAME = 'product_variants_product_id_size_unique');
SET @q := IF(@c > 0, 'ALTER TABLE `product_variants` DROP INDEX `product_variants_product_id_size_unique`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS `product_images` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `path` VARCHAR(255) NOT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `alt_text` VARCHAR(255) NULL,
  `width` INT UNSIGNED NULL,
  `height` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  KEY `product_images_product_id_sort_order_index` (`product_id`,`sort_order`),
  CONSTRAINT `product_images_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `channel_listings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `variant_id` BIGINT UNSIGNED NULL,
  `platform` VARCHAR(20) NOT NULL,
  `external_id` VARCHAR(255) NULL,
  `external_url` VARCHAR(255) NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `last_payload` JSON NULL,
  `last_error` TEXT NULL,
  `published_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  KEY `channel_listings_product_id_platform_index` (`product_id`,`platform`),
  UNIQUE KEY `channel_listings_platform_external_id_unique` (`platform`,`external_id`),
  CONSTRAINT `channel_listings_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `channel_listings_variant_id_foreign` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE SET NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `channel_catalog_cache` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `platform` VARCHAR(20) NOT NULL,
  `kind` VARCHAR(20) NOT NULL,
  `key` VARCHAR(100) NOT NULL,
  `data` JSON NOT NULL,
  `fetched_at` TIMESTAMP NOT NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `channel_catalog_cache_platform_kind_key_unique` (`platform`,`kind`,`key`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_23_120000_add_catalog_fields_to_products_table' AS migration, 10 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_23_120100_add_color_stock_to_product_variants_table' AS migration, 10 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_23_120200_create_product_images_table' AS migration, 10 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_23_120300_create_channel_listings_table' AS migration, 10 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_23_120400_create_channel_catalog_cache_table' AS migration, 10 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-24: publicador IA (conversaciones, mensajes y borradores) — fase 3
CREATE TABLE IF NOT EXISTS `publisher_conversations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NULL,
  `product_id` BIGINT UNSIGNED NULL,
  `title` VARCHAR(255) NULL,
  `state` VARCHAR(20) NOT NULL DEFAULT 'idle',
  `error` TEXT NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `publisher_conversations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `publisher_conversations_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `publisher_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `role` VARCHAR(10) NOT NULL,
  `content` JSON NOT NULL,
  `images` JSON NULL,
  `visible` TINYINT(1) NOT NULL DEFAULT 1,
  `model` VARCHAR(60) NULL,
  `stop_reason` VARCHAR(30) NULL,
  `tokens_in` INT UNSIGNED NOT NULL DEFAULT 0,
  `tokens_out` INT UNSIGNED NOT NULL DEFAULT 0,
  `tokens_cache_read` INT UNSIGNED NOT NULL DEFAULT 0,
  `tokens_cache_write` INT UNSIGNED NOT NULL DEFAULT 0,
  `cost_usd` DECIMAL(10,4) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  KEY `publisher_messages_conversation_id_id_index` (`conversation_id`,`id`),
  KEY `publisher_messages_created_at_index` (`created_at`),
  CONSTRAINT `publisher_messages_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `publisher_conversations` (`id`) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `listing_drafts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `product_id` BIGINT UNSIGNED NULL,
  `version` INT UNSIGNED NOT NULL,
  `payload` JSON NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'draft',
  `approved_by` BIGINT UNSIGNED NULL,
  `approved_at` TIMESTAMP NULL,
  `payload_hash` VARCHAR(64) NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `listing_drafts_conversation_id_version_unique` (`conversation_id`,`version`),
  CONSTRAINT `listing_drafts_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `publisher_conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `listing_drafts_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `listing_drafts_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_24_120000_create_publisher_tables' AS migration, 11 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-25: origen de los borradores (ai/manual) — fase 4
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'listing_drafts' AND COLUMN_NAME = 'source');
SET @q := IF(@c = 0, 'ALTER TABLE `listing_drafts` ADD COLUMN `source` VARCHAR(10) NOT NULL DEFAULT ''ai'' AFTER `version`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'listing_drafts' AND COLUMN_NAME = 'seen_by_ai');
SET @q := IF(@c = 0, 'ALTER TABLE `listing_drafts` ADD COLUMN `seen_by_ai` TINYINT(1) NOT NULL DEFAULT 1 AFTER `source`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_25_120000_add_source_to_listing_drafts_table' AS migration, 12 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-26: estado de publicación por canal en los borradores — fase 5
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'listing_drafts' AND COLUMN_NAME = 'publish_state');
SET @q := IF(@c = 0, 'ALTER TABLE `listing_drafts` ADD COLUMN `publish_state` JSON NULL AFTER `payload_hash`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_26_120000_add_publish_state_to_listing_drafts_table' AS migration, 13 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-27: feeds de Falabella y libro de llamadas (límite de la API) — fase 7
CREATE TABLE IF NOT EXISTS `channel_feeds` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `platform` VARCHAR(20) NOT NULL,
  `feed_id` VARCHAR(255) NOT NULL,
  `action` VARCHAR(30) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Queued',
  `total_records` INT UNSIGNED NOT NULL DEFAULT 0,
  `processed_records` INT UNSIGNED NOT NULL DEFAULT 0,
  `failed_records` INT UNSIGNED NOT NULL DEFAULT 0,
  `errors` JSON NULL,
  `listing_ids` JSON NULL,
  `next` JSON NULL,
  `checked_at` TIMESTAMP NULL,
  `finished_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `channel_feeds_feed_id_unique` (`feed_id`),
  KEY `channel_feeds_platform_status_index` (`platform`,`status`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `falabella_api_calls` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `action` VARCHAR(30) NOT NULL,
  `called_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  KEY `falabella_api_calls_called_at_index` (`called_at`)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_27_120000_create_falabella_feed_tables' AS migration, 14 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-28: stock centralizado (movimientos, enlaces venta→variante, estado por canal) — fase 9
CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `variant_id` BIGINT UNSIGNED NOT NULL,
  `delta` INT NOT NULL,
  `stock_after` INT NOT NULL,
  `reason` VARCHAR(20) NOT NULL,
  `ref` VARCHAR(100) NULL,
  `note` VARCHAR(255) NULL,
  `meta` JSON NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_movements_variant_id_reason_ref_unique` (`variant_id`,`reason`,`ref`),
  KEY `stock_movements_variant_id_id_index` (`variant_id`,`id`),
  CONSTRAINT `stock_movements_variant_id_foreign` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_movements_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `stock_links` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `platform` VARCHAR(20) NOT NULL,
  `external_id` VARCHAR(100) NOT NULL,
  `size` VARCHAR(50) NOT NULL DEFAULT '',
  `color` VARCHAR(60) NOT NULL DEFAULT '',
  `variant_id` BIGINT UNSIGNED NULL,
  `source` VARCHAR(10) NOT NULL DEFAULT 'manual',
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_links_platform_external_id_size_color_unique` (`platform`,`external_id`,`size`,`color`),
  CONSTRAINT `stock_links_variant_id_foreign` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE SET NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'synced_stock');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `synced_stock` INT NULL AFTER `last_error`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'stock_synced_at');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `stock_synced_at` TIMESTAMP NULL AFTER `synced_stock`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'stock_error');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `stock_error` TEXT NULL AFTER `stock_synced_at`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'reported_stock');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `reported_stock` INT NULL AFTER `stock_error`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'reported_at');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `reported_at` TIMESTAMP NULL AFTER `reported_stock`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_28_120000_create_stock_tables' AS migration, 15 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-29: plataformas elegidas para publicar cada borrador — fase 4/5
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'listing_drafts' AND COLUMN_NAME = 'enabled_channels');
SET @q := IF(@c = 0, 'ALTER TABLE `listing_drafts` ADD COLUMN `enabled_channels` JSON NULL AFTER `publish_state`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_29_120000_add_enabled_channels_to_listing_drafts_table' AS migration, 16 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- 2026-11-30: precio por publicación y su sincronización con los canales
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'price');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `price` INT UNSIGNED NULL AFTER `reported_at`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'synced_price');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `synced_price` INT UNSIGNED NULL AFTER `price`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'price_synced_at');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `price_synced_at` TIMESTAMP NULL AFTER `synced_price`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'price_error');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `price_error` TEXT NULL AFTER `price_synced_at`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'price_held');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `price_held` TINYINT(1) NOT NULL DEFAULT 0 AFTER `price_error`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_listings' AND COLUMN_NAME = 'price_confirmed');
SET @q := IF(@c = 0, 'ALTER TABLE `channel_listings` ADD COLUMN `price_confirmed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `price_held`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

-- Lo ya publicado en Mercado Libre salió al precio que viaja en last_payload.
UPDATE `channel_listings` SET `synced_price` = CAST(JSON_UNQUOTE(JSON_EXTRACT(`last_payload`, '$.price')) AS UNSIGNED)
WHERE `platform` = 'mercadolibre' AND `external_id` IS NOT NULL AND `synced_price` IS NULL
  AND JSON_EXTRACT(`last_payload`, '$.price') IS NOT NULL;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_11_30_120000_add_price_sync_to_channel_listings_table' AS migration, 17 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- Categorías propias del catálogo (nombre, URL, SEO, padre) y su relación con los productos.
CREATE TABLE IF NOT EXISTS `categories` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id` BIGINT UNSIGNED NULL,
  `name` VARCHAR(255) NOT NULL,
  `slug` VARCHAR(160) NOT NULL,
  `description` TEXT NULL,
  `seo_title` VARCHAR(255) NULL,
  `seo_description` VARCHAR(320) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `categories_slug_unique` (`slug`),
  CONSTRAINT `categories_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `category_product` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id` BIGINT UNSIGNED NOT NULL,
  `product_id` BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `category_product_category_id_product_id_unique` (`category_id`,`product_id`),
  CONSTRAINT `category_product_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `category_product_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_12_01_120000_create_categories_table' AS migration, 18 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- ---------- 2026_12_02_120000_create_site_content_tables ----------
CREATE TABLE IF NOT EXISTS `site_settings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key` VARCHAR(60) NOT NULL,
  `value` JSON NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `site_settings_key_unique` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `site_pages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(160) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `body_html` LONGTEXT NULL,
  `seo_title` VARCHAR(255) NULL,
  `seo_description` VARCHAR(320) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `site_pages_slug_unique` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'title') = 0,
  'ALTER TABLE `categories` ADD COLUMN `title` VARCHAR(255) NULL AFTER `name`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'banner_path') = 0,
  'ALTER TABLE `categories` ADD COLUMN `banner_path` VARCHAR(255) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'banner_alt') = 0,
  'ALTER TABLE `categories` ADD COLUMN `banner_alt` VARCHAR(255) NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'category_product' AND COLUMN_NAME = 'position') = 0,
  'ALTER TABLE `category_product` ADD COLUMN `position` INT UNSIGNED NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'category_product' AND COLUMN_NAME = 'is_featured') = 0,
  'ALTER TABLE `category_product` ADD COLUMN `is_featured` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_admin') = 0,
  'ALTER TABLE `users` ADD COLUMN `is_admin` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Los usuarios que ya existen quedan como administradores (solo se ejecuta si la columna acaba de crearse).
-- Si ya habías corrido este script antes, no lo repitas a ciegas: revisa quién debe ser admin.
UPDATE `users` SET `is_admin` = 1 WHERE `is_admin` = 0 AND NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = '2026_12_02_120000_create_site_content_tables');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_12_02_120000_create_site_content_tables' AS migration, 19 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- ---------- 2026_12_03_120000_create_customer_tables ----------
CREATE TABLE IF NOT EXISTS `customers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `phone` VARCHAR(30) NULL,
  `accepted_terms_at` TIMESTAMP NULL,
  `last_login_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `customers_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` VARCHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `customer_sessions_token_hash_unique` (`token_hash`),
  CONSTRAINT `customer_sessions_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_password_resets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` VARCHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `customer_password_resets_customer_id_unique` (`customer_id`),
  UNIQUE KEY `customer_password_resets_token_hash_unique` (`token_hash`),
  CONSTRAINT `customer_password_resets_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_12_03_120000_create_customer_tables' AS migration, 20 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- ---------- 2026_12_04_120000_create_web_store_tables ----------
CREATE TABLE IF NOT EXISTS `shipping_methods` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `description` VARCHAR(300) NULL,
  `price` INT UNSIGNED NOT NULL DEFAULT 0,
  `seller_cost` INT UNSIGNED NULL,
  `free_from` INT UNSIGNED NULL,
  `regions` JSON NULL,
  `communes` JSON NULL,
  `is_pickup` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `web_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `idempotency_key` VARCHAR(100) NOT NULL,
  `request_hash` VARCHAR(64) NOT NULL,
  `access_salt` VARCHAR(40) NOT NULL,
  `contact_name` VARCHAR(120) NOT NULL,
  `contact_email` VARCHAR(190) NOT NULL,
  `contact_phone` VARCHAR(30) NOT NULL,
  `shipping_method_id` BIGINT UNSIGNED NULL,
  `shipping_method_name` VARCHAR(80) NOT NULL,
  `is_pickup` TINYINT(1) NOT NULL DEFAULT 0,
  `shipping_charged` INT UNSIGNED NOT NULL DEFAULT 0,
  `address` VARCHAR(200) NULL,
  `commune` VARCHAR(80) NULL,
  `region` VARCHAR(80) NULL,
  `notes` VARCHAR(500) NULL,
  `tracking_carrier` VARCHAR(60) NULL,
  `tracking_number` VARCHAR(80) NULL,
  `tracking_url` VARCHAR(500) NULL,
  `mp_preference_id` VARCHAR(100) NULL,
  `mp_payment_id` VARCHAR(40) NULL,
  `payment_status` VARCHAR(30) NULL,
  `payment_detail` VARCHAR(80) NULL,
  `payment_url` VARCHAR(600) NULL,
  `review_note` VARCHAR(300) NULL,
  `expires_at` DATETIME NULL,
  `paid_at` DATETIME NULL,
  `paid_notified_at` DATETIME NULL,
  `dispatch_notified_at` DATETIME NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `web_orders_order_id_unique` (`order_id`),
  UNIQUE KEY `web_orders_idempotency_key_unique` (`idempotency_key`),
  KEY `web_orders_customer_id_index` (`customer_id`),
  KEY `web_orders_mp_payment_id_index` (`mp_payment_id`),
  CONSTRAINT `web_orders_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `web_orders_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_12_04_120000_create_web_store_tables' AS migration, 21 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- Tarifas por región en los métodos de envío (Blue Express)
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shipping_methods' AND COLUMN_NAME = 'rate_tier');
SET @q := IF(@c = 0, 'ALTER TABLE `shipping_methods` ADD COLUMN `rate_tier` VARCHAR(2) NULL AFTER `communes`, ADD COLUMN `region_rates` JSON NULL AFTER `rate_tier`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_12_05_120000_add_rates_to_shipping_methods' AS migration, 22 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- Aviso de venta WooCommerce solo cuando está pagada: marca de «ya avisado»
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'new_order_notified_at');
SET @q := IF(@c = 0, 'ALTER TABLE `orders` ADD COLUMN `new_order_notified_at` TIMESTAMP NULL AFTER `fulfillment_updated_at`', 'SELECT 1');
PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `migrations` (`migration`, `batch`)
SELECT * FROM (SELECT '2026_12_06_120000_add_new_order_notified_at_to_orders' AS migration, 23 AS batch) t
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE migration = t.migration);

-- Solo la primera vez (si la columna se acaba de crear): las órdenes WooCommerce ya no pendientes ya se avisaron al crearse.
UPDATE `orders` SET `new_order_notified_at` = NOW()
WHERE `platform` = 'woocommerce' AND `new_order_notified_at` IS NULL AND (`status` IS NULL OR `status` <> 'pending') AND @c = 0;

-- ============================================================================
-- Fin. Verifica en phpMyAdmin que las tablas orders, sales, product_variants
-- y ml_pdfs tengan todas las columnas nuevas (pack_id, color, platform, etc.)
-- ============================================================================

-- Lote 24: tipo de documento y datos de facturación en web_orders
SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'web_orders' AND column_name = 'document_type');
SET @sql := IF(@c = 0, "ALTER TABLE web_orders ADD COLUMN document_type VARCHAR(10) NOT NULL DEFAULT 'boleta' AFTER notes, ADD COLUMN invoice_rut VARCHAR(12) NULL, ADD COLUMN invoice_business_name VARCHAR(160) NULL, ADD COLUMN invoice_activity VARCHAR(160) NULL, ADD COLUMN invoice_address VARCHAR(200) NULL, ADD COLUMN invoice_commune VARCHAR(80) NULL, ADD COLUMN invoice_city VARCHAR(80) NULL, ADD COLUMN invoice_email VARCHAR(190) NULL", 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
INSERT INTO migrations (migration, batch) SELECT '2026_12_10_120000_add_invoice_data_to_web_orders', (SELECT COALESCE(MAX(batch),0) FROM (SELECT batch FROM migrations) m) WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_10_120000_add_invoice_data_to_web_orders');

-- Lote 25: confirmación de órdenes Falabella (quién y cuándo)
SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'orders' AND column_name = 'confirmed_at');
SET @sql := IF(@c = 0, "ALTER TABLE orders ADD COLUMN confirmed_at TIMESTAMP NULL AFTER fulfillment_updated_at, ADD COLUMN confirmed_via VARCHAR(10) NULL AFTER confirmed_at", 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
INSERT INTO migrations (migration, batch) SELECT '2026_12_17_120000_add_confirmation_to_orders', (SELECT COALESCE(MAX(batch),0) FROM (SELECT batch FROM migrations) m) WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_17_120000_add_confirmation_to_orders');

-- Lote 26: Webpay Plus (intentos de pago) y pasarela usada en web_orders
CREATE TABLE IF NOT EXISTS webpay_transactions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  web_order_id BIGINT UNSIGNED NOT NULL,
  token VARCHAR(100) NOT NULL,
  buy_order VARCHAR(26) NOT NULL,
  amount INT UNSIGNED NOT NULL,
  url VARCHAR(300) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'created',
  data JSON NULL,
  committed_at DATETIME NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY webpay_transactions_token_unique (token),
  UNIQUE KEY webpay_transactions_buy_order_unique (buy_order),
  CONSTRAINT webpay_transactions_web_order_id_foreign FOREIGN KEY (web_order_id) REFERENCES web_orders (id) ON DELETE CASCADE
);
SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'web_orders' AND column_name = 'payment_gateway');
SET @sql := IF(@c = 0, "ALTER TABLE web_orders ADD COLUMN payment_gateway VARCHAR(20) NOT NULL DEFAULT 'mercadopago' AFTER payment_url", 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
INSERT INTO migrations (migration, batch) SELECT '2026_12_19_120000_create_webpay_transactions', (SELECT COALESCE(MAX(batch),0) FROM (SELECT batch FROM migrations) m) WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_19_120000_create_webpay_transactions');

-- Envío: tramo mayor para pedidos con muchas unidades
SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'shipping_methods' AND column_name = 'bulk_over_units');
SET @sql := IF(@c = 0, 'ALTER TABLE shipping_methods ADD COLUMN bulk_over_units INT UNSIGNED NULL AFTER rate_tier, ADD COLUMN bulk_rate_tier VARCHAR(4) NULL AFTER bulk_over_units', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
SET @sql := IF(@c = 0, "UPDATE shipping_methods SET bulk_over_units = 30, bulk_rate_tier = 'M' WHERE rate_tier IS NOT NULL", 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
INSERT INTO migrations (migration, batch) SELECT '2026_12_28_120000_add_bulk_tier_to_shipping_methods', (SELECT COALESCE(MAX(batch),0) FROM (SELECT batch FROM migrations) m) WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_28_120000_add_bulk_tier_to_shipping_methods');

-- Color de cada foto (un producto con variantes de color)
SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'product_images' AND column_name = 'color');
SET @sql := IF(@c = 0, 'ALTER TABLE product_images ADD COLUMN color VARCHAR(60) NULL AFTER path', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
INSERT INTO migrations (migration, batch) SELECT '2026_12_29_120000_add_color_to_product_images', (SELECT COALESCE(MAX(batch),0) FROM (SELECT batch FROM migrations) m) WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_29_120000_add_color_to_product_images');

-- Orden manual de los productos en el sitio
SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'site_position');
SET @sql := IF(@c = 0, 'ALTER TABLE products ADD COLUMN site_position INT UNSIGNED NULL, ADD INDEX products_site_position_index (site_position)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
INSERT INTO migrations (migration, batch) SELECT '2026_12_29_130000_add_site_position_to_products', (SELECT COALESCE(MAX(batch),0) FROM (SELECT batch FROM migrations) m) WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_29_130000_add_site_position_to_products');
