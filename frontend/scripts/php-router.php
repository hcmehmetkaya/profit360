<?php
// Yalnız yerel geliştirme / ekran görüntüsü için:
//   php -S 127.0.0.1:8090 -t public frontend/scripts/php-router.php
// public/index.php /app/* altındaki HER isteğe index.html döndürdüğü için PHP yerleşik sunucusunda
// derlenmiş varlıklar (public/app/assets/*) sunulamaz. Bu yönlendirici Apache .htaccess davranışını taklit eder:
// var olan statik dosya → doğrudan; diğer her şey → public/index.php.
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$root = realpath(__DIR__ . '/../../public');
$file = realpath($root . $path);
if ($file && str_starts_with($file, $root) && is_file($file) && !str_ends_with($file, '.php')) return false;
require $root . '/index.php';
