-- «Mantener sesión iniciada»: una llave aleatoria por dispositivo (solo se guarda su hash) válida 30 días.
-- Se invalida al cambiar la contraseña o desactivar el usuario (user_version) y al cerrar sesión.
CREATE TABLE IF NOT EXISTS erp_remember (
 selector CHAR(24) NOT NULL PRIMARY KEY,
 validator_hash CHAR(64) NOT NULL,
 user_id INT UNSIGNED NOT NULL,
 user_version INT UNSIGNED NOT NULL,
 expires_at DATETIME NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (user_id),
 INDEX (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
