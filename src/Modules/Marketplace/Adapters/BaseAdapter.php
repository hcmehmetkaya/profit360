<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Adapters;

use Profit360\Core\Log;
use Profit360\Core\Money;
use Profit360\Modules\Marketplace\Dto\FetchResult;
use Profit360\Modules\Marketplace\Http\HttpClient;
use Profit360\Modules\Marketplace\Http\HttpResponse;
use Profit360\Modules\Marketplace\Http\TransportError;
use Profit360\Modules\Marketplace\MarketplaceAdapter;
use Profit360\Modules\Marketplace\MarketplaceError;

/** Ortak yardımcılar: istek + hata sınıflandırma, para çevirimi, KVKK temizliği. */
abstract class BaseAdapter implements MarketplaceAdapter
{
    protected int $calls = 0;

    /** @param array $map MarketplaceMapping::for(code) */
    public function __construct(protected array $cred, protected HttpClient $http, protected array $map, protected string $pacingKey = '', protected array $state = []) {}

    public function capabilities(): array
    {
        $m = $this->map;
        return ['orders' => true, 'finance' => true, 'products' => false,
            'order_lookback_days' => (int)$m['order_lookback_days'], 'order_window_days' => (int)$m['order_window_days'], 'finance_window_days' => (int)$m['finance_window_days'],
            'order_rescan_days' => (int)$m['order_rescan_days'], 'finance_rescan_days' => (int)$m['finance_rescan_days'], 'finance_deep_rescan_days' => (int)$m['finance_deep_rescan_days']];
    }

    public function fetchProducts(?array $cursor): FetchResult { return new FetchResult(); }

    abstract protected function label(): string;

    /** Pazaryerine özgü 401/403 mesajı */
    abstract protected function authMessage(int $status): string;

    protected function send(string $method, string $url, array $headers, array $query = [], ?string $body = null): HttpResponse
    {
        $this->calls++;
        try {
            $res = $this->http->request($method, $url, $headers, $query, $body, ['pacing_key' => $this->pacingKey, 'min_interval_ms' => (int)($this->map['min_interval_ms'] ?? 0)]);
        } catch (TransportError $e) {
            throw new MarketplaceError(MarketplaceError::NETWORK, $this->label() . '’a bağlanılamadı. Biraz sonra yeniden denenecek.');
        }
        if ($res->ok()) return $res;
        if ($res->status === 401 || $res->status === 403) throw new MarketplaceError(MarketplaceError::AUTH, $this->authMessage($res->status), $res->status);
        if ($res->status === 429) throw new MarketplaceError(MarketplaceError::RATE_LIMIT, $this->label() . ' istek sınırı aşıldı; biraz sonra yeniden denenecek.', 429);
        $d = $res->json();
        $msg = $d['errors'][0]['message'] ?? $d['message'] ?? $d['detail'] ?? $d['title'] ?? $d['error'] ?? mb_substr(trim(strip_tags($res->body)), 0, 160);
        $msg = is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_UNICODE);
        $msg = (string)Log::redact(mb_substr((string)$msg, 0, 200));
        Log::warning('marketplace_http_error', ['mp' => $this->code(), 'status' => $res->status, 'path' => (string)parse_url($url, PHP_URL_PATH)]);
        throw new MarketplaceError(MarketplaceError::HTTP, $this->label() . " HTTP {$res->status}: $msg", $res->status);
    }

    protected function result(): FetchResult { $r = new FetchResult(); return $r; }
    protected function takeCalls(): int { $n = $this->calls; $this->calls = 0; return $n; }

    /** Sayı/metin/para nesnesi → kuruş. Geçersiz → 0 (uyarı listesine eklenir). */
    protected function money(mixed $v, array &$warnings = []): int
    {
        if (is_array($v)) $v = $v['amount'] ?? $v['value'] ?? null;
        if ($v === null || $v === '' || is_bool($v)) return 0;
        try { return (int)Money::parse(is_numeric($v) && is_string($v) ? $v : $v); }
        catch (\InvalidArgumentException) { $warnings[] = 'Geçersiz tutar alanı atlandı.'; return 0; }
    }

    /** İlk dolu alan (büyük/küçük harf duyarsız yedekli). */
    protected static function f(array $a, string ...$keys): mixed
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && $a[$k] !== '') return $a[$k];
            foreach ($a as $kk => $v) if (is_string($kk) && strcasecmp($kk, $k) === 0 && $v !== '' && $v !== null) return $v;
        }
        return null;
    }

    protected static function clean(mixed $s, int $len = 400): ?string
    {
        if ($s === null || is_array($s)) return null;
        $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
        return $s === '' ? null : mb_substr($s, 0, $len);
    }

    /** KDV oranı alanları (ayarla açılır): "20" / 20 / 0.2 değil — yüzde değeri beklenir. */
    protected function vatFrom(array $line): ?int
    {
        foreach ((array)($this->map['vat_rate_fields'] ?? []) as $k) {
            $v = self::f($line, (string)$k);
            if ($v !== null && is_numeric($v) && (float)$v >= 0 && (float)$v <= 100) return (int)Money::parseBp((string)$v);
        }
        return null;
    }

    /**
     * KVKK: ham yükte kişisel veri (ad, e-posta, telefon, açık adres, kimlik/vergi no) SAKLANMAZ.
     * Adres nesnelerinde yalnız il/ilçe/ülke kalır; geri kalan yük DEĞİŞTİRİLMEDEN saklanır.
     */
    public static function scrubPii(array $a, bool $inPersonal = false): array
    {
        static $pii = '/^(customer(first|last)?name|customeremail|customername|recipientname|fullname|firstname|lastname|email|e-?mail|phone(number)?|alternatephonenumber|gsm|mobile(phone)?|identitynumber|tckn|tckimlikno|taxnumber|taxno|taxoffice|shippingaddressdetail|invoiceaddressdetail|address\d?|fulladdress|addressdetail|addressline\d?|postalcode|zipcode|company(name)?)$/i';
        static $keepInAddress = '/^(city|cityname|cityid|town|district|districtname|districtid|countrycode|country)$/i';
        $out = [];
        foreach ($a as $k => $v) {
            $isPersonalContainer = is_string($k) && preg_match('/address|recipient|customer|invoice|buyer|billing|shipping(info|to)?$/i', $k) && is_array($v);
            if (is_array($v)) { $out[$k] = self::scrubPii($v, $isPersonalContainer || ($inPersonal && is_int($k))); continue; }
            if (is_string($k) && preg_match($pii, $k)) { $out[$k] = '[kvkk]'; continue; }
            if ($inPersonal && is_string($k) && !preg_match($keepInAddress, $k) && preg_match('/name|mail|phone|address|street|detail|neighborhood|identity|tax/i', $k)) { $out[$k] = '[kvkk]'; continue; }
            $out[$k] = $v;
        }
        return $out;
    }
}
