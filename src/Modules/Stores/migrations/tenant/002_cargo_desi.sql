-- Stores modülünde: raw_records (Stores 001) oluşturulduktan SONRA çalışmalı (yeni firmada geçişler alfabetik modül sırasıyla çalışır).
-- Kargo desisi (Trendyol cargoDeci): faturası gelmemiş siparişte kargo, aynı desideki gerçek kargo bedellerinden tahmin edilir.
ALTER TABLE orders ADD COLUMN cargo_desi INT NULL;
UPDATE orders o JOIN raw_records r ON r.store_id=o.store_id AND r.source='trendyol.order' AND r.external_id=o.external_key
  SET o.cargo_desi = CEIL(CAST(JSON_UNQUOTE(JSON_EXTRACT(r.payload, '$.cargoDeci')) AS DECIMAL(10,2)))
  WHERE JSON_EXTRACT(r.payload, '$.cargoDeci') IS NOT NULL AND CAST(JSON_UNQUOTE(JSON_EXTRACT(r.payload, '$.cargoDeci')) AS DECIMAL(10,2)) > 0
;
-- Kargo faturası kalemlerinin desisi (öğrenilmiş kargo tahmini için)
ALTER TABLE fin_transactions ADD COLUMN cargo_desi INT NULL;
ALTER TABLE fin_transactions ADD INDEX ix_fin_cargo (source, type, cargo_desi, tx_date);
UPDATE fin_transactions f JOIN raw_records r ON r.store_id=f.store_id AND r.source='trendyol.cargo_item' AND r.id=f.raw_record_id
  SET f.cargo_desi = CEIL(CAST(JSON_UNQUOTE(JSON_EXTRACT(r.payload, '$.desi')) AS DECIMAL(10,2)))
  WHERE f.source='trendyol.cargo_item' AND JSON_EXTRACT(r.payload, '$.desi') IS NOT NULL
