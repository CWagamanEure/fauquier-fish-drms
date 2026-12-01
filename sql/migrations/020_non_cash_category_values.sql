-- UF2-170: the value per item or per pound that staff set for each non-cash category on itemValues.php.
-- One row per category key (the ENUM keys of non_cash_donations.category, migration 004). No row = no value set.
-- "Apply" on the page multiplies this value by each gift's quantity (per item) or weight_lbs (per lb) and writes
-- non_cash_donations.estimated_value; this table only remembers the last value used so the page can show it.
-- MariaDB 10.11; the same statement runs unchanged on MySQL 8. Safe to re-run (IF NOT EXISTS).
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS non_cash_category_values (
  category    VARCHAR(32)   NOT NULL,                  -- a non_cash_donations.category key, e.g. 'canned_food'
  value       DECIMAL(12,2) NOT NULL,
  per         ENUM('item','lb') NOT NULL DEFAULT 'item',
  updated_by  VARCHAR(256)  NULL,
  updated_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (category),
  KEY idx_ncv_updated_by (updated_by),
  CONSTRAINT fk_ncv_updated_by FOREIGN KEY (updated_by) REFERENCES dbpersons (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT chk_ncv_value CHECK (value >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
