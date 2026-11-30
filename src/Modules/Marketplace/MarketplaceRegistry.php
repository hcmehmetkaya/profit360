<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Modules\Marketplace\Adapters\HepsiburadaAdapter;
use Profit360\Modules\Marketplace\Adapters\TrendyolAdapter;
use Profit360\Modules\Marketplace\Http\CurlHttpClient;
use Profit360\Modules\Marketplace\Http\HttpClient;
use Profit360\Modules\Marketplace\Http\ResilientHttpClient;

/**
 * Desteklenen pazaryerleri. Yeni pazaryeri = yeni adaptör + buraya kayıt (status available).
 * Kimlik alanları yalnız resmî dokümantasyondan bilinenler için tanımlıdır; bilinmeyenlerde boş bırakılır.
 */
final class MarketplaceRegistry
{
    private static ?HttpClient $httpOverride = null;

    public const MARKETPLACES = [
        'trendyol' => ['name' => 'Trendyol', 'status' => 'available', 'adapter' => TrendyolAdapter::class, 'docs_url' => 'https://developers.trendyol.com',
            'credential_fields' => [
                ['key' => 'seller_id', 'label' => 'Satıcı ID (Cari ID)', 'secret' => false, 'help' => 'Satıcı paneli → Hesap bilgileri → Entegrasyon bilgileri', 'required' => true],
                ['key' => 'api_key', 'label' => 'API Key', 'secret' => true, 'help' => 'Satıcı paneli → Hesap bilgileri → Entegrasyon bilgileri', 'required' => true],
                ['key' => 'api_secret', 'label' => 'API Secret', 'secret' => true, 'help' => 'Satıcı paneli → Hesap bilgileri → Entegrasyon bilgileri', 'required' => true],
            ], 'hint_key' => 'api_key', 'seller_key' => 'seller_id', 'supports_test_env' => false],
        'hepsiburada' => ['name' => 'Hepsiburada', 'status' => 'available', 'adapter' => HepsiburadaAdapter::class, 'docs_url' => 'https://developers.hepsiburada.com',
            'credential_fields' => [
                ['key' => 'merchant_id', 'label' => 'Mağaza ID (Merchant ID)', 'secret' => false, 'help' => 'Satıcı paneli → Hesabım → Bilgilerim → Entegrasyon', 'required' => true],
                ['key' => 'service_key', 'label' => 'Servis anahtarı', 'secret' => true, 'help' => 'Satıcı paneli → Hesabım → Bilgilerim → Entegrasyon', 'required' => true],
                ['key' => 'integrator_user', 'label' => 'Entegratör kullanıcı adı', 'secret' => false, 'help' => 'Satıcı paneli → Entegrasyon → Entegratör ekle (yetkilendirilmiş kullanıcı adı)', 'required' => true],
            ], 'hint_key' => 'service_key', 'seller_key' => 'merchant_id', 'supports_test_env' => true],
        'manual' => ['name' => 'Manuel (Excel / CSV)', 'status' => 'available', 'adapter' => null, 'docs_url' => null, 'credential_fields' => [], 'hint_key' => null, 'seller_key' => null, 'supports_test_env' => false],
        'amazon_tr' => ['name' => 'Amazon Türkiye', 'status' => 'coming_soon', 'docs_url' => 'https://developer-docs.amazon.com/sp-api', 'credential_fields' => 'amazon'],
        'amazon_global' => ['name' => 'Amazon Global', 'status' => 'coming_soon', 'docs_url' => 'https://developer-docs.amazon.com/sp-api', 'credential_fields' => 'amazon'],
        'n11' => ['name' => 'n11', 'status' => 'coming_soon', 'docs_url' => null, 'credential_fields' => [
            ['key' => 'app_key', 'label' => 'API Anahtarı (appKey)', 'secret' => false, 'help' => '', 'required' => true],
            ['key' => 'app_secret', 'label' => 'API Şifresi (appSecret)', 'secret' => true, 'help' => '', 'required' => true],
        ]],
        'pazarama' => ['name' => 'Pazarama', 'status' => 'coming_soon', 'docs_url' => null, 'credential_fields' => []],
        'ciceksepeti' => ['name' => 'ÇiçekSepeti', 'status' => 'coming_soon', 'docs_url' => null, 'credential_fields' => []],
        'ikas' => ['name' => 'ikas', 'status' => 'coming_soon', 'docs_url' => null, 'credential_fields' => []],
        'ideasoft' => ['name' => 'IdeaSoft', 'status' => 'coming_soon', 'docs_url' => null, 'credential_fields' => []],
        'ticimax' => ['name' => 'Ticimax', 'status' => 'coming_soon', 'docs_url' => null, 'credential_fields' => []],
        'woocommerce' => ['name' => 'WooCommerce', 'status' => 'coming_soon', 'docs_url' => 'https://woocommerce.github.io/woocommerce-rest-api-docs/', 'credential_fields' => [
            ['key' => 'store_url', 'label' => 'Mağaza adresi (https://...)', 'secret' => false, 'help' => '', 'required' => true],
            ['key' => 'consumer_key', 'label' => 'Consumer key', 'secret' => true, 'help' => 'WooCommerce → Ayarlar → Gelişmiş → REST API', 'required' => true],
            ['key' => 'consumer_secret', 'label' => 'Consumer secret', 'secret' => true, 'help' => 'WooCommerce → Ayarlar → Gelişmiş → REST API', 'required' => true],
        ]],
        'shopify' => ['name' => 'Shopify', 'status' => 'coming_soon', 'docs_url' => 'https://shopify.dev/docs/api/admin-rest', 'credential_fields' => [
            ['key' => 'shop_domain', 'label' => 'Mağaza alan adı (xxx.myshopify.com)', 'secret' => false, 'help' => '', 'required' => true],
            ['key' => 'access_token', 'label' => 'Admin API erişim anahtarı', 'secret' => true, 'help' => 'Shopify yönetim paneli → Uygulamalar → Özel uygulama', 'required' => true],
        ]],
    ];

    private const AMAZON_FIELDS = [
        ['key' => 'seller_id', 'label' => 'Satıcı ID (Merchant Token)', 'secret' => false, 'help' => '', 'required' => true],
        ['key' => 'lwa_client_id', 'label' => 'LWA Client ID', 'secret' => false, 'help' => 'Selling Partner API uygulama kaydı', 'required' => true],
        ['key' => 'lwa_client_secret', 'label' => 'LWA Client Secret', 'secret' => true, 'help' => '', 'required' => true],
        ['key' => 'refresh_token', 'label' => 'Refresh token', 'secret' => true, 'help' => '', 'required' => true],
    ];

    /** API: GET /marketplaces */
    public static function list(): array
    {
        $out = [];
        foreach (self::MARKETPLACES as $code => $m) {
            $fields = $m['credential_fields'] === 'amazon' ? self::AMAZON_FIELDS : $m['credential_fields'];
            $out[] = ['code' => $code, 'name' => $m['name'], 'status' => $m['status'],
                'credential_fields' => array_map(fn($f) => ['key' => $f['key'], 'label' => $f['label'], 'secret' => $f['secret'], 'help' => $f['help']], $fields),
                'docs_url' => $m['docs_url'], 'supports_test_env' => (bool)($m['supports_test_env'] ?? false)];
        }
        return $out;
    }

    public static function get(string $code): ?array { return self::MARKETPLACES[$code] ?? null; }
    public static function isAvailable(string $code): bool { return (self::MARKETPLACES[$code]['status'] ?? '') === 'available'; }
    public static function credentialFields(string $code): array
    {
        $f = self::MARKETPLACES[$code]['credential_fields'] ?? [];
        return $f === 'amazon' ? self::AMAZON_FIELDS : $f;
    }

    /** Testler fikstür istemcisini enjekte eder (null → gerçek curl). */
    public static function useHttpClient(?HttpClient $http): void { self::$httpOverride = $http; }

    public static function http(): HttpClient
    {
        return new ResilientHttpClient(self::$httpOverride ?? new CurlHttpClient(), 4, 1200, self::$httpOverride ? fn(int $us) => null : null);
    }

    /** Mağaza için adaptör (manual ya da yakında olanlar → null). */
    public static function adapter(string $code, array $credentials, array $state = [], string $pacingKey = '', bool $testEnv = false): ?MarketplaceAdapter
    {
        $cls = self::MARKETPLACES[$code]['adapter'] ?? null;
        if (!$cls || !self::isAvailable($code)) return null;
        if ($testEnv) $credentials['_test_env'] = true;
        return new $cls($credentials, self::http(), MarketplaceMapping::for($code), $pacingKey, $state);
    }
}
