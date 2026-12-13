-- Variantes de proveedor (precio de compra y stock por SKU) y registro de sincronizaciones.
-- Aditiva e idempotente: se puede importar más de una vez.
CREATE TABLE IF NOT EXISTS supplier_items (
 supplier VARCHAR(20) NOT NULL,
 sku VARCHAR(40) NOT NULL,
 model VARCHAR(40) NOT NULL,
 color_code VARCHAR(20) NOT NULL DEFAULT '',
 color_name VARCHAR(120) NOT NULL DEFAULT '',
 size_name VARCHAR(40) NOT NULL DEFAULT '',
 image_url VARCHAR(500) NULL,
 price_unit DECIMAL(12,4) NULL,
 price_pack DECIMAL(12,4) NULL,
 price_box DECIMAL(12,4) NULL,
 price_ranges TEXT NULL,
 onhand INT NULL,
 incoming_date DATE NULL,
 incoming_qty INT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1,
 seen_run CHAR(32) NOT NULL DEFAULT '',
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (supplier, sku),
 KEY supplier_model (supplier, model)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Para instalaciones que importaron una versión anterior de este archivo.
ALTER TABLE supplier_items ADD COLUMN IF NOT EXISTS image_url VARCHAR(500) NULL AFTER size_name;
CREATE TABLE IF NOT EXISTS supplier_sync_runs (
 id CHAR(32) NOT NULL PRIMARY KEY,
 supplier VARCHAR(20) NOT NULL,
 started_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 finished_at TIMESTAMP NULL,
 parts_expected INT UNSIGNED NOT NULL,
 parts_received INT UNSIGNED NOT NULL DEFAULT 0,
 status VARCHAR(20) NOT NULL DEFAULT 'running',
 summary TEXT NULL,
 KEY supplier_started (supplier, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Inicio con microsegundos para saber siempre cuál fue la última ejecución (también si ya se importó antes).
ALTER TABLE supplier_sync_runs MODIFY started_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6);
