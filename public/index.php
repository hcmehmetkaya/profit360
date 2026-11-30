<?php
// PROFIT360 ön denetleyici. Belge kökü = public/. /api/* → JSON API ; /app/* → panel (SPA) ; diğerleri → satış sitesi.
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use Profit360\Core\App;
use Profit360\Core\Http\Request;

if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) return false;   // geliştirme sunucusu: statik dosyalar
$path = '/' . trim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if ($path === '/app' || str_starts_with($path, '/app/')) {
    $index = __DIR__ . '/app/index.html';
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; script-src 'self'; connect-src 'self'; frame-src https://www.paytr.com; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if (is_file($index)) { readfile($index); exit; }
    http_response_code(503); echo 'Panel derlenmemiş: cd frontend && npm ci && npm run build'; exit;
}
App::get()->handle(Request::fromGlobals())->send();
