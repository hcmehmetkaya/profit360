<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketing;

/**
 * SSS içeriği — SSS sayfası ve FAQPage JSON-LD aynı listeden üretilir.
 * 'a' alanı güvenilir, elle yazılmış HTML'dir (kullanıcı girdisi DEĞİLDİR).
 */
final class Faq
{
    public static function items(): array
    {
        $beta = []; $soon = [];
        foreach (SiteController::integrations() as $i) {
            if ($i['status'] === 'beta' || $i['status'] === 'active') $beta[] = $i['name'] . ($i['status'] === 'beta' ? ' (beta)' : '');
            if ($i['status'] === 'soon') $soon[] = $i['name'];
        }
        return [
            ['id' => 'ne-hesaplar', 'q' => 'PROFIT360 tam olarak neyi hesaplar?',
                'a' => '<p>Her siparişin <strong>gerçek katkı kârını</strong> hesaplar: KDV hariç satış tutarından pazaryeri komisyonu, kargo, hizmet bedeli, iade maliyetleri, ambalaj, reklam payı ve siparişin tarihindeki ürün maliyeti düşülür. Sonuç sipariş, ürün, mağaza, kategori ve dönem bazında raporlanır. Her tutarın hangi finans hareketinden ya da hangi kuraldan geldiği hesap izinde gösterilir.</p>'],
            ['id' => 'kdv-haric', 'q' => 'Kâr hesabı neden KDV hariç yapılıyor?',
                'a' => '<p>Satışta tahsil ettiğiniz KDV size ait bir gelir değildir; beyan edip devlete aktarırsınız. Komisyon, kargo gibi giderlerinizdeki KDV de genellikle indirim konusu yapılır. Bu nedenle KDV dahil tutarlarla hesaplanan kâr, gerçeğinden yüksek ya da düşük görünür. PROFIT360 satışı ve giderleri <strong>KDV hariç</strong> esasa göre hesaplar; pazaryeri faturalarının KDV dahil mi hariç mi geldiğini firma ayarlarınızdan belirtebilirsiniz.</p><p>Kendi vergisel durumunuz (ör. KDV istisnası, indirim hakkı kısıtları) için mali müşavirinize danışmanızı öneririz.</p>'],
            ['id' => 'stopaj', 'q' => 'E-ticaret stopajı neden gider olarak gösterilmiyor?',
                'a' => '<p>Pazaryerlerinin hakedişinizden kestiği e-ticaret stopajı, kural olarak yıllık gelir veya kurumlar vergisi beyanınızda hesaplanan vergiden <strong>mahsup edilebilen</strong> bir vergi alacağıdır; yani ekonomik olarak bir maliyet değil, peşin ödenmiş vergidir. Bu yüzden PROFIT360 stopajı kârdan düşmez, hakediş ve nakit akışı tarafında ayrıca gösterir. Böylece hem gerçek kârınızı hem de hesabınıza yatacak net tutarı ayrı ayrı görürsünüz.</p>'],
            ['id' => 'tahmini-kesin', 'q' => 'Tahmini kâr ile kesinleşmiş kâr arasındaki fark nedir?',
                'a' => '<p>Sipariş geldiği anda pazaryeri komisyon, kargo ve hizmet bedeli faturalarını henüz kesinleştirmemiş olabilir. Bu durumda PROFIT360 sizin tanımladığınız kurallarla (ör. komisyon oranı, paket başı kargo) <strong>tahmini kâr</strong> hesaplar ve bunu açıkça “Tahmini” olarak işaretler. Gerçek finans hareketleri geldiğinde hesap otomatik yenilenir ve sipariş <strong>“Kesinleşmiş”</strong> olur; ödeme alınıp beklenen tutarla eşleştiğinde ise <strong>“Mutabakatı tamamlanmış”</strong> durumuna geçer.</p>'],
            ['id' => 'eksik-maliyet', 'q' => 'Bir ürünün maliyetini girmediysem ne olur?',
                'a' => '<p>Maliyeti bilinmeyen ürün <strong>sıfır maliyetli kabul edilmez</strong>. Bu ürünü içeren siparişler “Eksik verili” olarak işaretlenir ve kâr toplamlarına yanıltıcı biçimde eklenmez. Maliyet merkezinden maliyeti girdiğinizde ilgili siparişler yeniden hesaplanır.</p>'],
            ['id' => 'tarihsel-maliyet', 'q' => 'Ürün maliyetlerim zamanla değişiyor. Eski siparişler etkilenir mi?',
                'a' => '<p>Hayır. Maliyetler <strong>geçerlilik tarihiyle sürümlü</strong> tutulur. Her sipariş, sipariş tarihinde geçerli olan maliyetle hesaplanır; bugün girdiğiniz yeni maliyet geçmiş dönem kârınızı bozmaz. Geçmişe dönük bir düzeltme yapmanız gerekirse geçerlilik tarihini seçerek ekleyebilirsiniz.</p>'],
            ['id' => 'guvenlik', 'q' => 'Verilerim güvende mi?',
                'a' => '<p>PROFIT360’ta her firmanın finansal verisi <strong>kendine ait ayrı bir veritabanında</strong> tutulur; firmalar arasında ortak veri tablosu yoktur. Pazaryeri API anahtarlarınız veritabanında <strong>şifrelenmiş</strong> olarak saklanır ve panelde yalnız maskeli gösterilir. Erişim rol tabanlı yetkilerle sınırlandırılır, oturumlar güvenli çerezlerle yönetilir, önemli işlemler denetim kaydına yazılır. Kart bilgileriniz PROFIT360 sunucularında hiçbir zaman saklanmaz.</p>'],
            ['id' => 'pazaryerleri', 'q' => 'Hangi pazaryerleri ve platformlar destekleniyor?',
                'a' => '<p>Şu an: ' . View::e(implode(', ', $beta)) . '. Beta entegrasyonlarda bağlantı altyapısı hazırdır, canlı mağazalarla doğrulama sürmektedir. Her durumda verilerinizi <strong>Excel/CSV</strong> şablonlarıyla da yükleyebilirsiniz.</p>'
                    . ($soon ? '<p>Yakında: ' . View::e(implode(', ', $soon)) . '. Güncel durum için <a href="/entegrasyonlar">Entegrasyonlar</a> sayfasına bakabilirsiniz.</p>' : '')],
            ['id' => 'deneme', 'q' => '14 günlük ücretsiz deneme nasıl işliyor?',
                'a' => '<p>Kayıt olduğunuzda firmanız için 14 günlük deneme süresi başlar. Deneme için kart bilgisi istenmez. Süre sonunda bir paket seçip ödemenizi tamamlamazsanız hesabınız otomatik olarak ücretli aboneliğe geçmez; verileriniz salt okunur olarak kalır.</p>'],
            ['id' => 'iptal', 'q' => 'Aboneliğimi nasıl iptal ederim?',
                'a' => '<p>Panelde abonelik ayarlarından dilediğiniz zaman iptal edebilirsiniz. İptal, ödemesini yaptığınız dönemin <strong>sonunda</strong> geçerli olur; dönem bitene kadar tüm özellikleri kullanmaya devam edersiniz. Ayrıntılar için <a href="/abonelik-ve-iptal-kosullari">Abonelik ve İptal Koşulları</a> sayfasına bakın.</p>'],
            ['id' => 'kdv-fiyat', 'q' => 'Paket fiyatlarına KDV dahil mi?',
                'a' => '<p>Hayır. Fiyatlandırma sayfasındaki tutarlar aylık ve <strong>KDV hariçtir</strong>; faturada yürürlükteki KDV ayrıca eklenir.</p>'],
            ['id' => 'demo', 'q' => 'Mağazamı bağlamadan sistemi deneyebilir miyim?',
                'a' => '<p>Evet. Kayıt olduktan sonra “Demo verileriyle keşfet” seçeneğiyle örnek siparişler içeren, gerçek hesabınızdan yalıtılmış bir demo firması açabilirsiniz. Ayrıntılar <a href="/demo">Demo</a> sayfasında.</p>'],
        ];
    }
}
