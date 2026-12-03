-- 020: the id a cash gift has on the site it came from (Mighty Cause "Tracking #", Benevity "Transaction ID", ...),
-- set by bulk imports so the same gift is never imported twice. Both columns stay NULL for gifts entered by hand or
-- from a single template without a Source ID; the unique key ignores NULLs.
-- MariaDB 10.11 only. Additive and idempotent: safe to run again.
SET NAMES utf8mb4;

ALTER TABLE donations
  ADD COLUMN IF NOT EXISTS external_source VARCHAR(30)  NULL,
  ADD COLUMN IF NOT EXISTS external_id     VARCHAR(100) NULL;

ALTER TABLE donations
  ADD UNIQUE INDEX IF NOT EXISTS uq_donations_external (external_source, external_id);
