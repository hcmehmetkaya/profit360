-- Trendyol promosyon / komisyon tarifesi Excel'lerinden içe aktarılan veriler (analiz içindir; pazaryerinde hiçbir şey değiştirilmez).
CREATE TABLE IF NOT EXISTS promo_imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  kind VARCHAR(30) NOT NULL,                              -- commission_tariff
  file_name VARCHAR(255) NULL,
  rows_total INT NOT NULL DEFAULT 0,
  rows_matched INT NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_promo_imports (store_id, kind, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS promo_tariff_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  import_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  barcode VARCHAR(120) NULL,
  seller_sku VARCHAR(120) NULL,
  model_code VARCHAR(120) NULL,
  name VARCHAR(400) NULL,
  category VARCHAR(200) NULL,
  brand VARCHAR(200) NULL,
  stock INT NULL,
  current_tsf BIGINT NULL,                                -- Trendyol satış fiyatı (KDV dahil, kuruş)
  customer_price BIGINT NULL,                             -- komisyona esas fiyat = müşterinin gördüğü fiyat
  current_commission_bp INT NULL,
  promotions TEXT NULL,
  tariffs JSON NOT NULL,                                  -- [{label, tiers:[{n, min, max, commission_bp}]}]
  created_at DATETIME NOT NULL,
  KEY ix_pti_import (import_id),
  KEY ix_pti_product (product_id),
  CONSTRAINT fk_pti_import FOREIGN KEY (import_id) REFERENCES promo_imports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
