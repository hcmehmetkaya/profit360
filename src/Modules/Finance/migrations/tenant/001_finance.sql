-- Normalize finansal hareketler (hakediş, kesinti, ödeme). Ham veri raw_records'ta. Tür sözlüğü: ProfitEngine\TxType.
CREATE TABLE IF NOT EXISTS fin_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  source VARCHAR(40) NOT NULL,                            -- trendyol.settlement | trendyol.otherfinancial | hepsiburada.transaction | import | manual
  external_id VARCHAR(160) NOT NULL,                      -- mükerrer önleme: (store_id, source, external_id, type) benzersiz
  type VARCHAR(24) NOT NULL,                              -- TxType
  raw_type VARCHAR(80) NULL,
  amount BIGINT NOT NULL,                                 -- satıcı açısından işaretli: + alacak, − kesinti
  vat_included TINYINT(1) NOT NULL DEFAULT 1,
  vat_bp INT NOT NULL DEFAULT 2000,
  order_number VARCHAR(80) NULL,
  order_id BIGINT UNSIGNED NULL,                          -- eşleşen sipariş (eşleştirme sonrası)
  barcode VARCHAR(120) NULL,
  description VARCHAR(500) NULL,
  tx_date DATETIME NOT NULL,
  due_date DATE NULL,                                     -- beklenen ödeme (vade) tarihi
  payment_date DATE NULL,                                 -- gerçekleşen ödeme tarihi
  payment_ref VARCHAR(80) NULL,                           -- ödeme emri / hakediş no
  is_paid TINYINT(1) NOT NULL DEFAULT 0,
  needs_review TINYINT(1) NOT NULL DEFAULT 0,             -- sınıflandırılamadı / açıklanamayan kesinti
  review_note VARCHAR(500) NULL,
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  raw_record_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_fin (store_id, source, external_id, type),
  KEY ix_fin_order (order_id),
  KEY ix_fin_ordernum (store_id, order_number),
  KEY ix_fin_date (tx_date),
  KEY ix_fin_due (due_date, is_paid),
  KEY ix_fin_review (needs_review),
  KEY ix_fin_payref (payment_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Pazaryerinden gelen ödemeler (hakediş ödemeleri) — mutabakat merkezi
CREATE TABLE IF NOT EXISTS payouts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  payment_ref VARCHAR(80) NOT NULL,
  payment_date DATE NOT NULL,
  amount BIGINT NOT NULL,                                 -- banka hesabına geçen tutar
  expected_amount BIGINT NULL,                            -- bu ödemeye bağlı hareketlerin toplamı
  status VARCHAR(16) NOT NULL DEFAULT 'unmatched',        -- matched | difference | unmatched
  difference BIGINT NULL,
  note VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_payout (store_id, payment_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
