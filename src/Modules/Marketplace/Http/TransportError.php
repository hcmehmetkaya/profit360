<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Http;

/** Ağ düzeyi hata (bağlantı, zaman aşımı). Mesajda kimlik bilgisi bulunmaz. */
final class TransportError extends \RuntimeException {}
