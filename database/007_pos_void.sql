-- POS: anulación de tickets (se conservan con su número, motivo, fecha y quién los anuló).
-- Aditiva e idempotente: se puede importar más de una vez.
ALTER TABLE pos_sales ADD COLUMN IF NOT EXISTS voided_at DATETIME NULL;
ALTER TABLE pos_sales ADD COLUMN IF NOT EXISTS voided_by VARCHAR(190) NULL;
ALTER TABLE pos_sales ADD COLUMN IF NOT EXISTS void_reason VARCHAR(255) NULL;
