-- Ödeme akışı genişletmesi: ödeme amacı (yeni / yenileme / yükseltme), onay zamanı, müşteri IP'si; kupon kullanım kayıtları; iyzico bayrağı.
-- KART BİLGİSİ HİÇBİR TABLODA TUTULMAZ (PayTR iFrame kart verisini kendi sayfasında alır).
ALTER TABLE payments
  ADD COLUMN purpose VARCHAR(16) NOT NULL DEFAULT 'subscribe' AFTER billing_period,
  ADD COLUMN approved_at DATETIME NULL AFTER approved_by,
  ADD COLUMN user_ip VARCHAR(64) NULL AFTER raw;

-- Kupon kullanımı: ödeme oluşturulurken rezerve edilir (sayaç atomik artar), ödeme başarısız/iptal olursa satır silinir ve sayaç geri alınır.
-- Bir firma aynı kuponu yalnız bir kez kullanabilir.
CREATE TABLE IF NOT EXISTS coupon_redemptions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  coupon_code VARCHAR(40) NOT NULL,
  company_id INT UNSIGNED NOT NULL,
  payment_id INT UNSIGNED NOT NULL,
  status VARCHAR(10) NOT NULL,                            -- reserved | redeemed
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_cr (coupon_code, company_id),
  UNIQUE KEY uq_cr_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO feature_flags (k, enabled, rule, description, updated_at) VALUES
('billing_iyzico', 0, NULL, 'iyzico abonelik (tekrarlayan ödeme) sağlayıcısı: kimlik bilgisi ve tekrarlayan ödeme akışı doğrulanana kadar KAPALI', NOW())
