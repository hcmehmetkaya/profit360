-- Trendyol Ürün Buybox Kontrol Servisi sonuçları (barkod başına son durum). Salt okunur veri; pazaryerinde hiçbir şey değiştirilmez.
CREATE TABLE IF NOT EXISTS buybox_status (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  barcode VARCHAR(120) NOT NULL,
  product_id INT UNSIGNED NULL,
  buybox_order INT NULL,                                  -- 1 = buybox sizde
  buybox_price BIGINT NULL,                               -- KDV dahil, kuruş
  second_price BIGINT NULL,
  third_price BIGINT NULL,
  has_multiple_seller TINYINT(1) NULL,
  checked_at DATETIME NOT NULL,
  raw JSON NULL,
  UNIQUE KEY uq_buybox (store_id, barcode),
  KEY ix_buybox_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
