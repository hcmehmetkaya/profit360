-- Aktarım dosyası meta verisi: sunucuda rastgele adla saklanan dosya (storage/uploads/<firma>/<stored_name>), kullanıcının dosya adı ve commit seçenekleri.
ALTER TABLE imports
  ADD COLUMN stored_name VARCHAR(80) NULL AFTER filename,
  ADD COLUMN file_ext VARCHAR(8) NULL AFTER stored_name,
  ADD COLUMN file_size INT UNSIGNED NULL AFTER file_ext,
  ADD COLUMN options JSON NULL AFTER mapping,
  ADD COLUMN job_id BIGINT UNSIGNED NULL AFTER options,
  ADD COLUMN error VARCHAR(500) NULL AFTER errors
