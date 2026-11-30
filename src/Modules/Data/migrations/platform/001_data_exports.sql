-- KVKK: firma verisinin tamamının dışa aktarımı (zip içinde tablo başına CSV). Dosya 24 saat sonra silinir.
CREATE TABLE IF NOT EXISTS data_exports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  status VARCHAR(12) NOT NULL,                            -- queued | running | done | failed | expired
  file_path VARCHAR(255) NULL,
  size_bytes BIGINT NULL,
  tables_count INT NULL,
  error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  expires_at DATETIME NULL,
  KEY ix_de_company (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
