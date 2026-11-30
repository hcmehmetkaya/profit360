<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
\Profit360\Core\App::get();
