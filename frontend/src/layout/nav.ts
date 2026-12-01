import type { LucideIcon } from 'lucide-react';
import { LayoutDashboard, ShoppingCart, Package, Calculator, PieChart, Store, Percent, Truck, Undo2, Megaphone, Receipt, Tags, Landmark, FileBarChart, Bell, Settings, CreditCard, BadgePercent, Trophy } from 'lucide-react';
import type { FeatureKey, Permission } from '@/api/types';
import { t } from '@/i18n';

export interface NavItem {
  to: string;
  label: string;
  icon: LucideIcon;
  perm?: Permission;
  /** Paket özelliği yoksa menüde kilit simgesiyle görünür; sayfa yükseltme çağrısı gösterir. */
  feature?: FeatureKey;
  /** Ortak filtreleri (tarih, mağaza…) bu sayfaya taşı. */
  carryFilters?: boolean;
  comingSoon?: boolean;
  group: keyof typeof t.nav.groups;
}

/** Sol menü — sıra ürün tanımındaki sıradır. */
export const NAV: NavItem[] = [
  { to: '/', label: t.nav.dashboard, icon: LayoutDashboard, perm: 'dashboard.view', carryFilters: true, group: 'overview' },
  { to: '/orders', label: t.nav.orders, icon: ShoppingCart, perm: 'orders.view', carryFilters: true, group: 'overview' },
  { to: '/products', label: t.nav.products, icon: Package, perm: 'products.view', carryFilters: true, group: 'overview' },
  { to: '/costs', label: t.nav.costs, icon: Calculator, perm: 'products.view', group: 'overview' },
  { to: '/profitability', label: t.nav.profitability, icon: PieChart, perm: 'dashboard.view', carryFilters: true, group: 'overview' },
  { to: '/marketplaces', label: t.nav.marketplaces, icon: Store, perm: 'dashboard.view', group: 'operations' },
  { to: '/commissions', label: t.nav.commissions, icon: Percent, perm: 'reports.view', carryFilters: true, group: 'costs' },
  { to: '/shipping', label: t.nav.shipping, icon: Truck, perm: 'reports.view', carryFilters: true, group: 'costs' },
  { to: '/returns', label: t.nav.returns, icon: Undo2, perm: 'reports.view', carryFilters: true, group: 'costs' },
  { to: '/ads', label: t.nav.ads, icon: Megaphone, perm: 'reports.view', carryFilters: true, group: 'costs' },
  { to: '/expenses', label: t.nav.expenses, icon: Receipt, perm: 'reports.view', feature: 'expenses', carryFilters: true, group: 'costs' },
  { to: '/pricing', label: t.nav.pricing, icon: Tags, perm: 'pricing.use', feature: 'pricing', group: 'finance' },
  { to: '/promotions', label: t.nav.promotions, icon: BadgePercent, perm: 'pricing.use', feature: 'pricing', group: 'finance' },
  { to: '/buybox', label: t.nav.buybox, icon: Trophy, perm: 'pricing.use', feature: 'pricing', group: 'finance' },
  { to: '/settlements', label: t.nav.settlements, icon: Landmark, perm: 'settlements.view', feature: 'settlements', carryFilters: true, group: 'finance' },
  { to: '/reports', label: t.nav.reports, icon: FileBarChart, perm: 'reports.view', carryFilters: true, group: 'finance' },
  { to: '/notifications', label: t.nav.notifications, icon: Bell, perm: 'dashboard.view', group: 'system' },
  { to: '/settings', label: t.nav.settings, icon: Settings, group: 'system' },
  { to: '/billing', label: t.nav.billing, icon: CreditCard, group: 'system' },
];
