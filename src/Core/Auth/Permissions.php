<?php
declare(strict_types=1);

namespace Profit360\Core\Auth;

/** Rol tabanlı erişim (RBAC). Roller firma üyeliğine bağlıdır (memberships.role). */
final class Permissions
{
    public const ALL = [
        'dashboard.view' => 'Genel bakış',
        'orders.view' => 'Siparişleri görüntüleme',
        'products.view' => 'Ürünleri görüntüleme',
        'costs.manage' => 'Maliyet girme ve düzenleme',
        'costs.retroactive' => 'Geçmişe dönük maliyet düzeltmesi',
        'stores.manage' => 'Pazaryeri bağlantıları ve senkronizasyon',
        'imports.manage' => 'Excel / CSV veri aktarımı',
        'expenses.manage' => 'Genel gider ve reklam gideri girişi',
        'pricing.use' => 'Fiyatlandırma motoru',
        'settlements.view' => 'Hakediş ve mutabakat',
        'settlements.review' => 'Hakediş inceleme kararları',
        'reports.view' => 'Raporlar',
        'reports.export' => 'Dışa aktarma (Excel / CSV / PDF)',
        'alerts.manage' => 'Uyarı kuralları',
        'settings.manage' => 'Firma ayarları ve kârlılık kuralları',
        'users.manage' => 'Kullanıcılar ve davetler',
        'billing.manage' => 'Abonelik ve ödeme',
        'data.manage' => 'Veri dışa aktarma ve silme (KVKK)',
    ];

    public const ROLES = [
        'owner' => ['label' => 'Firma sahibi', 'perms' => ['*']],
        'admin' => ['label' => 'Yönetici', 'perms' => ['*', '!data.manage', '!billing.manage']],
        'finance' => ['label' => 'Finans', 'perms' => ['dashboard.view', 'orders.view', 'products.view', 'costs.manage', 'costs.retroactive', 'imports.manage', 'expenses.manage',
            'pricing.use', 'settlements.view', 'settlements.review', 'reports.view', 'reports.export', 'alerts.manage']],
        'operator' => ['label' => 'Operasyon', 'perms' => ['dashboard.view', 'orders.view', 'products.view', 'costs.manage', 'stores.manage', 'imports.manage', 'pricing.use', 'reports.view']],
        'viewer' => ['label' => 'İzleyici', 'perms' => ['dashboard.view', 'orders.view', 'products.view', 'reports.view', 'settlements.view']],
    ];

    public static function forRole(string $role): array
    {
        $def = self::ROLES[$role]['perms'] ?? [];
        $out = in_array('*', $def, true) ? array_keys(self::ALL) : array_values(array_intersect($def, array_keys(self::ALL)));
        foreach ($def as $p) if (str_starts_with($p, '!')) $out = array_values(array_diff($out, [substr($p, 1)]));
        return $out;
    }

    public static function has(?string $role, string $perm): bool { return $role !== null && in_array($perm, self::forRole($role), true); }
}
