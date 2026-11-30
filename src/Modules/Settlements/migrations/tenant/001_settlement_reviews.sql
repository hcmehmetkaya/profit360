-- Hakediş inceleme geçmişi: fin_transactions üzerindeki her inceleme kararı (değiştirilmez kayıt).
-- Güncel durum fin_transactions.needs_review / review_note / reviewed_by / reviewed_at alanlarında da tutulur.
CREATE TABLE IF NOT EXISTS settlement_reviews (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tx_id BIGINT UNSIGNED NOT NULL,
  resolution VARCHAR(20) NOT NULL,                        -- explained | dispute_opened | ignored
  note VARCHAR(500) NULL,
  user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_sr_tx (tx_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
