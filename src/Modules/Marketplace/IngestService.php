<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Log;
use Profit360\Core\Tenant;
use Profit360\Modules\Billing\Entitlements;
use Profit360\Modules\Marketplace\Dto\FetchResult;
use Profit360\Modules\Marketplace\Dto\NormalizedLine;
use Profit360\Modules\Marketplace\Dto\NormalizedListing;
use Profit360\Modules\Marketplace\Dto\NormalizedOrder;
use Profit360\Modules\Marketplace\Dto\NormalizedTransaction;
use Profit360\Modules\Marketplace\Dto\StatusUpdate;
use Profit360\Modules\ProfitEngine\TxType;

/**
 * Normalize DTO'ları firma veritabanına MÜKERRERSİZ yazar (API senkronizasyonu ve Excel/CSV aktarımı aynı yolu kullanır).
 *  - raw_records: ham yük (KVKK temizliği dışında değiştirilmeden) + sha256; aynı yük tekrar gelirse yalnız last_seen_at güncellenir.
 *  - orders (store_id, external_key) · order_lines (order_id, external_line_id) · fin_transactions (store_id, source, external_id, type) benzersiz.
 *  - Ürün eşleştirme: product_listings (barkod → SKU) → products (barkod → SKU) → yoksa ürün otomatik açılır (maliyet NULL kalır, ASLA 0 değil).
 *  - Paket limiti: yalnız YENİ sipariş kullanım sayacını artırır; limit dolunca yeni sipariş eklenmez (mevcutlar güncellenir).
 *  - Sonunda: profit.recalculate_orders kuyruğa, order.imported.v1 olayı.
 * KVKK: müşteri adı/adresi/telefonu yazılmaz (orders yalnız customer_city taşır).
 */
final class IngestService
{
    private const RANK = ['CREATED' => 1, 'PROCESSING' => 2, 'SHIPPED' => 3, 'UNDELIVERED' => 4, 'DELIVERED' => 5, 'PARTIALLY_RETURNED' => 6, 'RETURNED' => 7, 'CANCELLED' => 7];

    private Db $db;
    private array $stats = ['orders_new' => 0, 'orders_updated' => 0, 'orders_unchanged' => 0, 'orders_skipped_limit' => 0, 'orders_superseded' => 0,
        'lines_upserted' => 0, 'products_created' => 0, 'tx_new' => 0, 'tx_updated' => 0, 'tx_duplicates' => 0, 'tx_needs_review' => 0,
        'status_updates' => 0, 'payouts' => 0, 'listings' => 0];
    private array $changed = [];          // order_id => true (yeniden hesap)
    private array $created = [];          // order_id => true (order.imported.v1)
    private array $relink = [];
    /** true: ham veri değişmemiş olsa da sipariş güncel eşleme kurallarıyla yeniden işlenir (bin/reprocess-orders.php) */
    public bool $force = false;           // order_number => true (eşleşmemiş hareketleri bağla)
    private array $payoutRefs = [];
    private ?int $remaining = null;
    private bool $remainingLoaded = false;
    private bool $limitHit = false;
    private bool $limitReported = false;
    private array $productCache = [];
    /** externalKey => created|updated|unchanged|skipped_limit|superseded|invalid */
    public array $orderResults = [];
    private array $mapping;

    public function __construct(private array $store, private string $source = 'api', ?Db $db = null)
    {
        $this->db = $db ?? Database::tenant();
        $this->mapping = MarketplaceMapping::for((string)$store['marketplace']);
    }

    public function stats(): array { return $this->stats; }
    public function limitReached(): bool { return $this->limitHit; }

    /** Adaptör çıktısının tamamı: sipariş → durum → hareket → listing, sonra finish(). */
    public function ingest(FetchResult $r): array
    {
        $this->ingestOrders($r->orders);
        $this->applyStatusUpdates($r->statusUpdates);
        $this->ingestTransactions($r->transactions);
        $this->upsertListings($r->listings);
        return $this->finish();
    }

    // ------------------------------------------------------------------ ham kayıt
    /** @return array{0:int,1:bool} [raw_record_id, yeni mi] */
    private function raw(string $source, string $extId, array $payload): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        $hash = hash('sha256', $json);
        $source = mb_substr($source !== '' ? $source : 'unknown', 0, 40); $extId = mb_substr($extId, 0, 120);
        $id = $this->db->val("SELECT id FROM raw_records WHERE store_id=? AND source=? AND external_id=? AND payload_hash=?", [$this->store['id'], $source, $extId, $hash]);
        $now = date('Y-m-d H:i:s');
        if ($id) { $this->db->q("UPDATE raw_records SET last_seen_at=? WHERE id=?", [$now, $id]); return [(int)$id, false]; }
        $id = $this->db->insert('raw_records', ['store_id' => $this->store['id'], 'source' => $source, 'external_id' => $extId, 'payload_hash' => $hash, 'payload' => $json, 'first_seen_at' => $now, 'last_seen_at' => $now]);
        return [$id, true];
    }

    // ------------------------------------------------------------------ siparişler
    /** @param NormalizedOrder[] $orders */
    public function ingestOrders(array $orders): void
    {
        foreach ($orders as $o) {
            $res = $this->db->tx(fn() => $this->ingestOrder($o));
            $this->orderResults[$o->externalKey] = $res;
            if ($res === 'created') {
                Entitlements::addUsage((int)Tenant::id(), 1);
                if ($this->remaining !== null) $this->remaining--;
            }
        }
    }

    private function ingestOrder(NormalizedOrder $o): string
    {
        if (!in_array($o->status, NormalizedOrder::STATUSES, true) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $o->orderDate) || $o->externalKey === '') {
            Log::warning('ingest_invalid_order', ['store' => $this->store['id'], 'key' => mb_substr($o->externalKey, 0, 60)]);
            return 'invalid';
        }
        $sid = (int)$this->store['id'];
        [, $rawNew] = $this->raw($o->rawSource, $o->externalKey, $o->raw);
        $ex = $this->db->one("SELECT * FROM orders WHERE store_id=? AND external_key=?", [$sid, $o->externalKey]);
        $structural = false;
        // Excel ile aktarılmış (imp:) aynı numaralı sipariş varsa pazaryeri kaydı geçerlidir: aktarılan kayıt kaldırılır (çift sayım yok, V0.8.2)
        if (!str_starts_with($o->externalKey, 'imp:') && $this->source !== 'import')
            foreach ($this->db->all("SELECT * FROM orders WHERE store_id=? AND order_number=? AND external_key LIKE 'imp:%'", [$sid, $o->orderNumber]) as $imp) {
                Log::info('ingest_replaced_imported_order', ['store' => $sid, 'order' => (int)$imp['id']]);
                $this->removeOrder($imp);
            }
        $incomingIds = array_map(fn(NormalizedLine $l) => $l->externalLineId, $o->lines);

        // Hepsiburada: paket geldiğinde "O"+sipariş no kaydı yerini pakete bırakır (çift sayım yok)
        foreach ($o->supersedes as $tmpKey) {
            if ($tmpKey === $o->externalKey) continue;
            $tmp = $this->db->one("SELECT * FROM orders WHERE store_id=? AND external_key=?", [$sid, $tmpKey]);
            if (!$tmp) continue;
            $tmpLineIds = array_column($this->db->all("SELECT external_line_id FROM order_lines WHERE order_id=?", [$tmp['id']]), 'external_line_id');
            if (!$ex && $tmpLineIds && !array_diff($tmpLineIds, $incomingIds)) {
                $this->db->q("UPDATE orders SET external_key=?, updated_at=NOW() WHERE id=?", [$o->externalKey, $tmp['id']]);
                $ex = $this->db->one("SELECT * FROM orders WHERE id=?", [$tmp['id']]);
                $structural = true;
                continue;
            }
            $moved = array_values(array_intersect($tmpLineIds, $incomingIds));
            if ($moved) {
                $this->db->q("DELETE FROM order_lines WHERE order_id=? AND external_line_id IN (" . Db::in($moved) . ")", [$tmp['id'], ...$moved]);
                if ((int)$this->db->val("SELECT COUNT(*) FROM order_lines WHERE order_id=?", [$tmp['id']]) === 0) $this->removeOrder($tmp);
                else $this->changed[(int)$tmp['id']] = true;
            }
        }

        // Geçici (paketlenmemiş) kayıt: kalemi başka pakette zaten olan satırlar alınmaz
        $lines = $o->lines;
        if ($o->provisional) {
            $taken = array_column($this->db->all("SELECT l.external_line_id FROM order_lines l JOIN orders o ON o.id=l.order_id WHERE o.store_id=? AND o.order_number=? AND o.external_key<>?",
                [$sid, $o->orderNumber, $o->externalKey]), 'external_line_id');
            $lines = array_values(array_filter($lines, fn(NormalizedLine $l) => !in_array($l->externalLineId, $taken, true)));
            if (!$lines) {
                if ($ex) { $this->removeOrder($ex); $this->stats['orders_superseded']++; }
                return 'superseded';
            }
        }
        if (!$lines) return 'invalid';

        // API siparişi, aynı numarayla daha önce Excel'den aktarılmış siparişin yerini alır
        if (!$ex && $this->source === 'api') {
            $imp = $this->db->one("SELECT * FROM orders WHERE store_id=? AND order_number=? AND source='import' ORDER BY id LIMIT 1", [$sid, $o->orderNumber]);
            if ($imp) {
                $this->db->q("UPDATE orders SET external_key=?, source='api', updated_at=NOW() WHERE id=?", [$o->externalKey, $imp['id']]);
                $this->db->q("DELETE FROM order_lines WHERE order_id=?", [$imp['id']]);
                $ex = $this->db->one("SELECT * FROM orders WHERE id=?", [$imp['id']]);
                $structural = true;
            }
        }

        if ($ex && !$rawNew && !$structural && !$this->force) { $this->stats['orders_unchanged']++; return 'unchanged'; }

        $now = date('Y-m-d H:i:s');
        $status = $o->status; $rawStatus = $o->rawStatus;
        if ($ex && !$o->statusAuthoritative && (self::RANK[$ex['status']] ?? 0) > (self::RANK[$status] ?? 0)) { $status = $ex['status']; $rawStatus = $ex['raw_status']; }
        $row = ['order_number' => mb_substr($o->orderNumber, 0, 80), 'order_date' => $o->orderDate, 'status' => $status, 'raw_status' => $rawStatus === null ? null : mb_substr($rawStatus, 0, 60),
            'currency' => substr($o->currency, 0, 3), 'package_count' => max(1, $o->packageCount), 'customer_city' => $o->customerCity, 'cargo_provider' => $o->cargoProvider, 'updated_at' => $now];
        if ($o->cargoDesi !== null) $row['cargo_desi'] = $o->cargoDesi;
        if ($ex) {
            $row['delivered_at'] = $o->deliveredAt ?? $ex['delivered_at'];
            $this->db->update('orders', $row, 'id=?', [$ex['id']]);
            $orderId = (int)$ex['id']; $result = 'updated';
        } else {
            if (!$this->canAddOrder()) { $this->stats['orders_skipped_limit']++; return 'skipped_limit'; }
            $orderId = $this->db->insert('orders', $row + ['store_id' => $sid, 'marketplace' => $this->store['marketplace'], 'external_key' => mb_substr($o->externalKey, 0, 120),
                'delivered_at' => $o->deliveredAt, 'is_demo' => (int)(Tenant::current()['is_demo'] ?? 0), 'source' => $this->source === 'api' ? 'api' : $this->source, 'created_at' => $now]);
            $result = 'created';
            $this->created[$orderId] = true;
        }
        $this->upsertLines($orderId, $lines, $o->statusAuthoritative);
        $this->changed[$orderId] = true;
        $this->relink[$o->orderNumber] = true;
        $this->stats[$result === 'created' ? 'orders_new' : 'orders_updated']++;
        return $result;
    }

    /** @param NormalizedLine[] $lines */
    private function upsertLines(int $orderId, array $lines, bool $authoritative): void
    {
        $now = date('Y-m-d H:i:s');
        $existing = [];
        foreach ($this->db->all("SELECT * FROM order_lines WHERE order_id=?", [$orderId]) as $r) $existing[$r['external_line_id']] = $r;
        // Orders modülünde elle yapılmış iade düzeltmeleri (change_log entity 'order_line')
        $manual = [];
        if ($existing) {
            $ids = array_map('strval', array_column($existing, 'id'));
            foreach ($this->db->all("SELECT DISTINCT entity_id FROM change_log WHERE entity='order_line' AND entity_id IN (" . Db::in($ids) . ")", $ids) as $c) $manual[(string)$c['entity_id']] = true;
        }
        foreach ($lines as $l) {
            [$pid, $pvat] = $this->matchProduct($l);
            $row = ['sku' => $l->sku, 'barcode' => $l->barcode, 'name' => $l->name === null ? null : mb_substr($l->name, 0, 400), 'qty' => $l->qty, 'unit_price' => $l->unitPrice,
                'seller_discount' => $l->sellerDiscount, 'marketplace_discount' => $l->marketplaceDiscount, 'vat_bp' => $l->vatBp ?? $pvat ?? 2000,
                'raw_status' => $l->rawStatus === null ? null : mb_substr($l->rawStatus, 0, 60), 'updated_at' => $now];
            $cancel = min($l->qty, max(0, $l->cancelledQty)); $ret = min($l->qty - $cancel, max(0, $l->returnedQty));
            if ($ex = $existing[$l->externalLineId] ?? null) {
                // zayıf kaynakta iptal geri alınmaz
                $cancel = $authoritative ? $cancel : max($cancel, (int)$ex['cancelled_qty']);
                // İade: elle düzeltilmiş kalemde kullanıcının değeri korunur; pazaryeri DAHA YÜKSEK iade bildirirse o alınır.
                // Düzeltme yoksa da mevcut değer azaltılmaz (finans hareketinden çıkarılan iade adedi kaybolmasın).
                // return_resellable ingest tarafından hiç yazılmaz (NULL = firma varsayılanı; kullanıcı ayarı korunur).
                $cur = (int)$ex['returned_qty'];
                $ret = isset($manual[(string)$ex['id']]) ? ($ret > $cur ? $ret : $cur) : max($ret, $cur);
                $ret = min($l->qty - $cancel, $ret);
                $row += ['product_id' => $ex['product_id'] ?? $pid, 'commission_bp' => $l->commissionBp ?? $ex['commission_bp'], 'cancelled_qty' => $cancel, 'returned_qty' => max(0, $ret)];
                $this->db->update('order_lines', $row, 'id=?', [$ex['id']]);
                unset($existing[$l->externalLineId]);
            } else {
                $this->db->insert('order_lines', $row + ['order_id' => $orderId, 'external_line_id' => mb_substr($l->externalLineId, 0, 120), 'product_id' => $pid,
                    'commission_bp' => $l->commissionBp, 'cancelled_qty' => $cancel, 'returned_qty' => $ret, 'created_at' => $now]);
            }
            $this->stats['lines_upserted']++;
        }
        // Dosya aktarımında yeniden yüklenen siparişte artık olmayan satırlar silinir (API'de kalem kaybolmaz)
        if ($this->source === 'import' && $existing) $this->db->q("DELETE FROM order_lines WHERE id IN (" . Db::in(array_column($existing, 'id')) . ")", array_column($existing, 'id'));
    }

    /** Siparişi kaldırır (yerini başka kayıt aldı): hesap satırları geçersiz, hareketler yeniden eşlenecek. */
    private function removeOrder(array $o): void
    {
        $this->db->q("UPDATE fin_transactions SET order_id=NULL WHERE order_id=?", [$o['id']]);
        $this->db->q("UPDATE order_profit SET is_current=0 WHERE order_id=? AND is_current=1", [$o['id']]);
        $this->db->q("DELETE FROM order_line_profit WHERE order_id=?", [$o['id']]);
        $this->db->q("DELETE FROM orders WHERE id=?", [$o['id']]);
        unset($this->changed[(int)$o['id']], $this->created[(int)$o['id']]);
        $this->relink[$o['order_number']] = true;
    }

    private function canAddOrder(): bool
    {
        if (!$this->remainingLoaded) { $this->remaining = Entitlements::remainingOrders(Tenant::require()); $this->remainingLoaded = true; }
        if ($this->remaining === null) return true;
        if ($this->remaining <= 0) { $this->limitHit = true; return false; }
        return true;
    }

    // ------------------------------------------------------------------ ürün eşleştirme
    /** @return array{0:?int,1:?int} [product_id, product vat_bp] */
    private function matchProduct(NormalizedLine $l): array
    {
        $bc = $l->barcode ?: null; $sku = $l->sku ?: null;
        if (!$bc && !$sku) return [null, null];
        $key = ($bc ?? '') . '|' . ($sku ?? '');
        if (isset($this->productCache[$key])) return $this->productCache[$key];
        $sid = (int)$this->store['id']; $db = $this->db;
        $pid = null; $method = null;
        $listing = null;
        if ($bc) $listing = $db->one("SELECT * FROM product_listings WHERE store_id=? AND barcode=? ORDER BY product_id IS NULL, id LIMIT 1", [$sid, $bc]);
        if (!$listing && $sku) $listing = $db->one("SELECT * FROM product_listings WHERE store_id=? AND sku=? ORDER BY product_id IS NULL, id LIMIT 1", [$sid, $sku]);
        if ($listing && $listing['product_id']) $pid = (int)$listing['product_id'];
        if (!$pid && $bc && ($p = $db->val("SELECT id FROM products WHERE barcode=? ORDER BY id LIMIT 1", [$bc]))) { $pid = (int)$p; $method = 'barcode'; }
        if (!$pid && $sku && ($p = $db->val("SELECT id FROM products WHERE sku=? LIMIT 1", [$sku]))) { $pid = (int)$p; $method = 'sku'; }
        $now = date('Y-m-d H:i:s');
        if (!$pid) {
            // otomatik ürün: maliyet NULL (eksik maliyet olarak raporlanır, ASLA 0 kabul edilmez)
            $skuFree = $sku && !$db->val("SELECT 1 FROM products WHERE sku=?", [$sku]);
            $pid = $db->insert('products', ['sku' => $skuFree ? mb_substr($sku, 0, 120) : null, 'barcode' => $bc, 'name' => mb_substr($l->name ?? $sku ?? $bc ?? 'Ürün', 0, 400),
                'vat_bp' => $l->vatBp ?? 2000, 'current_cost' => null, 'created_at' => $now, 'updated_at' => $now]);
            $method = $bc ? 'barcode' : 'sku';
            $this->stats['products_created']++;
        }
        if ($listing) {
            $set = ['updated_at' => $now, 'list_price' => $l->unitPrice ?: $listing['list_price'], 'title' => $l->name ? mb_substr($l->name, 0, 400) : $listing['title']];
            if (!$listing['product_id']) { $set['product_id'] = $pid; $set['match_method'] = $method ?? ($bc ? 'barcode' : 'sku'); }
            if ($l->commissionBp !== null) $set['commission_bp'] = $l->commissionBp;
            $db->update('product_listings', $set, 'id=?', [$listing['id']]);
        } else {
            $db->insert('product_listings', ['product_id' => $pid, 'store_id' => $sid, 'external_id' => null, 'sku' => $sku, 'barcode' => $bc, 'title' => $l->name ? mb_substr($l->name, 0, 400) : null,
                'list_price' => $l->unitPrice ?: null, 'commission_bp' => $l->commissionBp, 'match_method' => $method ?? ($bc ? 'barcode' : 'sku'), 'created_at' => $now, 'updated_at' => $now]);
        }
        $vat = $db->val("SELECT vat_bp FROM products WHERE id=?", [$pid]);
        return $this->productCache[$key] = [$pid, $vat === null ? null : (int)$vat];
    }

    /** @param NormalizedListing[] $listings */
    public function upsertListings(array $listings): void
    {
        foreach ($listings as $li) {
            if (!$li->barcode && !$li->sku) continue;
            $this->matchProduct(new NormalizedLine('listing', $li->sku, $li->barcode, $li->title, 1, (int)$li->listPrice, 0, 0, $li->vatBp, $li->commissionBp));
            $this->stats['listings']++;
        }
    }

    // ------------------------------------------------------------------ durum güncellemeleri
    /** @param StatusUpdate[] $updates */
    public function applyStatusUpdates(array $updates): void
    {
        $sid = (int)$this->store['id']; $now = date('Y-m-d H:i:s');
        foreach ($updates as $u) {
            $this->db->tx(function () use ($u, $sid, $now) {
                if ($u->cancelLine) {
                    foreach ($this->db->all("SELECT * FROM orders WHERE store_id=? AND order_number=?", [$sid, (string)$u->orderNumber]) as $o) {
                        $p = [$o['id']]; $w = '';
                        if ($u->lineId !== null && $u->lineId !== '') { $w = ' AND external_line_id=?'; $p[] = $u->lineId; }
                        $n = $this->db->q("UPDATE order_lines SET cancelled_qty=qty, returned_qty=0, raw_status='Cancelled', updated_at=? WHERE order_id=? AND cancelled_qty<qty$w", [$now, ...$p])->rowCount();
                        if (!$n) continue;
                        if (!(int)$this->db->val("SELECT COUNT(*) FROM order_lines WHERE order_id=? AND cancelled_qty<qty", [$o['id']]))
                            $this->db->q("UPDATE orders SET status='CANCELLED', raw_status='Cancelled', updated_at=? WHERE id=?", [$now, $o['id']]);
                        $this->changed[(int)$o['id']] = true; $this->stats['status_updates']++;
                    }
                    return;
                }
                if ($u->externalKey === null || $u->status === null) return;
                $o = $this->db->one("SELECT id, status, delivered_at FROM orders WHERE store_id=? AND external_key=?", [$sid, $u->externalKey]);
                if (!$o) return;
                if ($o['status'] === $u->status || (self::RANK[$o['status']] ?? 0) > (self::RANK[$u->status] ?? 0)) return;  // geri gitmez
                $this->db->q("UPDATE orders SET status=?, raw_status=?, delivered_at=?, updated_at=? WHERE id=?",
                    [$u->status, $u->rawStatus, $u->status === 'DELIVERED' ? ($u->at ?? $o['delivered_at']) : $o['delivered_at'], $now, $o['id']]);
                $this->changed[(int)$o['id']] = true; $this->stats['status_updates']++;
            });
        }
    }

    // ------------------------------------------------------------------ finans hareketleri
    /** @param NormalizedTransaction[] $txs @return string[] her hareket için created|updated|duplicate */
    public function ingestTransactions(array $txs): array
    {
        $out = [];
        foreach ($txs as $i => $t) $out[$i] = $this->db->tx(fn() => $this->ingestTransaction($t));
        return $out;
    }

    private function ingestTransaction(NormalizedTransaction $t): string
    {
        $sid = (int)$this->store['id'];
        if (!TxType::valid($t->type)) { $t->type = $t->amount < 0 ? TxType::OTHER_DEDUCTION : TxType::OTHER_CREDIT; $t->needsReview = true; }
        [$rawId] = $this->raw($t->rawSource ?: $t->source, $t->rawId ?? $t->externalId, $t->raw);
        $orderId = $this->matchOrder($t->orderNumber, $t->packageKey, $t->barcode);
        $barcode = $t->barcode;
        if (!$barcode && $t->sku && $orderId) $barcode = $this->db->val("SELECT barcode FROM order_lines WHERE order_id=? AND (sku=? OR barcode=?) AND barcode IS NOT NULL LIMIT 1", [$orderId, $t->sku, $t->sku]);
        $row = ['raw_type' => $t->rawType, 'amount' => $t->amount, 'vat_included' => (int)$t->vatIncluded, 'vat_bp' => $t->vatBp,
            'order_number' => $t->orderNumber === null ? null : mb_substr($t->orderNumber, 0, 80), 'order_id' => $orderId, 'barcode' => $barcode,
            'description' => $t->description === null ? null : mb_substr($t->description, 0, 500), 'tx_date' => $t->txDate, 'due_date' => $t->dueDate, 'payment_date' => $t->paymentDate,
            'payment_ref' => $t->paymentRef === null ? null : mb_substr($t->paymentRef, 0, 80), 'is_paid' => (int)$t->isPaid, 'raw_record_id' => $rawId];
        if ($t->cargoDesi !== null) $row['cargo_desi'] = $t->cargoDesi;
        $key = [$sid, mb_substr($t->source, 0, 40), mb_substr($t->externalId, 0, 160), $t->type];
        $ex = $this->db->one("SELECT * FROM fin_transactions WHERE store_id=? AND source=? AND external_id=? AND type=?", $key);
        $now = date('Y-m-d H:i:s');
        if ($ex) {
            $same = true;
            foreach ($row as $k => $v) if ($k !== 'raw_record_id' && (string)($ex[$k] ?? '') !== (string)($v ?? '') && !($k === 'order_id' && $v === null && $ex[$k] !== null)) { $same = false; break; }
            if ($same) { $this->stats['tx_duplicates']++; $result = 'duplicate'; }
            else {
                if ($orderId === null) unset($row['order_id']);                         // daha önce yapılmış eşleşme korunur
                if ($ex['reviewed_at'] === null) $row['needs_review'] = (int)$t->needsReview; // incelenmiş hareketin durumu korunur
                $this->db->update('fin_transactions', $row + ['updated_at' => $now], 'id=?', [$ex['id']]);
                if ($ex['order_id']) $this->changed[(int)$ex['order_id']] = true;
                $this->stats['tx_updated']++; $result = 'updated';
            }
        } else {
            $this->db->insert('fin_transactions', $row + ['store_id' => $sid, 'source' => $key[1], 'external_id' => $key[2], 'type' => $t->type, 'needs_review' => (int)$t->needsReview,
                'created_at' => $now, 'updated_at' => $now]);
            $this->stats['tx_new']++; if ($t->needsReview) $this->stats['tx_needs_review']++;
            $result = 'created';
        }
        if ($orderId && $result !== 'duplicate') $this->changed[$orderId] = true;
        if ($t->type === TxType::PAYMENT && $t->paymentRef) $this->payoutRefs[$t->paymentRef] = true;
        if ($t->type === TxType::RETURN && $t->returnQty && $orderId && ($this->mapping['infer_returns_from_finance'] ?? false)) $this->inferReturn($orderId, $t);
        return $result;
    }

    /** İade hareketindeki adet → kalem returned_qty (yalnız artırır; iptal edilen adet aşılmaz). */
    private function inferReturn(int $orderId, NormalizedTransaction $t): void
    {
        $l = $this->db->one("SELECT id, qty, cancelled_qty, returned_qty FROM order_lines WHERE order_id=? AND ((? <> '' AND (sku=? OR barcode=?)) OR (? <> '' AND barcode=?)) ORDER BY id LIMIT 1",
            [$orderId, (string)$t->sku, (string)$t->sku, (string)$t->sku, (string)$t->barcode, (string)$t->barcode]);
        if (!$l) return;
        $new = min((int)$l['qty'] - (int)$l['cancelled_qty'], max((int)$l['returned_qty'], (int)$t->returnQty));
        if ($new > (int)$l['returned_qty']) {
            $this->db->q("UPDATE order_lines SET returned_qty=?, updated_at=NOW() WHERE id=?", [$new, $l['id']]);
            $this->changed[$orderId] = true;
        }
    }

    /** Hareket → sipariş: paket anahtarı, yoksa sipariş no (+ birden çok paket varsa barkod). */
    private function matchOrder(?string $orderNumber, ?string $packageKey, ?string $barcode): ?int
    {
        $sid = (int)$this->store['id'];
        if ($packageKey && ($id = $this->db->val("SELECT id FROM orders WHERE store_id=? AND external_key=?", [$sid, $packageKey]))) return (int)$id;
        if (!$orderNumber) return null;
        $ids = array_map('intval', array_column($this->db->all("SELECT id FROM orders WHERE store_id=? AND order_number=? ORDER BY id", [$sid, $orderNumber]), 'id'));
        if (count($ids) <= 1) return $ids[0] ?? null;
        if ($barcode) {
            $id = $this->db->val("SELECT order_id FROM order_lines WHERE order_id IN (" . Db::in($ids) . ") AND barcode=? ORDER BY order_id LIMIT 1", [...$ids, $barcode]);
            if ($id) return (int)$id;
        }
        return $ids[0];
    }

    /**
     * Kendini onaran eşleştirme: bağlanmamış finans hareketlerini (son $days gün) aynı mağazadaki siparişlere bağlar.
     * Hareket, siparişi sisteme gelmeden önce kaydedilmiş olabilir (Trendyol sipariş API'si ~30 gün, finans 90 gün geriye gider;
     * siparişler sonradan dosyadan ya da gecikmeli senkronla gelebilir). Her senkron sonunda çalışır; idempotenttir.
     * @return array{linked:int, orders:int[]}
     */
    public function relinkUnmatched(int $days = 400): array
    {
        $sid = (int)$this->store['id'];
        $since = date('Y-m-d H:i:s', strtotime("-$days days"));
        // 1) sipariş numarası tek pakete karşılık geliyorsa: toplu SQL
        $linked = $this->db->q("UPDATE fin_transactions f
            JOIN (SELECT order_number, MIN(id) id FROM orders WHERE store_id=? GROUP BY order_number HAVING COUNT(*)=1) o ON o.order_number=f.order_number
            SET f.order_id=o.id, f.updated_at=NOW()
            WHERE f.store_id=? AND f.order_id IS NULL AND f.order_number IS NOT NULL AND f.order_number<>'' AND f.tx_date >= ?", [$sid, $sid, $since])->rowCount();
        // 2) birden çok paket: barkodla tek tek
        foreach ($this->db->all("SELECT f.id, f.order_number, f.barcode FROM fin_transactions f
            WHERE f.store_id=? AND f.order_id IS NULL AND f.tx_date >= ? AND f.order_number IN (SELECT order_number FROM orders WHERE store_id=? GROUP BY order_number HAVING COUNT(*)>1) LIMIT 20000", [$sid, $since, $sid]) as $t) {
            if ($oid = $this->matchOrder($t['order_number'], null, $t['barcode'])) { $this->db->q("UPDATE fin_transactions SET order_id=?, updated_at=NOW() WHERE id=?", [$oid, $t['id']]); $linked++; }
        }
        $orders = [];
        if ($linked) {
            $orders = array_map('intval', array_column($this->db->all("SELECT DISTINCT order_id FROM fin_transactions WHERE store_id=? AND order_id IS NOT NULL AND updated_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)", [$sid]), 'order_id'));
            foreach (array_chunk($orders, 500) as $chunk) Queue::push('profit.recalculate_orders', ['order_ids' => $chunk, 'reason' => 'relink']);
        }
        return ['linked' => $linked, 'orders' => $orders];
    }

    // ------------------------------------------------------------------ kapanış
    public function finish(): array
    {
        $sid = (int)$this->store['id'];
        // sipariş sonra gelirse: eşleşmemiş hareketleri bağla
        if ($this->relink) {
            foreach (array_chunk(array_keys($this->relink), 200) as $nums) {
                $nums = array_map('strval', $nums);
                foreach ($this->db->all("SELECT id, order_number, barcode FROM fin_transactions WHERE store_id=? AND order_id IS NULL AND order_number IN (" . Db::in($nums) . ")", [$sid, ...$nums]) as $t) {
                    $oid = $this->matchOrder($t['order_number'], null, $t['barcode']);
                    if ($oid) { $this->db->q("UPDATE fin_transactions SET order_id=?, updated_at=NOW() WHERE id=?", [$oid, $t['id']]); $this->changed[$oid] = true; }
                }
            }
        }
        // ödeme emirleri → payouts (beklenen tutar/durum hesabı Settlements modülünde)
        foreach (array_keys($this->payoutRefs) as $ref) {
            $ref = (string)$ref;
            $s = $this->db->one("SELECT SUM(amount) a, MAX(COALESCE(payment_date, DATE(tx_date))) d FROM fin_transactions WHERE store_id=? AND type=? AND payment_ref=?", [$sid, TxType::PAYMENT, $ref]);
            $now = date('Y-m-d H:i:s');
            $this->db->upsert('payouts', ['store_id' => $sid, 'payment_ref' => $ref, 'payment_date' => $s['d'], 'amount' => (int)$s['a'], 'created_at' => $now, 'updated_at' => $now],
                ['payment_date', 'amount', 'updated_at']);
            $this->stats['payouts']++;
        }
        $changed = array_keys($this->changed); $created = array_keys($this->created);
        $reason = $this->source === 'api' ? 'sync' : $this->source;
        foreach (array_chunk($changed, 500) as $chunk) Queue::push('profit.recalculate_orders', ['order_ids' => $chunk, 'reason' => $reason]);
        if ($created) Outbox::publish('order.imported.v1', ['store_id' => $sid, 'marketplace' => $this->store['marketplace'], 'source' => $this->source, 'order_ids' => $created, 'count' => count($created)]);
        if ($this->limitHit && !$this->limitReported) {
            $this->limitReported = true;
            $limit = (int)(Entitlements::limits((int)Tenant::id())['orders_per_month'] ?? 0);
            Database::platform()->insert('integration_events', ['company_id' => Tenant::id(), 'store_id' => $sid, 'marketplace' => $this->store['marketplace'], 'level' => 'warning',
                'code' => 'plan_order_limit', 'message' => "Aylık sipariş limitine ($limit) ulaşıldı; yeni siparişler aktarılmadı, mevcut siparişler güncellenmeye devam ediyor.", 'created_at' => date('Y-m-d H:i:s')]);
            Outbox::publish('store.limit_reached.v1', ['store_id' => $sid, 'marketplace' => $this->store['marketplace'], 'limit' => $limit, 'period' => date('Y-m'),
                'skipped' => $this->stats['orders_skipped_limit']], 'limit_reached:' . $sid . ':' . date('Y-m'));
        }
        $this->changed = []; $this->created = []; $this->relink = []; $this->payoutRefs = [];
        return ['stats' => $this->stats, 'changed_order_ids' => $changed, 'new_order_ids' => $created, 'limit_reached' => $this->limitHit];
    }
}
