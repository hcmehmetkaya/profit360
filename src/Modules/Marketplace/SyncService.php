<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace;

use Profit360\Core\Config;
use Profit360\Core\Db\Database;
use Profit360\Core\Db\Db;
use Profit360\Core\Events\Outbox;
use Profit360\Core\Jobs\Queue;
use Profit360\Core\Log;
use Profit360\Core\Security\Crypto;
use Profit360\Core\Tenant;
use Profit360\Modules\Marketplace\Adapters\HepsiburadaAdapter;
use Profit360\Modules\Marketplace\Dto\Window;

/**
 * Senkronizasyon orkestrasyonu — iş `marketplace.sync` {store_id, kind: full|orders|finance, trigger, run_id?}.
 *  - Pencereler: siparişler sync_from'dan (yoksa 90 gün) ama adaptörün geriye bakma sınırı içinde (Trendyol Order V2 ~30 gün);
 *    daha eski geçmiş finans kayıtlarından ve Excel aktarımından gelir. Artımlı çalışmada son başarılı noktadan `rescan` gün geri gidilir.
 *  - İmleç stores.sync_cursor'da: her adım (bir API sayfası) sonrası kaydedilir → zaman kutusu dolunca iş kendini yeniden kuyruğa koyar
 *    ve kaldığı yerden devam eder (aynı sync_runs satırı).
 *  - Hata: kimlik → store.status='auth_failed' + store.sync_failed.v1 + temizlenmiş integration_events; diğer → consecutive_failures++.
 */
final class SyncService
{
    public const KINDS = ['full', 'orders', 'finance'];
    private Db $db;

    public function __construct(?Db $db = null) { $this->db = $db ?? Database::tenant(); }

    public static function lockName(int $storeId): string { return 'p360s_' . substr(hash('sha256', (string)Tenant::current()['db_name'] . ':' . $storeId), 0, 40); }

    /** Kuyruğa koy (aynı mağaza için tek iş). @return int|null iş kimliği */
    public static function enqueue(int $storeId, string $kind, string $trigger, int $delay = 0, ?int $runId = null): ?int
    {
        $key = 'sync:' . Tenant::id() . ':' . $storeId . ($runId ? ':c' : '');
        $payload = ['store_id' => $storeId, 'kind' => $kind, 'trigger' => $trigger] + ($runId ? ['run_id' => $runId] : []);
        $id = Queue::push('marketplace.sync', $payload, null, $key, $delay, 3);
        return $id ?? (($j = Database::platform()->val("SELECT id FROM jobs WHERE unique_key=?", [$key])) ? (int)$j : null);
    }

    /** Zamanlanmış: tüm aktif mağazalar. */
    public function scheduleAll(): array
    {
        $n = 0;
        foreach ($this->db->all("SELECT id FROM stores WHERE deleted_at IS NULL AND status='active' AND marketplace<>'manual'") as $s)
            if (self::enqueue((int)$s['id'], 'full', 'schedule')) $n++;
        return ['queued' => $n];
    }

    public function run(int $storeId, string $kind, string $trigger, ?int $runId = null, ?int $seconds = null): array
    {
        $seconds ??= (int)Config::get('marketplace.sync_seconds', 40);
        if (!in_array($kind, self::KINDS, true)) $kind = 'full';
        $store = $this->db->one("SELECT * FROM stores WHERE id=? AND deleted_at IS NULL", [$storeId]);
        if (!$store) return ['skipped' => 'store_not_found'];
        if ($store['marketplace'] === 'manual' || !MarketplaceRegistry::isAvailable($store['marketplace'])) return ['skipped' => 'no_adapter'];
        if ($trigger === 'schedule' && $store['status'] !== 'active') return ['skipped' => 'store_' . $store['status']];
        if ($store['status'] === 'paused' && $trigger !== 'manual') return ['skipped' => 'store_paused'];

        $lock = self::lockName($storeId);
        if (!(int)Database::platform()->val("SELECT GET_LOCK(?, 0)", [$lock])) return ['skipped' => 'busy'];
        try { return $this->runLocked($store, $kind, $trigger, $runId, $seconds); }
        finally { Database::platform()->val("SELECT RELEASE_LOCK(?)", [$lock]); }
    }

    private function runLocked(array $store, string $kind, string $trigger, ?int $runId, int $seconds): array
    {
        $start = microtime(true);
        $sid = (int)$store['id'];
        $cur = json_decode((string)$store['sync_cursor'], true) ?: [];
        $job = $cur['job'] ?? null;
        if (!$job && $runId) return ['skipped' => 'already_completed'];    // devam işi gelmeden çalıştırma başka tetikle bitti
        // devam eden iş başka bir çalıştırmaya aitse ve yeni bir tetik geldiyse: devam edilir (aynı run)
        if ($job && $runId && (int)($job['run_id'] ?? 0) !== $runId) $runId = (int)$job['run_id'];
        $run = $runId ? $this->db->one("SELECT * FROM sync_runs WHERE id=? AND store_id=?", [$runId, $sid]) : null;
        if ($job && !$run && !empty($job['run_id'])) $run = $this->db->one("SELECT * FROM sync_runs WHERE id=? AND store_id=? AND status='running'", [$job['run_id'], $sid]);
        $now = date('Y-m-d H:i:s');
        if (!$job || !$run) {
            $job = $this->newJob($store, $cur, $kind);
            $runId = $this->db->insert('sync_runs', ['store_id' => $sid, 'kind' => $kind, 'trigger_type' => in_array($trigger, ['schedule', 'manual', 'retry', 'webhook'], true) ? $trigger : 'manual',
                'status' => 'running', 'window_from' => $job['phases'] ? $job['phases'][0]['from'] . ' 00:00:00' : null, 'window_to' => date('Y-m-d') . ' 23:59:59',
                'stats' => json_encode(self::emptyStats()), 'started_at' => $now]);
            $job['run_id'] = $runId;
            $run = ['id' => $runId, 'stats' => json_encode(self::emptyStats())];
        }
        $runId = (int)$run['id'];
        $stats = array_replace(self::emptyStats(), json_decode((string)$run['stats'], true) ?: []);
        $base = $stats;                       // önceki parçaların sayaçları (devam eden çalıştırma)
        $creds = Crypto::decryptJson($store['credentials_enc']);
        $adapter = MarketplaceRegistry::adapter($store['marketplace'], $creds, (array)($cur['state'] ?? []), 'store:' . Tenant::id() . ':' . $sid, (bool)$store['is_test_env']);
        unset($creds);
        if ($adapter instanceof HepsiburadaAdapter) {
            $db = $this->db;
            $adapter->setPackageLookup(fn(string $pn) => (bool)$db->val("SELECT 1 FROM orders WHERE store_id=? AND external_key=?", [$sid, $pn]));
        }
        $ingest = new IngestService($store, 'api', $this->db);
        $this->db->q("UPDATE stores SET last_sync_at=? WHERE id=?", [$now, $sid]);

        try {
            while ($job['phases']) {
                if (microtime(true) - $start >= $seconds) {
                    $this->saveCursor($sid, $cur, $job);
                    $this->saveStats($runId, $stats);
                    self::enqueue($sid, $kind, $trigger, 2, $runId);
                    return ['done' => false, 'run_id' => $runId, 'stats' => $stats];
                }
                $ph = &$job['phases'][0];
                $chunkTo = min($ph['to'], date('Y-m-d', strtotime($ph['chunk'] . ' +' . ($ph['size'] - 1) . ' days')));
                $w = new Window($ph['chunk'], $chunkTo);
                $res = $ph['name'] === 'orders' ? $adapter->fetchOrders($w, $ph['cursor']) : $adapter->fetchFinance($w, $ph['cursor']);
                $stats['api_calls'] += $res->apiCalls;
                foreach ($res->warnings as $wmsg) if (count($stats['warnings']) < 20) $stats['warnings'][] = mb_substr(Log::redact($wmsg), 0, 300);
                if ($res->state) $cur['state'] = array_replace((array)($cur['state'] ?? []), $res->state);
                $out = $ingest->ingest($res);
                $s = $out['stats'];
                foreach (['orders_new', 'orders_updated', 'orders_unchanged', 'orders_skipped_limit', 'tx_new', 'tx_updated', 'tx_duplicates', 'tx_needs_review', 'status_updates', 'products_created'] as $k)
                    $stats[$k] = (int)$base[$k] + $s[$k];
                $stats['duplicates_skipped'] = $stats['orders_unchanged'] + $stats['tx_duplicates'];
                if ($res->nextCursor !== null) $ph['cursor'] = $res->nextCursor;
                else {
                    $ph['cursor'] = null;
                    $cur[$ph['name'] . '_synced_to'] = $chunkTo;
                    $ph['chunk'] = date('Y-m-d', strtotime($chunkTo . ' +1 day'));
                    if ($ph['chunk'] > $ph['to']) { if ($ph['deep'] ?? false) $cur['finance_deep_on'] = date('Y-m-d'); unset($ph); array_shift($job['phases']); }
                }
                unset($ph);
                $this->saveCursor($sid, $cur, $job);
            }
        } catch (MarketplaceError $e) {
            unset($cur['job']);
            $this->saveCursor($sid, $cur, null);
            $this->saveStats($runId, $stats);
            return $this->fail($store, $runId, $e, $stats, $kind);
        } catch (\Throwable $e) {
            unset($cur['job']);
            $this->saveCursor($sid, $cur, null);
            $this->saveStats($runId, $stats);
            Log::error('sync_unexpected', ['store' => $sid, 'err' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            return $this->fail($store, $runId, new MarketplaceError(MarketplaceError::HTTP, 'Beklenmeyen bir hata nedeniyle senkronizasyon tamamlanamadı.'), $stats, $kind);
        }
        unset($cur['job']);
        $this->saveCursor($sid, $cur, null);
        // Trendyol kargo faturaları → sipariş bazında gerçek kargo hareketleri
        if ($adapter instanceof Adapters\TrendyolAdapter && in_array($kind, ['full', 'finance'], true)) {
            try { $stats['cargo_invoices'] = (new CargoInvoiceService($store, $this->db))->expand($adapter); }
            catch (\Throwable $e) { Log::error('cargo_expand_failed', ['store' => $sid, 'err' => $e->getMessage()]); }
        }
        // kendini onaran eşleştirme: sipariş gelmeden kaydedilmiş hareketleri bağla
        try { $stats['relinked'] = $ingest->relinkUnmatched()['linked']; } catch (\Throwable $e) { Log::error('relink_failed', ['store' => $sid, 'err' => $e->getMessage()]); }
        $status = $stats['warnings'] ? 'partial' : 'success';
        $this->db->q("UPDATE sync_runs SET status=?, stats=?, error=NULL, finished_at=? WHERE id=?", [$status, json_encode($stats, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $runId]);
        $this->db->q("UPDATE stores SET last_success_at=?, last_error=NULL, consecutive_failures=0, status=IF(status='auth_failed','active',status), updated_at=? WHERE id=?",
            [date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $sid]);
        return ['done' => true, 'run_id' => $runId, 'status' => $status, 'stats' => $stats];
    }

    public static function emptyStats(): array
    {
        return ['orders_new' => 0, 'orders_updated' => 0, 'orders_unchanged' => 0, 'orders_skipped_limit' => 0, 'tx_new' => 0, 'tx_updated' => 0, 'tx_duplicates' => 0,
            'tx_needs_review' => 0, 'status_updates' => 0, 'products_created' => 0, 'duplicates_skipped' => 0, 'api_calls' => 0, 'warnings' => []];
    }

    /** Yeni iş planı: faz listesi [{name, from, to, chunk, size, cursor}] */
    private function newJob(array $store, array $cur, string $kind): array
    {
        $caps = MarketplaceRegistry::adapter($store['marketplace'], [], [], '')?->capabilities() ?? [];
        $today = date('Y-m-d');
        $since = $store['sync_from'] ?: date('Y-m-d', strtotime('-90 days'));
        $phases = [];
        if (in_array($kind, ['full', 'orders'], true) && ($caps['orders'] ?? false)) {
            $from = !empty($cur['orders_synced_to']) ? max($since, date('Y-m-d', strtotime($cur['orders_synced_to'] . ' -' . (int)$caps['order_rescan_days'] . ' days'))) : $since;
            $from = max($from, date('Y-m-d', strtotime('-' . (int)$caps['order_lookback_days'] . ' days')));
            $phases[] = ['name' => 'orders', 'from' => $from, 'to' => $today, 'chunk' => $from, 'size' => max(1, (int)$caps['order_window_days']), 'cursor' => null];
        }
        if (in_array($kind, ['full', 'finance'], true) && ($caps['finance'] ?? false)) {
            $deep = ($cur['finance_deep_on'] ?? '') !== $today;
            $back = $deep ? (int)$caps['finance_deep_rescan_days'] : (int)$caps['finance_rescan_days'];
            $from = !empty($cur['finance_synced_to']) ? max($since, date('Y-m-d', strtotime($cur['finance_synced_to'] . " -$back days"))) : $since;
            $phases[] = ['name' => 'finance', 'from' => $from, 'to' => $today, 'chunk' => $from, 'size' => max(1, (int)$caps['finance_window_days']), 'cursor' => null, 'deep' => $deep];
        }
        return ['kind' => $kind, 'phases' => $phases, 'run_id' => null];
    }

    private function saveCursor(int $sid, array &$cur, ?array $job): void
    {
        if ($job) $cur['job'] = $job; else unset($cur['job']);
        $this->db->q("UPDATE stores SET sync_cursor=? WHERE id=?", [json_encode($cur, JSON_UNESCAPED_UNICODE), $sid]);
    }

    private function saveStats(int $runId, array $stats): void
    {
        $this->db->q("UPDATE sync_runs SET stats=? WHERE id=?", [json_encode($stats, JSON_UNESCAPED_UNICODE), $runId]);
    }

    private function fail(array $store, int $runId, MarketplaceError $e, array $stats, string $kind): array
    {
        $sid = (int)$store['id'];
        $msg = self::sanitize($e->getMessage(), $store);
        $auth = $e->isAuth();
        $this->db->q("UPDATE sync_runs SET status='failed', stats=?, error=?, finished_at=? WHERE id=?", [json_encode($stats, JSON_UNESCAPED_UNICODE), $msg, date('Y-m-d H:i:s'), $runId]);
        $this->db->q("UPDATE stores SET last_error=?, consecutive_failures=consecutive_failures+1" . ($auth ? ", status='auth_failed'" : '') . ", updated_at=? WHERE id=?", [$msg, date('Y-m-d H:i:s'), $sid]);
        $fails = (int)$this->db->val("SELECT consecutive_failures FROM stores WHERE id=?", [$sid]);
        Database::platform()->insert('integration_events', ['company_id' => Tenant::id(), 'store_id' => $sid, 'marketplace' => $store['marketplace'], 'level' => 'error',
            'code' => 'sync_' . $e->kind, 'message' => $msg, 'created_at' => date('Y-m-d H:i:s')]);
        // sözleşme: {store_id:int, kind:string (senkronizasyon türü full|orders|finance), message:string (temizlenmiş), auth_failed:bool}
        if ($auth || $fails >= 3)
            Outbox::publish('store.sync_failed.v1', ['store_id' => $sid, 'kind' => $kind, 'message' => $msg, 'auth_failed' => $auth],
                'sync_failed:' . $sid . ':' . $e->kind . ':' . date('YmdH'));
        Log::warning('sync_failed', ['store' => $sid, 'kind' => $e->kind, 'msg' => $msg]);
        return ['done' => true, 'run_id' => $runId, 'status' => 'failed', 'error' => $msg, 'stats' => $stats];
    }

    /** Hata metninden kimlik bilgilerini temizler (mesajlar zaten kimlik içermez; savunma amaçlı). */
    public static function sanitize(string $msg, array $store): string
    {
        $msg = (string)Log::redact($msg);
        try { foreach (Crypto::decryptJson($store['credentials_enc'] ?? null) as $k => $v) if (is_string($v) && strlen($v) >= 4 && !in_array($k, ['seller_id', 'merchant_id'], true)) $msg = str_replace($v, '[gizli]', $msg); }
        catch (\Throwable) {}
        return mb_substr($msg, 0, 1000);
    }
}
