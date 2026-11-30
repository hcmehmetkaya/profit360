<?php
// Kopyalayın: cp config/config.example.php config/config.php — bu dosya git'e girmez.
// app_key üretmek için: php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
return [
    'env' => 'production',                       // production | staging | development
    'app_url' => 'https://app.profit360.example',
    'app_key' => 'BURAYA_BASE64_32_BAYT',         // KAYBETMEYİN: pazaryeri anahtarları bununla şifrelenir
    'db' => [
        'host' => '127.0.0.1', 'port' => 3306,
        'user' => 'p360', 'pass' => 'GUCLU_SIFRE',   // CREATE DATABASE yetkisi gerekir (firma başına veritabanı)
        'platform' => 'p360_platform', 'tenant_prefix' => 'p360_t_',
    ],
    'session' => ['secure' => true],
    'mail' => ['driver' => 'smtp', 'from' => 'no-reply@ornek.com', 'from_name' => 'KOBIFIX PROFIT360',
        'smtp' => ['host' => 'smtp.ornek.com', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => '']],
    'billing' => ['trial_days' => 14, 'providers' => ['manual'], 'bank_info' => "Banka: ...\nIBAN: TR..\nAlıcı: ..."],
    'trusted_proxies' => [],
];
