-- Paketler, abonelikler, kuponlar, ödemeler, kullanım sayaçları. Tutarlar kuruş (BIGINT). KART BİLGİSİ HİÇBİR TABLODA TUTULMAZ.
CREATE TABLE IF NOT EXISTS plans (
  code VARCHAR(30) PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  description VARCHAR(400) NULL,
  price_monthly BIGINT NULL,                              -- kuruş, KDV hariç; NULL = özel teklif
  price_yearly BIGINT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'TRY',
  limits JSON NOT NULL,                                   -- {"stores":1,"orders_per_month":1000,"users":2,"companies":1}
  features JSON NOT NULL,                                 -- ["profit","costs","reports_basic",...]
  highlights JSON NULL,                                   -- satış sayfasında gösterilen maddeler
  is_public TINYINT(1) NOT NULL DEFAULT 1,
  is_custom_quote TINYINT(1) NOT NULL DEFAULT 0,
  sort INT NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS subscriptions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  plan_code VARCHAR(30) NOT NULL,
  status VARCHAR(16) NOT NULL,                            -- trialing | active | past_due | cancelled | expired
  billing_period VARCHAR(8) NOT NULL DEFAULT 'monthly',   -- monthly | yearly
  trial_ends_at DATETIME NULL,
  current_period_start DATETIME NULL,
  current_period_end DATETIME NULL,
  cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
  cancelled_at DATETIME NULL,
  pending_plan_code VARCHAR(30) NULL,                     -- dönem sonunda geçilecek (paket düşürme)
  custom_limits JSON NULL,                                -- ENTERPRISE özel limitleri
  provider VARCHAR(16) NOT NULL DEFAULT 'manual',         -- manual | paytr | iyzico
  provider_ref VARCHAR(120) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_sub_company (company_id),
  KEY ix_sub_status (status, current_period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS subscription_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,                              -- trial_started | activated | renewed | upgraded | downgrade_scheduled | cancelled | expired | reactivated
  from_plan VARCHAR(30) NULL,
  to_plan VARCHAR(30) NULL,
  data JSON NULL,
  actor_user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_se_company (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS coupons (
  code VARCHAR(40) PRIMARY KEY,
  kind VARCHAR(10) NOT NULL,                              -- percent | amount
  value BIGINT NOT NULL,                                  -- percent: baz puan ; amount: kuruş
  plan_codes JSON NULL,                                   -- null = tüm paketler
  max_redemptions INT NULL,
  redeemed INT NOT NULL DEFAULT 0,
  valid_until DATETIME NULL,
  first_payment_only TINYINT(1) NOT NULL DEFAULT 1,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  plan_code VARCHAR(30) NOT NULL,
  billing_period VARCHAR(8) NOT NULL,
  amount BIGINT NOT NULL,                                 -- KDV hariç liste tutarı (kuruş)
  discount BIGINT NOT NULL DEFAULT 0,
  vat BIGINT NOT NULL DEFAULT 0,
  total BIGINT NOT NULL,                                  -- tahsil edilecek KDV dahil
  currency CHAR(3) NOT NULL DEFAULT 'TRY',
  coupon_code VARCHAR(40) NULL,
  provider VARCHAR(16) NOT NULL,                          -- manual | paytr | iyzico
  provider_ref VARCHAR(120) NOT NULL,                     -- merchant_oid / havale referansı (benzersiz)
  status VARCHAR(12) NOT NULL,                            -- pending | paid | failed | cancelled | refunded
  is_test TINYINT(1) NOT NULL DEFAULT 0,                  -- test ödemesi ASLA aboneliği aktive etmez
  period_start DATETIME NULL,
  period_end DATETIME NULL,
  paid_at DATETIME NULL,
  approved_by INT UNSIGNED NULL,                          -- manuel ödemede onaylayan super admin
  fail_reason VARCHAR(300) NULL,
  raw JSON NULL,                                          -- sağlayıcı bildirimi (kart verisi içermez)
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_pay_ref (provider, provider_ref),
  KEY ix_pay_company (company_id, created_at),
  KEY ix_pay_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS usage_counters (
  company_id INT UNSIGNED NOT NULL,
  period CHAR(7) NOT NULL,                                -- YYYY-MM
  metric VARCHAR(30) NOT NULL,                            -- orders
  value INT NOT NULL DEFAULT 0,
  PRIMARY KEY (company_id, period, metric)
) ENGINE=InnoDB;

INSERT IGNORE INTO plans (code, name, description, price_monthly, price_yearly, limits, features, highlights, is_public, is_custom_quote, sort, active, updated_at) VALUES
('start', 'START', 'Tek mağazalı satıcılar için temel kârlılık analizi', 39900, NULL,
  '{"stores":1,"orders_per_month":1000,"users":2,"companies":1}',
  '["profit","costs","orders","products","reports_basic","imports","alerts"]',
  '["1 mağaza","Aylık 1.000 sipariş","Temel kârlılık analizi","Maliyet yönetimi"]', 1, 0, 10, 1, NOW()),
('pro', 'PRO', 'Birden fazla mağazası olan büyüyen satıcılar', 79900, NULL,
  '{"stores":3,"orders_per_month":5000,"users":5,"companies":1}',
  '["profit","costs","orders","products","reports_basic","reports_advanced","imports","alerts","pricing","settlements","expenses"]',
  '["3 mağaza","Aylık 5.000 sipariş","Gelişmiş raporlar","Fiyatlandırma motoru","Hakediş analizi"]', 1, 0, 20, 1, NOW()),
('business', 'BUSINESS', 'Üretim yapan ve yüksek hacimli işletmeler', 149900, NULL,
  '{"stores":10,"orders_per_month":20000,"users":15,"companies":1}',
  '["profit","costs","orders","products","reports_basic","reports_advanced","imports","alerts","pricing","settlements","expenses","production_costs","advanced_finance","priority_support"]',
  '["10 mağaza","Aylık 20.000 sipariş","Gelişmiş finansal analiz","Üretim maliyetleri","Öncelikli destek"]', 1, 0, 30, 1, NOW()),
('enterprise', 'ENTERPRISE', 'Özel limitler, çoklu firma ve özel entegrasyonlar', NULL, NULL,
  '{"stores":100,"orders_per_month":250000,"users":100,"companies":10}',
  '["profit","costs","orders","products","reports_basic","reports_advanced","imports","alerts","pricing","settlements","expenses","production_costs","advanced_finance","priority_support","multi_company","custom_integrations"]',
  '["Özelleştirilebilir limitler","Çoklu firma","Özel entegrasyonlar"]', 1, 1, 40, 1, NOW())
