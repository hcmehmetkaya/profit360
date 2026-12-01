-- Tarife döneminin geçerlilik aralığı (Excel'deki "29 Kasım 08.00-3 Aralık 07.59" metninden); süresi dolunca uyarı için.
ALTER TABLE promo_imports ADD COLUMN valid_from DATETIME NULL, ADD COLUMN valid_until DATETIME NULL
