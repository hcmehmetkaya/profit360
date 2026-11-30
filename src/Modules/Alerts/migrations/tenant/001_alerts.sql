-- Kural tabanlı (deterministik) uyarılar. PROFIT AI için genişleme noktası: alerts.source = 'ai'.
CREATE TABLE IF NOT EXISTS alerts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rule VARCHAR(40) NOT NULL,                              -- loss_product | missing_cost | margin_below_target | commission_changed | shipping_increase | return_rate_high | payout_difference | store_disconnected | sync_failed | subscription_expiring
  severity VARCHAR(10) NOT NULL,                          -- critical | warning | info
  title VARCHAR(200) NOT NULL,
  body VARCHAR(1000) NULL,
  entity VARCHAR(30) NULL,
  entity_id VARCHAR(64) NULL,
  dedupe_key VARCHAR(160) NOT NULL,                       -- aynı sorun için tek açık uyarı
  action_url VARCHAR(300) NULL,
  data JSON NULL,
  source VARCHAR(10) NOT NULL DEFAULT 'rule',
  status VARCHAR(12) NOT NULL DEFAULT 'open',             -- open | read | resolved | dismissed
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  UNIQUE KEY uq_alert (dedupe_key),
  KEY ix_alert_status (status, severity, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
