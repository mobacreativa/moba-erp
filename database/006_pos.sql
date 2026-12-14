-- Punto de venta (POS): productos propios, ventas con ticket numerado y ajustes.
-- Aditiva e idempotente: se puede importar más de una vez.
CREATE TABLE IF NOT EXISTS pos_products (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 price_cents INT UNSIGNED NOT NULL,
 vat DECIMAL(5,2) NOT NULL DEFAULT 21.00,
 image VARCHAR(64) NULL,
 position INT NOT NULL DEFAULT 0,
 active TINYINT(1) NOT NULL DEFAULT 1,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS pos_sequences (
 year SMALLINT UNSIGNED PRIMARY KEY,
 last_number INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS pos_sales (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 number VARCHAR(20) NOT NULL UNIQUE,
 created_at DATETIME NOT NULL,
 user_id INT NOT NULL,
 user_name VARCHAR(190) NOT NULL,
 payment VARCHAR(10) NOT NULL,
 total_cents INT UNSIGNED NOT NULL,
 cash_given_cents INT UNSIGNED NULL,
 change_cents INT UNSIGNED NULL,
 lines_json TEXT NOT NULL,
 KEY created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS pos_settings (
 name VARCHAR(40) PRIMARY KEY,
 value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
