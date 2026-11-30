-- Hesaplanan kârlılık. Her hesap yeni sürüm satırıdır (is_current); eski sürümler denetim için kalır.
CREATE TABLE IF NOT EXISTS order_profit (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  calc_version INT NOT NULL,
  is_current TINYINT(1) NOT NULL DEFAULT 1,
  engine_version VARCHAR(16) NOT NULL,
  input_hash CHAR(64) NOT NULL,                           -- aynı girdi → yeniden yazılmaz (mükerrer hesap önleme)
  status VARCHAR(12) NOT NULL,                            -- ESTIMATED | FINALIZED | RECONCILED | INCOMPLETE
  order_date DATETIME NOT NULL,
  store_id INT UNSIGNED NOT NULL,
  gross_sales BIGINT NOT NULL, seller_discount BIGINT NOT NULL, marketplace_discount BIGINT NOT NULL,
  sales_incl_vat BIGINT NOT NULL, output_vat BIGINT NOT NULL, net_sales BIGINT NOT NULL,
  product_cost BIGINT NULL, commission BIGINT NOT NULL, shipping BIGINT NOT NULL, service_fee BIGINT NOT NULL,
  packaging BIGINT NOT NULL, return_cost BIGINT NOT NULL, ad_cost BIGINT NOT NULL, other_direct BIGINT NOT NULL,
  total_cost BIGINT NULL, contribution_profit BIGINT NULL, contribution_margin_bp INT NULL,
  withholding BIGINT NOT NULL, expected_payout BIGINT NOT NULL, paid_amount BIGINT NOT NULL,
  units_sold INT NOT NULL, units_returned INT NOT NULL, units_cancelled INT NOT NULL,
  missing JSON NULL, flags JSON NULL, trace JSON NULL, line_results JSON NULL,
  reason VARCHAR(60) NULL,                                -- sync | cost_change | rule_change | manual | correction
  computed_at DATETIME NOT NULL,
  KEY ix_op_current (order_id, is_current),
  KEY ix_op_date (is_current, order_date),
  KEY ix_op_status (is_current, status),
  KEY ix_op_store (is_current, store_id, order_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Kalem seviyesi güncel sonuçlar (ürün kârlılığı raporları için düz tablo)
CREATE TABLE IF NOT EXISTS order_line_profit (
  order_line_id BIGINT UNSIGNED PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  store_id INT UNSIGNED NOT NULL,
  order_date DATETIME NOT NULL,
  status VARCHAR(12) NOT NULL,
  qty INT NOT NULL, kept_qty INT NOT NULL, returned_qty INT NOT NULL, cancelled_qty INT NOT NULL,
  sales_incl_vat BIGINT NOT NULL, net_sales BIGINT NOT NULL,
  unit_cost BIGINT NULL, cost_version_id INT UNSIGNED NULL,
  product_cost BIGINT NULL, commission BIGINT NOT NULL, shipping BIGINT NOT NULL, service_fee BIGINT NOT NULL,
  packaging BIGINT NOT NULL, return_cost BIGINT NOT NULL, ad_cost BIGINT NOT NULL, other_direct BIGINT NOT NULL,
  total_cost BIGINT NULL, contribution_profit BIGINT NULL, contribution_margin_bp INT NULL,
  KEY ix_olp_product (product_id, order_date),
  KEY ix_olp_date (order_date),
  KEY ix_olp_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Günlük özet (mağaza × gün): dashboard ve raporların hızlı kaynağı. Yeniden hesapta ilgili gün silinip yazılır.
CREATE TABLE IF NOT EXISTS daily_summary (
  day DATE NOT NULL,
  store_id INT UNSIGNED NOT NULL,
  orders INT NOT NULL, incomplete_orders INT NOT NULL, loss_orders INT NOT NULL,
  units_sold INT NOT NULL, units_returned INT NOT NULL,
  gross_sales BIGINT NOT NULL, sales_incl_vat BIGINT NOT NULL, net_sales BIGINT NOT NULL, complete_net_sales BIGINT NOT NULL,
  product_cost BIGINT NOT NULL, commission BIGINT NOT NULL, shipping BIGINT NOT NULL, service_fee BIGINT NOT NULL,
  packaging BIGINT NOT NULL, return_cost BIGINT NOT NULL, ad_cost BIGINT NOT NULL, other_direct BIGINT NOT NULL,
  contribution_profit BIGINT NOT NULL, withholding BIGINT NOT NULL, expected_payout BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (day, store_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
