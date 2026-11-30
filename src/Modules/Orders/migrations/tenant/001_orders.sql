-- Normalize siparişler. Bir pazaryeri paketi = bir sipariş kaydı (Trendyol shipmentPackageId, Hepsiburada packageNumber).
CREATE TABLE IF NOT EXISTS orders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  store_id INT UNSIGNED NOT NULL,
  marketplace VARCHAR(30) NOT NULL,
  external_key VARCHAR(120) NOT NULL,                     -- mükerrer önleme anahtarı (paket kimliği)
  order_number VARCHAR(80) NOT NULL,
  order_date DATETIME NOT NULL,
  status VARCHAR(24) NOT NULL,                            -- CREATED | PROCESSING | SHIPPED | DELIVERED | CANCELLED | RETURNED | PARTIALLY_RETURNED | UNDELIVERED
  raw_status VARCHAR(60) NULL,
  currency CHAR(3) NOT NULL DEFAULT 'TRY',
  package_count INT NOT NULL DEFAULT 1,
  customer_city VARCHAR(80) NULL,                         -- KVKK: ad/adres/telefon SAKLANMAZ (kârlılık için gerekmez)
  cargo_provider VARCHAR(80) NULL,
  delivered_at DATETIME NULL,
  is_demo TINYINT(1) NOT NULL DEFAULT 0,
  source VARCHAR(12) NOT NULL DEFAULT 'api',              -- api | import | manual | kobifix
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_orders_ext (store_id, external_key),
  KEY ix_orders_date (order_date),
  KEY ix_orders_number (order_number),
  KEY ix_orders_store_date (store_id, order_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_lines (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  external_line_id VARCHAR(120) NOT NULL,
  product_id INT UNSIGNED NULL,
  sku VARCHAR(120) NULL,
  barcode VARCHAR(120) NULL,
  name VARCHAR(400) NULL,
  qty INT NOT NULL,
  unit_price BIGINT NOT NULL,                             -- KDV dahil birim liste fiyatı
  seller_discount BIGINT NOT NULL DEFAULT 0,              -- satır toplamı, KDV dahil, satıcının karşıladığı (kupon dahil)
  marketplace_discount BIGINT NOT NULL DEFAULT 0,         -- pazaryerinin karşıladığı
  vat_bp INT NOT NULL DEFAULT 2000,
  commission_bp INT NULL,                                 -- pazaryerinin bildirdiği oran (varsa)
  cancelled_qty INT NOT NULL DEFAULT 0,
  returned_qty INT NOT NULL DEFAULT 0,
  return_resellable TINYINT(1) NULL,                      -- NULL = firma varsayılanı
  raw_status VARCHAR(60) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_lines (order_id, external_line_id),
  KEY ix_lines_product (product_id),
  KEY ix_lines_barcode (barcode),
  KEY ix_lines_sku (sku),
  CONSTRAINT fk_lines_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
