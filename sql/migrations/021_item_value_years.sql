-- Item values by fiscal year (calendar year).
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS item_value_years (
  fiscal_year SMALLINT     NOT NULL,
  created_by  VARCHAR(256) NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (fiscal_year),
  KEY idx_ivy_created_by (created_by),
  CONSTRAINT fk_ivy_created_by FOREIGN KEY (created_by) REFERENCES dbpersons (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT chk_ivy_year CHECK (fiscal_year BETWEEN 1900 AND 2200)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO item_value_years (fiscal_year) VALUES (2024), (2025), (2026);

CREATE TABLE IF NOT EXISTS item_value_year_rates (
  fiscal_year SMALLINT      NOT NULL,
  category    VARCHAR(32)   NOT NULL,
  value       DECIMAL(12,2) NOT NULL,
  per         ENUM('item','lb') NOT NULL DEFAULT 'item',
  updated_by  VARCHAR(256)  NULL,
  updated_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (fiscal_year, category),
  KEY idx_ivyr_updated_by (updated_by),
  CONSTRAINT fk_ivyr_year FOREIGN KEY (fiscal_year) REFERENCES item_value_years (fiscal_year) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_ivyr_updated_by FOREIGN KEY (updated_by) REFERENCES dbpersons (id) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT chk_ivyr_value CHECK (value >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO item_value_year_rates (fiscal_year, category, value, per, updated_by)
  SELECT y.fiscal_year, v.category, v.value, v.per, v.updated_by
    FROM non_cash_category_values v
    CROSS JOIN item_value_years y
   WHERE y.fiscal_year IN (2024, 2025, 2026);
