-- İşletme (genel) giderleri ve reklam giderleri.
CREATE TABLE IF NOT EXISTS expense_categories (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  kind VARCHAR(16) NOT NULL DEFAULT 'operating',          -- operating (faaliyet) | financial | other
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_ec (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO expense_categories(name, kind) VALUES
('Personel', 'operating'), ('Kira', 'operating'), ('Muhasebe / mali müşavir', 'operating'), ('Yazılım ve abonelikler', 'operating'),
('Elektrik, su, internet', 'operating'), ('Depo ve lojistik', 'operating'), ('Pazarlama (pazaryeri dışı)', 'operating'), ('Banka ve POS masrafları', 'financial'), ('Diğer', 'other');

CREATE TABLE IF NOT EXISTS expenses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id INT UNSIGNED NOT NULL,
  description VARCHAR(300) NOT NULL,
  expense_date DATE NOT NULL,                             -- gider dönemi bu tarihin ayıdır
  amount BIGINT NOT NULL,                                 -- KDV hariç
  vat_bp INT NOT NULL DEFAULT 0,
  store_id INT UNSIGNED NULL,                             -- NULL = tüm işletme
  recurring VARCHAR(10) NULL,                             -- monthly | NULL
  recurring_parent_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY ix_exp_date (expense_date),
  UNIQUE KEY uq_exp_recur (recurring_parent_id, expense_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Reklam harcaması: gün × mağaza (× ürün). Sipariş kârına satış payına göre dağıtılır.
CREATE TABLE IF NOT EXISTS ad_spends (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NULL,
  product_id INT UNSIGNED NULL,
  spend_date DATE NOT NULL,
  amount BIGINT NOT NULL,                                 -- KDV hariç
  channel VARCHAR(40) NOT NULL DEFAULT 'marketplace',     -- marketplace | google | meta | other
  source VARCHAR(12) NOT NULL DEFAULT 'manual',           -- manual | import | api
  external_id VARCHAR(120) NULL,
  note VARCHAR(300) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_ad (spend_date, store_id),
  UNIQUE KEY uq_ad_ext (source, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
