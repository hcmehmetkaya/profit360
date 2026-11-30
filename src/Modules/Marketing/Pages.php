<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketing;

/**
 * Satış sitesinin sayfa kaydı: yol → şablon + SEO bilgisi. Sitemap, menü ve testler bu tek listeden beslenir.
 * Başlıklar ve açıklamalar sayfa başına benzersizdir (SEO).
 */
final class Pages
{
    public const ALL = [
        '/' => [
            'template' => 'home',
            'title' => 'KOBIFIX PROFIT360 · Pazaryeri satıcıları için gerçek kârlılık analizi',
            'description' => 'Trendyol, Hepsiburada ve diğer satış kanallarındaki her siparişin komisyon, kargo, iade, reklam ve ürün maliyeti sonrası gerçek kârını tek panelde görün. 14 gün ücretsiz deneyin.',
            'priority' => '1.0', 'changefreq' => 'weekly',
        ],
        '/ozellikler' => [
            'template' => 'features',
            'title' => 'Özellikler · Sipariş bazlı kâr, maliyet merkezi, fiyatlandırma motoru | PROFIT360',
            'description' => 'Sipariş bazlı gerçek kâr, tarihsel maliyet merkezi, komisyon/kargo/iade/reklam takibi, fiyatlandırma motoru, hakediş ve mutabakat, raporlar ve uyarılar.',
            'priority' => '0.9', 'changefreq' => 'monthly',
        ],
        '/entegrasyonlar' => [
            'template' => 'integrations',
            'title' => 'Entegrasyonlar · Trendyol, Hepsiburada, Excel/CSV ve yakında gelecekler | PROFIT360',
            'description' => 'PROFIT360 entegrasyon durumu: Trendyol ve Hepsiburada beta, Excel/CSV içe aktarma kullanımda; Amazon, n11, Pazarama, ÇiçekSepeti, ikas, IdeaSoft, Ticimax, WooCommerce ve Shopify yakında.',
            'priority' => '0.8', 'changefreq' => 'weekly',
        ],
        '/fiyatlandirma' => [
            'template' => 'pricing',
            'title' => 'Fiyatlandırma · START, PRO, BUSINESS ve ENTERPRISE paketleri | PROFIT360',
            'description' => 'İşletmenizin büyüklüğüne uygun PROFIT360 paketini seçin. Tüm paketlerde 14 gün ücretsiz deneme. Fiyatlara KDV dahil değildir.',
            'priority' => '0.9', 'changefreq' => 'weekly',
        ],
        '/demo' => [
            'template' => 'demo',
            'title' => 'Demo · PROFIT360’ı örnek verilerle keşfedin',
            'description' => 'Kendi mağazanızı bağlamadan önce PROFIT360 panelini yalıtılmış demo firması ve örnek siparişlerle inceleyin. Demo verileri gerçek hesabınızla karışmaz.',
            'priority' => '0.7', 'changefreq' => 'monthly',
        ],
        '/sss' => [
            'template' => 'faq',
            'title' => 'Sıkça Sorulan Sorular · KDV, stopaj, tahmini kâr, veri güvenliği | PROFIT360',
            'description' => 'Kâr neden KDV hariç hesaplanır, stopaj neden gider değildir, tahmini ve kesinleşmiş kâr farkı, verilerin güvenliği ve abonelik iptali hakkında yanıtlar.',
            'priority' => '0.7', 'changefreq' => 'monthly',
        ],
        '/iletisim' => [
            'template' => 'contact',
            'title' => 'İletişim · Satış, kurumsal teklif ve destek | PROFIT360',
            'description' => 'PROFIT360 ekibine ulaşın: sorularınız, ENTERPRISE özel teklif talepleri ve demo görüşmesi için iletişim formunu doldurun.',
            'priority' => '0.6', 'changefreq' => 'yearly',
        ],
        '/gizlilik-politikasi' => [
            'template' => 'legal/privacy', 'legal' => true,
            'title' => 'Gizlilik Politikası (Taslak) | PROFIT360',
            'description' => 'PROFIT360 gizlilik politikası taslağı: hangi verileri neden işlediğimiz, çerezler ve veri güvenliği.',
            'priority' => '0.3', 'changefreq' => 'yearly',
        ],
        '/kvkk-aydinlatma-metni' => [
            'template' => 'legal/kvkk', 'legal' => true,
            'title' => 'KVKK Aydınlatma Metni (Taslak) | PROFIT360',
            'description' => '6698 sayılı Kişisel Verilerin Korunması Kanunu kapsamında PROFIT360 aydınlatma metni taslağı.',
            'priority' => '0.3', 'changefreq' => 'yearly',
        ],
        '/kullanim-kosullari' => [
            'template' => 'legal/terms', 'legal' => true,
            'title' => 'Kullanım Koşulları (Taslak) | PROFIT360',
            'description' => 'PROFIT360 hizmetinin kullanım koşulları taslağı.',
            'priority' => '0.3', 'changefreq' => 'yearly',
        ],
        '/abonelik-ve-iptal-kosullari' => [
            'template' => 'legal/subscription', 'legal' => true,
            'title' => 'Abonelik ve İptal Koşulları (Taslak) | PROFIT360',
            'description' => 'PROFIT360 ücretsiz deneme, abonelik yenileme, iptal ve iade koşulları taslağı.',
            'priority' => '0.3', 'changefreq' => 'yearly',
        ],
    ];

    /** Üst menü (yol → etiket) */
    public const NAV = [
        '/ozellikler' => 'Özellikler',
        '/entegrasyonlar' => 'Entegrasyonlar',
        '/fiyatlandirma' => 'Fiyatlandırma',
        '/demo' => 'Demo',
        '/sss' => 'SSS',
        '/iletisim' => 'İletişim',
    ];

    public const LEGAL_NAV = [
        '/gizlilik-politikasi' => 'Gizlilik Politikası',
        '/kvkk-aydinlatma-metni' => 'KVKK Aydınlatma Metni',
        '/kullanim-kosullari' => 'Kullanım Koşulları',
        '/abonelik-ve-iptal-kosullari' => 'Abonelik ve İptal Koşulları',
    ];

    public const LOGIN_URL = '/app/login';
    public const REGISTER_URL = '/app/register';
}
