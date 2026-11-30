<?php
declare(strict_types=1);

namespace Profit360\Modules\Imports;

/**
 * Excel/CSV aktarımı ve KOBIFIX360 entegrasyon toplu verisi için ortak sözleşme.
 * Her veri türünün sahibi modül kendi işleyicisini boot() içinde ImportRegistry::register(...) ile kaydeder:
 *   costs, products → Catalog · expenses, ad_spends → Expenses · orders, transactions → Marketplace/Imports
 * Aynı işleyici hem dosya aktarımında hem entegrasyon API'sinde kullanılır (tek doğrulama ve yazma yolu).
 */
interface ImportHandler
{
    /** 'costs' | 'products' | 'orders' | 'transactions' | 'expenses' | 'ad_spends' */
    public function kind(): string;

    public function label(): string;

    /** Rol izni (Permissions::ALL anahtarı) */
    public function permission(): string;

    /** Paket özelliği (Entitlements) ya da null */
    public function feature(): ?string;

    /**
     * Alan tanımları: [alan_anahtarı => ['label' => 'Maliyet (KDV hariç)', 'required' => true, 'type' => 'text|money|pct|int|date|bool', 'synonyms' => ['maliyet','alış fiyatı','cost']]]
     * Önizlemede başlıklar synonyms ile otomatik eşleştirilir.
     */
    public function fields(): array;

    /** Şablon dosyası için örnek satırlar: [[alan => değer], ...] */
    public function sampleRows(): array;

    /**
     * Satırları işler. $rows: alan anahtarlı ham string değerler; satır numarası anahtarda (2 = dosyadaki 2. satır).
     * Her satır için $ctx->created()/updated()/skipped()/error($row, $field, $message) çağrılır.
     * $options: commit isteğindeki options (ör. cost_valid_from, reason, store_id) + 'source' => 'import'|'kobifix'.
     * İşleyici kendi yeniden hesap işlerini kuyruğa koyar (ör. profit.recalculate_product).
     */
    public function process(array $rows, array $options, ImportContext $ctx): void;
}
