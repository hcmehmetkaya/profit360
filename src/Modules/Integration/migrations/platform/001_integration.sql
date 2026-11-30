-- KOBIFIX360 Integrated Mode: firma başına HMAC anahtarları, tekrar (replay) önleme, tek kullanımlık SSO biletleri.
CREATE TABLE IF NOT EXISTS integration_keys (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  key_id VARCHAR(40) NOT NULL,                            -- açık kimlik (X-P360-Key-Id)
  secret_enc TEXT NOT NULL,                               -- Crypto::encrypt (libsodium); düz metin ASLA saklanmaz
  prev_secret_enc TEXT NULL,                              -- rotasyon sonrası geçiş süresince geçerli önceki sır
  prev_valid_until DATETIME NULL,
  label VARCHAR(120) NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'active',           -- active | revoked
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  rotated_at DATETIME NULL,
  revoked_at DATETIME NULL,
  last_used_at DATETIME NULL,
  UNIQUE KEY uq_ik_key (key_id),
  KEY ix_ik_company (company_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS integration_nonces (
  key_id VARCHAR(40) NOT NULL,
  nonce VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (key_id, nonce),
  KEY ix_in_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS integration_sso_tickets (
  token_hash CHAR(64) PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  company_id INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY ix_sso_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
