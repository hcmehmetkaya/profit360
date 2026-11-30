<?php
// SALT-OKUNUR keşif: Trendyol gerçek kargo bedelleri hangi kayıtlarda / uç noktada? (resmî doküman bu ortamdan okunamadığı için)
//   php bin/probe-trendyol-cargo.php <firma-kodu>
// Hiçbir şey YAZMAZ. API anahtarı yazdırılmaz. Yanıtlardan yalnız YAPI (alan adları) ve ilk kaydın sayısal/metinsel örneği gösterilir;
// kişisel veri alanları (ad, adres, telefon, e-posta, kimlik) maskelenir.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;

$slug = $argv[1] ?? '';
$c = Database::platform()->one("SELECT * FROM companies WHERE slug=? AND status<>'deleted'", [$slug]) ?? exit("Firma bulunamadı: $slug\n");
Tenant::set($c); $db = Database::tenant();
$st = $db->one("SELECT * FROM stores WHERE marketplace='trendyol' AND deleted_at IS NULL ORDER BY id LIMIT 1") ?? exit("Trendyol mağazası yok.\n");
$cr = Crypto::decryptJson($st['credentials_enc']); $sid = preg_replace('/\D/', '', (string)($cr['seller_id'] ?? ''));
$base = rtrim((string)Config::get('marketplace.trendyol_base', 'https://apigw.trendyol.com'), '/');

function mask(mixed $v, string $k = ''): mixed {
    if (preg_match('/name|address|phone|mail|identity|tckn|tax|city|district|customer/i', $k)) return '[maske]';
    if (is_array($v)) { $o = []; foreach ($v as $kk => $x) $o[$kk] = mask($x, (string)$kk); return $o; }
    return $v;
}
function shape(mixed $v, int $d = 0): string {
    if (!is_array($v)) return gettype($v);
    if (array_is_list($v)) return $v ? '[' . shape($v[0], $d + 1) . ' ×' . count($v) . ']' : '[]';
    if ($d > 3) return '{…}';
    return '{' . implode(', ', array_map(fn($k) => "$k:" . shape($v[$k], $d + 1), array_keys($v))) . '}';
}
function get(string $url, array $cr, string $sid): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['Accept: application/json',
        'Authorization: Basic ' . base64_encode($cr['api_key'] . ':' . $cr['api_secret']), "User-Agent: $sid - SelfIntegration"]]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode((string)$raw, true), mb_substr(trim(strip_tags((string)$raw)), 0, 160)];
}

echo "== 1) Kayıtlı kesinti / kargo hareketleri (son 60 gün) ==\n";
foreach ($db->all("SELECT raw_type, type, LEFT(COALESCE(description,''),60) d, COUNT(*) n, SUM(order_number IS NOT NULL AND order_number<>'') with_order, MIN(external_id) sample_id
    FROM fin_transactions WHERE store_id=? AND tx_date > NOW() - INTERVAL 60 DAY AND type NOT IN ('SALE','COMMISSION','DISCOUNT','COUPON','PAYMENT','WITHHOLDING','RETURN')
    GROUP BY raw_type, type, d ORDER BY n DESC LIMIT 25", [$st['id']]) as $r)
    echo "  {$r['n']}× tür={$r['raw_type']}→{$r['type']} | sipariş no dolu: {$r['with_order']} | \"{$r['d']}\" | örnek id: {$r['sample_id']}\n";

$serials = array_column($db->all("SELECT DISTINCT external_id FROM fin_transactions WHERE store_id=? AND (description LIKE '%argo%' OR raw_type LIKE '%argo%') ORDER BY tx_date DESC LIMIT 2", [$st['id']]), 'external_id');
echo "\n== 2) Aday kargo faturası uç noktaları (fatura no: " . (implode(', ', $serials) ?: 'bulunamadı') . ") ==\n";
// Kargo faturası numaraları: "Kargo Fatura" etiketli kesinti hareketlerinin kimliği (önceki deneme 400 döndü → uç nokta var, parametre doğrulanmalı)
$serials = array_column($db->all("SELECT external_id FROM fin_transactions WHERE store_id=? AND raw_type IN ('Kargo Fatura','Kargo Faturası') ORDER BY tx_date DESC LIMIT 2", [$st['id']]), 'external_id') ?: $serials;
echo "   kargo faturası numaraları: " . (implode(', ', $serials) ?: 'yok') . "\n";
$cands = [];
foreach ($serials as $s) {
    $p = "/integration/finance/che/sellers/$sid/cargo-invoice/" . rawurlencode($s) . "/items";
    $cands[] = $p;                               // parametresiz
    $cands[] = "$p?page=0&size=50";
    $cands[] = "$p?page=1&size=50";
}
foreach ($cands as $p) {
    [$code, $j, $txt] = get($base . $p, $cr, $sid);
    echo "\n  GET " . str_replace($sid, '{sellerId}', $p) . " → HTTP $code\n";
    if (is_array($j)) {
        echo "    yapı: " . shape($j) . "\n";
        if ($code >= 400) echo "    hata: " . mb_substr(json_encode(mask($j['errors'] ?? $j['message'] ?? $j), JSON_UNESCAPED_UNICODE), 0, 400) . "\n";
        $first = $j['content'][0] ?? (array_is_list($j) ? ($j[0] ?? null) : null);
        if ($first) echo "    ilk kayıt: " . json_encode(mask($first), JSON_UNESCAPED_UNICODE) . "\n";
    } else echo "    yanıt: $txt\n";
}
echo "\nBitti. Bu çıktıyı (API anahtarı içermez) geliştiriciye iletin.\n";
