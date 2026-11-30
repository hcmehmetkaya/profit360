-- Ürünler ve TARİHSEL maliyetler. Sipariş maliyeti, sipariş tarihindeki geçerli maliyet sürümünden alınır.
CREATE TABLE IF NOT EXISTS products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sku VARCHAR(120) NULL,
  barcode VARCHAR(120) NULL,
  name VARCHAR(400) NOT NULL,
  brand VARCHAR(160) NULL,
  category VARCHAR(200) NULL,
  vat_bp INT NOT NULL DEFAULT 2000,
  desi INT NULL,                                          -- desi × 100
  is_manufactured TINYINT(1) NOT NULL DEFAULT 0,
  image_url VARCHAR(500) NULL,
  kobifix_product_id VARCHAR(64) NULL,                    -- Integrated Mode eşleşmesi
  active TINYINT(1) NOT NULL DEFAULT 1,
  current_cost BIGINT NULL,                               -- denormalize: bugünkü geçerli birim maliyet (KDV hariç) — listeleme için
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_products_sku (sku),
  KEY ix_products_barcode (barcode),
  KEY ix_products_brand (brand),
  KEY ix_products_category (category),
  KEY ix_products_kfx (kobifix_product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pazaryeri ürün kimlikleri → ürün (SKU / barkod eşleştirme)
CREATE TABLE IF NOT EXISTS product_listings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NULL,
  store_id INT UNSIGNED NOT NULL,
  external_id VARCHAR(120) NULL,                          -- pazaryeri ürün/listing kimliği
  sku VARCHAR(120) NULL,
  barcode VARCHAR(120) NULL,
  title VARCHAR(400) NULL,
  list_price BIGINT NULL,                                 -- KDV dahil güncel satış fiyatı
  commission_bp INT NULL,                                 -- ürün/kategori komisyon oranı (biliniyorsa)
  match_method VARCHAR(12) NULL,                          -- sku | barcode | manual | kobifix
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_listing (store_id, barcode, sku),
  KEY ix_listing_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Maliyet sürümleri: DEĞİŞMEZ kayıtlar. Yeni maliyet = yeni satır (valid_from). Geçmişe dönük düzeltme = is_correction=1 + gerekçe + yeniden hesap.
CREATE TABLE IF NOT EXISTS cost_versions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  valid_from DATETIME NOT NULL,
  purchase BIGINT NOT NULL DEFAULT 0,                     -- alış maliyeti (al-sat)
  raw_material BIGINT NOT NULL DEFAULT 0,                 -- hammadde
  labor BIGINT NOT NULL DEFAULT 0,                        -- üretim işçiliği
  energy BIGINT NOT NULL DEFAULT 0,
  packaging BIGINT NOT NULL DEFAULT 0,
  waste BIGINT NOT NULL DEFAULT 0,                        -- fire
  freight BIGINT NOT NULL DEFAULT 0,                      -- nakliye
  customs BIGINT NOT NULL DEFAULT 0,                      -- gümrük
  overhead BIGINT NOT NULL DEFAULT 0,                     -- ek üretim giderleri
  total BIGINT NOT NULL,                                  -- birim maliyet, KDV hariç (bileşenlerin toplamı)
  currency CHAR(3) NOT NULL DEFAULT 'TRY',
  source VARCHAR(16) NOT NULL,                            -- manual | import | bulk | percent | kobifix
  import_id INT UNSIGNED NULL,
  is_correction TINYINT(1) NOT NULL DEFAULT 0,
  reason VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_cv (product_id, valid_from, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
