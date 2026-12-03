-- 024: group type-specific batches from one source file and retain conversion metadata.
-- MariaDB 10.11 only. Additive and idempotent.
SET NAMES utf8mb4;

ALTER TABLE import_batches
  ADD COLUMN IF NOT EXISTS bulk_id         VARCHAR(32)  NULL,
  ADD COLUMN IF NOT EXISTS source          VARCHAR(50)  NULL,
  ADD COLUMN IF NOT EXISTS source_file     VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS ignored_columns TEXT         NULL;

ALTER TABLE import_batches
  ADD INDEX IF NOT EXISTS idx_import_batches_bulk (bulk_id);
