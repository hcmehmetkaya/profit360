-- Firma veritabanı: çekirdek tablolar. Tutarlar kuruş BIGINT, oranlar baz puan INT.
CREATE TABLE IF NOT EXISTS tenant_settings (
  k VARCHAR(64) PRIMARY KEY,
  v JSON NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS outbox (
  id CHAR(32) PRIMARY KEY,
  event VARCHAR(80) NOT NULL,
  payload JSON NOT NULL,
  dedupe_key VARCHAR(160) NULL,
  status VARCHAR(12) NOT NULL,                            -- pending | processing | done | dead
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  UNIQUE KEY uq_outbox_dedupe (dedupe_key),
  KEY ix_outbox (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Excel / CSV / manuel aktarım kayıtları (ham dosya storage/uploads altında, satır hataları burada)
CREATE TABLE IF NOT EXISTS imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind VARCHAR(30) NOT NULL,                              -- costs | products | orders | transactions | expenses | ad_spends
  store_id INT UNSIGNED NULL,
  filename VARCHAR(255) NOT NULL,
  file_hash CHAR(64) NOT NULL,
  status VARCHAR(12) NOT NULL,                            -- uploaded | previewed | processing | done | failed
  mapping JSON NULL,
  stats JSON NULL,                                        -- {"rows":..,"created":..,"updated":..,"skipped":..,"errors":..}
  errors JSON NULL,                                       -- ilk 500 satır hatası
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  KEY ix_imports (kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS exports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report VARCHAR(60) NOT NULL,
  format VARCHAR(8) NOT NULL,                             -- csv | xlsx | pdf
  params JSON NULL,
  status VARCHAR(12) NOT NULL,                            -- queued | running | done | failed
  file_path VARCHAR(255) NULL,
  rows_count INT NULL,
  error VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  expires_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Firma içi değişiklik geçmişi (maliyet, kural, kayıt düzeltmeleri) — platform audit_log'un firma verisi tarafı
CREATE TABLE IF NOT EXISTS change_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  entity VARCHAR(40) NOT NULL,
  entity_id VARCHAR(64) NOT NULL,
  action VARCHAR(40) NOT NULL,
  before_data JSON NULL,
  after_data JSON NULL,
  reason VARCHAR(500) NULL,
  user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_cl (entity, entity_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
