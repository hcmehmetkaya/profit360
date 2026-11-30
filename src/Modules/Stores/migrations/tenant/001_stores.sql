-- Pazaryeri mağaza bağlantıları. API anahtarları credentials_enc içinde libsodium ile şifreli (Core\Security\Crypto).
CREATE TABLE IF NOT EXISTS stores (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  marketplace VARCHAR(30) NOT NULL,                       -- trendyol | hepsiburada | manual | (sonraki: amazon_tr, n11, pazarama, ciceksepeti, ikas, ideasoft, ticimax, woocommerce, shopify)
  name VARCHAR(160) NOT NULL,
  external_seller_id VARCHAR(80) NULL,
  credentials_enc TEXT NULL,
  credentials_hint VARCHAR(120) NULL,                     -- maskeli gösterim (ör. "abcd••••wxyz")
  rules JSON NULL,                                        -- ProfitEngine kuralları: commission_bp, shipping_estimate, service_fee_estimate, ...
  status VARCHAR(16) NOT NULL DEFAULT 'active',           -- active | paused | auth_failed | disconnected
  is_test_env TINYINT(1) NOT NULL DEFAULT 0,
  sync_cursor JSON NULL,                                  -- adaptör bazlı kaldığı yer
  sync_from DATE NULL,                                    -- ilk aktarımın başlangıç tarihi
  last_sync_at DATETIME NULL,
  last_success_at DATETIME NULL,
  last_error VARCHAR(1000) NULL,
  consecutive_failures INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY ix_stores_mp (marketplace, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  kind VARCHAR(20) NOT NULL,                              -- orders | finance | products | full | test
  trigger_type VARCHAR(12) NOT NULL,                      -- schedule | manual | retry | webhook
  status VARCHAR(12) NOT NULL,                            -- running | success | partial | failed
  window_from DATETIME NULL,
  window_to DATETIME NULL,
  stats JSON NULL,                                        -- {"orders_new":..,"orders_updated":..,"tx_new":..,"duplicates_skipped":..,"api_calls":..}
  error VARCHAR(1000) NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  KEY ix_sr (store_id, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ham API yanıtları: finansal hesapların geriye dönük incelenebilmesi için değiştirilmeden saklanır.
CREATE TABLE IF NOT EXISTS raw_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  source VARCHAR(40) NOT NULL,                            -- trendyol.order | trendyol.settlement | trendyol.otherfinancial | hepsiburada.order | hepsiburada.transaction | import.csv
  external_id VARCHAR(120) NOT NULL,
  payload_hash CHAR(64) NOT NULL,
  payload JSON NOT NULL,
  first_seen_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL,
  UNIQUE KEY uq_raw (store_id, source, external_id, payload_hash),
  KEY ix_raw_ext (store_id, source, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
