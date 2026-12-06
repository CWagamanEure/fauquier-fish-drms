-- 025: preserve source gift identifiers so repeated bulk imports cannot create a second copy.
-- MariaDB 10.11 only. Additive and idempotent; the unique index permits multiple NULL values.
SET NAMES utf8mb4;

ALTER TABLE donations
  ADD COLUMN IF NOT EXISTS external_source VARCHAR(30)  NULL,
  ADD COLUMN IF NOT EXISTS external_id     VARCHAR(100) NULL;

ALTER TABLE donations
  ADD UNIQUE INDEX IF NOT EXISTS uq_donations_external (external_source, external_id);
