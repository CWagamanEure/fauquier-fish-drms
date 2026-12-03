-- 019: Bulk import (importBulk.php). One upload can hold several files; each file is detected, converted to the
-- template rows of the existing importer and stored as one import_batches row per type. These columns tie the
-- batches of one upload together (bulk_id), record where a file came from (source, source_file) and which of its
-- columns were not imported (ignored_columns). Single-template imports leave them NULL.
-- MariaDB 10.11 only. Additive and idempotent: safe to run again.
SET NAMES utf8mb4;

ALTER TABLE import_batches
  ADD COLUMN IF NOT EXISTS bulk_id         VARCHAR(32)  NULL,
  ADD COLUMN IF NOT EXISTS source          VARCHAR(50)  NULL,
  ADD COLUMN IF NOT EXISTS source_file     VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS ignored_columns TEXT         NULL;

ALTER TABLE import_batches
  ADD INDEX IF NOT EXISTS idx_import_batches_bulk (bulk_id);