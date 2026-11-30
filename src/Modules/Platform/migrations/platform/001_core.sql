-- PROFIT360 merkezi (platform) veritabanı. Finansal veri BURADA TUTULMAZ; her firmanın kendi veritabanı vardır.
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  name VARCHAR(160) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  email_verified_at DATETIME NULL,
  is_superadmin TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(16) NOT NULL DEFAULT 'active',          -- active | disabled | deleted
  locale VARCHAR(8) NOT NULL DEFAULT 'tr',
  failed_logins INT NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login_at DATETIME NULL,
  last_login_ip VARCHAR(64) NULL,
  kobifix_ref VARCHAR(190) NULL,                          -- Integrated Mode: KOBIFIX360 kullanıcı kimliği (tenant:email)
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_kobifix (kobifix_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS companies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(60) NOT NULL,
  name VARCHAR(200) NOT NULL,
  legal_name VARCHAR(250) NULL,
  tax_office VARCHAR(120) NULL,
  tax_no VARCHAR(11) NULL,
  phone VARCHAR(30) NULL,
  city VARCHAR(80) NULL,
  sector VARCHAR(40) NULL,                                -- trade (al-sat) | manufacturer (üretici) | mixed
  currency CHAR(3) NOT NULL DEFAULT 'TRY',
  db_name VARCHAR(64) NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'active',           -- active | suspended | deleted
  is_demo TINYINT(1) NOT NULL DEFAULT 0,
  mode VARCHAR(16) NOT NULL DEFAULT 'standalone',         -- standalone | integrated
  kobifix_tenant VARCHAR(60) NULL,
  onboarding JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_companies_slug (slug),
  KEY ix_companies_status (status),
  UNIQUE KEY uq_companies_kobifix (kobifix_tenant)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS memberships (
  user_id INT UNSIGNED NOT NULL,
  company_id INT UNSIGNED NOT NULL,
  role VARCHAR(20) NOT NULL,                              -- owner | admin | finance | operator | viewer
  created_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, company_id),
  KEY ix_m_company (company_id),
  CONSTRAINT fk_m_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_m_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invitations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  role VARCHAR(20) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  invited_by INT UNSIGNED NULL,
  expires_at DATETIME NOT NULL,
  accepted_at DATETIME NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_inv_token (token_hash),
  KEY ix_inv_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  kind VARCHAR(16) NOT NULL,                              -- verify | reset
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_tok (token_hash),
  KEY ix_tok_user (user_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  actor_type VARCHAR(16) NOT NULL,                        -- user | superadmin | system | integration
  action VARCHAR(80) NOT NULL,
  target VARCHAR(190) NULL,
  detail JSON NULL,
  ip VARCHAR(64) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_audit_company (company_id, created_at),
  KEY ix_audit_action (action, created_at),
  KEY ix_audit_actor (actor_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_limits (
  k CHAR(40) NOT NULL,
  window_start INT UNSIGNED NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (k, window_start)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NULL,
  type VARCHAR(80) NOT NULL,
  payload JSON NULL,
  status VARCHAR(12) NOT NULL,                            -- queued | running | done | dead
  attempts INT NOT NULL DEFAULT 0,
  max_attempts INT NOT NULL DEFAULT 5,
  run_at DATETIME NOT NULL,
  locked_at DATETIME NULL,
  locked_by VARCHAR(64) NULL,
  unique_key VARCHAR(160) NULL,
  last_error TEXT NULL,
  result JSON NULL,
  created_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  UNIQUE KEY uq_jobs_unique (unique_key),
  KEY ix_jobs_pick (status, run_at),
  KEY ix_jobs_company (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS feature_flags (
  k VARCHAR(64) PRIMARY KEY,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  rule JSON NULL,                                         -- {"companies":[1,2],"plans":["pro"]}
  description VARCHAR(300) NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS system_settings (
  k VARCHAR(64) PRIMARY KEY,
  v TEXT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS integration_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  store_id INT UNSIGNED NULL,
  marketplace VARCHAR(30) NULL,
  level VARCHAR(10) NOT NULL,                             -- info | warning | error
  code VARCHAR(60) NOT NULL,
  message VARCHAR(1000) NOT NULL,                         -- hassas veri temizlenmiş
  created_at DATETIME NOT NULL,
  KEY ix_ie_company (company_id, created_at),
  KEY ix_ie_level (level, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS support_tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  email VARCHAR(190) NULL,
  subject VARCHAR(200) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'open',             -- open | pending | closed
  priority VARCHAR(10) NOT NULL DEFAULT 'normal',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY ix_st_status (status, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS support_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id INT UNSIGNED NOT NULL,
  author_type VARCHAR(12) NOT NULL,                       -- customer | staff
  author_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_sm_ticket (ticket_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Super Admin'in firma finans verisine erişimi varsayılan olarak KAPALI; firma sahibi süreli destek erişimi verir.
CREATE TABLE IF NOT EXISTS support_access_grants (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  granted_by INT UNSIGNED NOT NULL,
  reason VARCHAR(300) NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY ix_sag (company_id, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS contact_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(30) NULL,
  company VARCHAR(200) NULL,
  message TEXT NOT NULL,
  kind VARCHAR(20) NOT NULL DEFAULT 'contact',            -- contact | enterprise | demo
  ip VARCHAR(64) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mail_outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(190) NOT NULL,
  subject VARCHAR(250) NOT NULL,
  body_html MEDIUMTEXT NOT NULL,
  body_text MEDIUMTEXT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'pending',          -- pending | sent | failed
  attempts INT NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  KEY ix_mail (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
