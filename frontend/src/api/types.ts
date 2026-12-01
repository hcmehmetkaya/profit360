/**
 * PROFIT360 REST API v1 yük tipleri — docs/API.md sözleşmesinin birebir yansıması.
 * Para alanları: ondalık string ("1234.56") ya da null (bilinmiyor — ASLA 0 ile doldurulmaz).
 * Oran alanları: `_pct` sonekli string yüzde ("21.50").
 */

export type Money = string | null;
export type Pct = string | null;
/** YYYY-MM-DD */
export type DateStr = string;
/** YYYY-MM-DD HH:MM:SS (Europe/Istanbul) */
export type DateTimeStr = string;

// ------------------------------------------------------------------ genel
export interface ApiErrorBody {
  error: {
    code: ApiErrorCode | string;
    message: string;
    fields?: Record<string, string>;
    feature?: FeatureKey;
    limit?: string;
    max?: number;
    reason?: string;
    retry_after?: number;
    request_id?: string;
  };
}
export type ApiErrorCode =
  | 'unauthenticated' | 'plan_limit' | 'forbidden' | 'not_found' | 'no_company' | 'login_required'
  | 'csrf_failed' | 'validation_failed' | 'account_locked' | 'company_suspended' | 'rate_limited'
  | 'maintenance' | 'tenant_not_ready' | 'invalid_token' | 'method_not_allowed' | 'server_error' | 'network_error';

export interface PageMeta { page: number; per_page: number; total: number }
export interface Paged<T, M = PageMeta> { data: T[]; meta: M }
export interface Ok { ok: true }

export type ReportFilters = {
  date_from?: DateStr;
  date_to?: DateStr;
  store_id?: string;
  marketplace?: string;
  category?: string;
  brand?: string;
  product_id?: string;
  q?: string;
};

// ------------------------------------------------------------------ kimlik
export type Role = 'owner' | 'admin' | 'finance' | 'operator' | 'viewer';
export type Permission =
  | 'dashboard.view' | 'orders.view' | 'products.view' | 'costs.manage' | 'costs.retroactive' | 'stores.manage'
  | 'imports.manage' | 'expenses.manage' | 'pricing.use' | 'settlements.view' | 'reports.view' | 'reports.export'
  | 'alerts.manage' | 'settings.manage' | 'users.manage' | 'billing.manage' | 'data.manage';
export type FeatureKey =
  | 'profit' | 'costs' | 'orders' | 'products' | 'reports_basic' | 'reports_advanced' | 'imports' | 'alerts' | 'pricing'
  | 'settlements' | 'expenses' | 'production_costs' | 'advanced_finance' | 'priority_support' | 'multi_company' | 'custom_integrations';
export type SubscriptionStatus = 'trialing' | 'active' | 'past_due' | 'cancelled_active' | 'expired' | 'none';

export interface MeUser { id: number; email: string; name: string; email_verified: boolean; is_superadmin: boolean; locale: string | null }
export interface MeCompanyRef { id: number; name: string; is_demo: boolean; role: Role; status: 'active' | 'suspended' }
export interface MeCompany { id: number; name: string; slug: string; is_demo: boolean; status: string; mode: string; sector: string | null; currency: string }
export interface PlanLimits { stores: number; orders_per_month: number; users: number; companies: number }
export interface SubscriptionSummary {
  plan: string | null;
  plan_name: string | null;
  status: SubscriptionStatus;
  trial_ends_at: DateTimeStr | null;
  current_period_end: DateTimeStr | null;
  cancel_at_period_end: boolean;
  pending_plan: string | null;
  limits: PlanLimits;
  features: (FeatureKey | '*')[];
  usage: { orders: number };
  can_write: boolean;
}
export interface Me {
  user: MeUser;
  companies: MeCompanyRef[];
  company: MeCompany | null;
  role: Role | null;
  permissions: Permission[];
  subscription: SubscriptionSummary | null;
  csrf: string;
}

export interface RegisterInput { name: string; email: string; password: string; company_name: string; accept_terms: boolean; sector?: string; phone?: string }

export interface Company {
  id: number; slug: string; name: string; legal_name: string | null; tax_office: string | null; tax_no: string | null;
  phone: string | null; city: string | null; sector: 'trade' | 'manufacturer' | 'mixed' | null; currency: string;
  is_demo: number | boolean; mode: string; status: string; created_at?: DateTimeStr;
}

/** Sunum biçimi (RulesValidator::present). GET iç biçimi döndürebilir — bkz. normalizeRules. */
export interface ProfitRules {
  commission_rate: Pct;
  shipping_estimate: Money;
  service_fee_estimate: Money;
  packaging_per_order: Money;
  return_shipping_estimate: Money;
  return_handling_cost: Money;
  default_resellable: boolean;
  commission_base: 'after_seller_discount' | 'after_all_discounts' | 'gross';
  fee_vat_rate: Pct;
  fees_include_vat: boolean;
}

export interface CompanyUser { id: number; name: string; email: string; role: Role; role_label: string; last_login_at: DateTimeStr | null; joined_at?: DateTimeStr }
export interface Invitation { id: number; email: string; role: Role; expires_at: DateTimeStr; created_at: DateTimeStr }
export interface RoleDef { code: Role; label: string; permissions: Permission[] }
export interface UsersPayload { users: CompanyUser[]; invitations: Invitation[]; roles: RoleDef[] }

// ------------------------------------------------------------------ abonelik
export interface Plan {
  code: string; name: string; description: string | null; price_monthly: Money; price_yearly: Money; currency: string;
  limits: PlanLimits; features: FeatureKey[]; highlights: string[]; is_custom_quote: boolean;
}
export interface Payment {
  id: number; plan_code?: string; amount: Money; currency?: string; status: 'pending' | 'paid' | 'failed' | 'rejected' | 'refunded' | string;
  provider: string; reference?: string | null; billing_period?: string; created_at: DateTimeStr; paid_at?: DateTimeStr | null; company_name?: string;
}
export interface BankInfo { bank_name?: string; account_name?: string; iban?: string; note?: string }
export interface BillingOverview {
  subscription: SubscriptionSummary;
  payments: Payment[];
  events?: { id?: number; type: string; created_at: DateTimeStr; data?: unknown }[];
  providers: ('manual' | 'paytr')[];
  bank_info?: BankInfo;
}
export interface CheckoutInput { plan_code: string; billing_period: 'monthly' | 'yearly'; coupon_code?: string; provider: 'manual' | 'paytr' }
export interface CheckoutResult { payment_id: number; status?: 'pending'; bank_info?: BankInfo; reference?: string; iframe_token?: string; amount?: Money }
export interface CouponResult { valid?: boolean; code?: string; original_amount?: Money; discount?: Money; amount?: Money; final_amount?: Money; message?: string }

// ------------------------------------------------------------------ mağazalar
export interface CredentialField { key: string; label: string; secret: boolean; help?: string | null }
export interface Marketplace { code: string; name: string; status: 'available' | 'coming_soon'; credential_fields: CredentialField[]; docs_url?: string | null }
export interface StoreRules { [k: string]: unknown }
export interface Store {
  id: number; marketplace: string; name: string; status: 'active' | 'paused' | 'error' | string; external_seller_id: string | null;
  credentials_hint: string | null; last_sync_at: DateTimeStr | null; last_success_at: DateTimeStr | null; last_error: string | null;
  sync_from: DateStr | null; rules: StoreRules | null; is_test_env: boolean;
}
export interface SyncRun {
  id: number; kind: 'full' | 'orders' | 'finance' | string; trigger_type: string; status: 'queued' | 'running' | 'success' | 'failed' | string;
  stats: Record<string, number> | null; error: string | null; started_at: DateTimeStr | null; finished_at: DateTimeStr | null;
}

// ------------------------------------------------------------------ aktarım
export type ImportKind = 'costs' | 'products' | 'orders' | 'transactions' | 'expenses' | 'ad_spends';
export interface ImportUpload { id: number; columns: string[]; preview: (string | number | null)[][]; suggested_mapping: Record<string, number | string | null>; fields?: { key: string; label: string; required?: boolean }[] }
export interface ImportStatus { id: number; kind: ImportKind; status: 'uploaded' | 'queued' | 'running' | 'done' | 'failed' | string; stats: Record<string, number> | null; errors: { row: number; field: string; message: string }[]; file_name?: string; created_at?: DateTimeStr }

// ------------------------------------------------------------------ ürün ve maliyet
export interface Listing { store_id: number; marketplace: string; list_price: Money }
export interface ProductPeriod { units_sold: number; net_sales: Money; contribution_profit: Money; margin_pct: Pct }
export interface Product {
  id: number; sku: string; barcode: string | null; name: string; brand: string | null; category: string | null; vat_pct: Pct;
  is_manufactured: boolean; current_cost: Money; cost_updated_at: DateTimeStr | null; listings: Listing[]; period?: ProductPeriod;
}
export type CostComponentKey = 'purchase' | 'raw_material' | 'labor' | 'energy' | 'packaging' | 'waste' | 'freight' | 'customs' | 'overhead';
export interface CostVersion {
  id: number; valid_from: DateStr; components: Partial<Record<CostComponentKey, Money>>; total: Money; source: string;
  is_correction: boolean; reason: string | null; created_by_name: string | null; created_at: DateTimeStr;
}
export interface ProductDetail extends Product { cost_versions?: CostVersion[]; last30?: ProductPeriod }
export interface CostInput { components: Partial<Record<CostComponentKey, string>>; valid_from?: DateStr; reason?: string }
export interface MissingCostRow { id: number; sku: string; name: string; barcode?: string | null; affected_orders: number; affected_sales: Money }

// ------------------------------------------------------------------ siparişler
export type ProfitStatus = 'ESTIMATED' | 'FINALIZED' | 'RECONCILED' | 'INCOMPLETE';
export type Profitability = 'loss' | 'low' | 'healthy' | 'missing';
export interface OrderRow {
  id: number; order_number: string; order_date: DateTimeStr; marketplace: string; store_id: number; store_name: string;
  status: string; status_label: string; items: { name: string; sku: string; barcode: string | null; qty: number }[]; item_count: number;
  sales_incl_vat: Money; net_sales: Money; product_cost: Money; commission: Money; shipping: Money; ad_cost: Money; other_costs: Money;
  contribution_profit: Money; margin_pct: Pct; profit_status: ProfitStatus | null; profit_status_label: string | null; flags: string[];
}
export interface OrderTotals { sales_incl_vat: Money; net_sales: Money; product_cost: Money; commission: Money; shipping: Money; ad_cost: Money; other_costs: Money; contribution_profit: Money; margin_pct?: Pct }
export type TraceBasis = 'actual' | 'estimated' | 'rule' | 'allocated';
export interface TraceItem { component: string; component_label?: string; amount: Money; basis: TraceBasis; refs: (number | string)[]; note: string; line_id: number | string | null }
export interface ProfitHistory { calc_version: number; status: ProfitStatus; contribution_profit: Money; engine_version: string; reason: string | null; computed_at: DateTimeStr }
export interface OrderLine {
  id: number; sku: string; barcode: string | null; name: string; product_id: number | null; qty: number; unit_price: Money;
  cancelled_qty?: number; returned_qty?: number; return_resellable?: boolean | null; seller_discount?: Money; marketplace_discount?: Money;
  vat_pct?: Pct; net_sales?: Money; product_cost?: Money; unit_cost?: Money; contribution_profit?: Money; margin_pct?: Pct;
}
export interface OrderTransaction {
  id: number; type: string; type_label: string; raw_type: string | null; amount: Money; tx_date: DateStr | null; due_date: DateStr | null;
  payment_date: DateStr | null; is_paid: boolean; description: string | null; needs_review: boolean;
}
export interface OrderDetail {
  order: Partial<OrderRow> & { id: number; order_number: string; order_date: DateTimeStr; marketplace: string; store_name?: string; status_label?: string; customer_city?: string | null; package_count?: number };
  lines: OrderLine[];
  profit: (Partial<Record<'gross_sales' | 'sales_incl_vat' | 'output_vat' | 'net_sales' | 'product_cost' | 'commission' | 'shipping' | 'service_fee' | 'packaging' | 'return_cost' | 'ad_cost' | 'other_direct' | 'contribution_profit' | 'withholding' | 'expected_payout', Money>> & {
    marketplace_view?: { sales_incl_vat: Money; commission_incl_vat: Money; commission_basis: 'actual' | 'estimated'; after_commission: Money; other_deductions_incl_vat: Money; expected_payout: Money };
    margin_pct?: Pct; status: ProfitStatus; status_label?: string; missing: string[]; flags: string[]; trace: TraceItem[]; history: ProfitHistory[]; engine_version?: string; computed_at?: DateTimeStr;
  }) | null;
  transactions: OrderTransaction[];
}

// ------------------------------------------------------------------ genel bakış
export interface Kpis {
  gross_sales: Money; net_sales: Money; orders: number | null; units_sold: number | null; product_cost: Money; commission: Money; shipping: Money;
  ad_cost: Money; return_cost: Money; operating_expenses: Money; contribution_profit: Money; operating_profit: Money; margin_pct: Pct;
  pending_payouts: Money; received_payouts: Money; avg_basket: Money; profit_per_order: Money; return_rate_pct: Pct; loss_orders: number | null;
  missing_cost_products: number | null; incomplete_orders: number | null;
  sales_incl_vat?: Money; complete_net_sales?: Money; service_fee?: Money; packaging?: Money; other_direct?: Money; unallocated_ad_cost?: Money;
}
export interface DashboardSummary {
  period: { from: DateStr; to: DateStr };
  kpis: Kpis;
  compare: Partial<Kpis> | null;
  data_quality: { incomplete_orders: number; estimated_orders: number; note: string | null };
}
export interface TimeseriesPoint { date: DateStr; net_sales: Money; contribution_profit: Money; costs: Money }
export interface BreakdownRow { key: string; label: string; net_sales: Money; contribution_profit: Money; margin_pct: Pct; amount?: Money; orders?: number; units_sold?: number; [k: string]: unknown }
export interface TopProduct { product_id: number; name: string; sku: string; units_sold: number; net_sales: Money; contribution_profit: Money; margin_pct: Pct }
export interface MonthlyRow { month: string; net_sales: Money; contribution_profit: Money; costs?: Money; orders?: number; margin_pct?: Pct }
export interface PayoutDay { date: DateStr; expected: Money; received: Money; count: number }
export interface Alert {
  id: number; rule: string; severity: 'info' | 'warning' | 'critical' | string; title: string; body: string | null;
  action_url: string | null; created_at: DateTimeStr; status: 'open' | 'read' | 'dismissed' | string;
}
export interface OnboardingStep { key: 'company' | 'store' | 'import' | 'costs' | 'report'; label: string; done: boolean; url: string | null }
export interface Onboarding { percent: number; steps: OnboardingStep[] }
export interface DashboardActions { onboarding: Onboarding; actions: Alert[] }

// ------------------------------------------------------------------ raporlar
export type ColumnType = 'money' | 'pct' | 'int' | 'text' | 'date';
export interface ReportColumn { key: string; label: string; type: ColumnType }
export interface ReportDef { key: string; name: string; group: string; description: string; feature: FeatureKey | null; columns: ReportColumn[]; chart: { type: 'line' | 'bar' | 'area' | 'pie' | string; x: string; y: string | string[] } | null }
export interface ReportResult { columns: ReportColumn[]; rows: Record<string, unknown>[]; totals: Record<string, unknown> | null; chart_data: Record<string, unknown>[] | null; notes: string[] }
export interface ExportStatus { id: number; status: 'queued' | 'running' | 'done' | 'failed' | string; file_name?: string; error?: string | null }

// ------------------------------------------------------------------ giderler
export interface Expense { id: number; category_id: number; category_name?: string; description: string; expense_date: DateStr; amount: Money; vat_pct: Pct; store_id: number | null; recurring: 'monthly' | null }
export interface ExpenseCategory { id: number; name: string; code?: string }
export interface AdSpend { id: number; store_id: number | null; product_id: number | null; product_name?: string | null; spend_date: DateStr; amount: Money; channel: string; note: string | null }

// ------------------------------------------------------------------ fiyatlandırma
export interface PriceEval { price: Money; net_sales: Money; output_vat: Money; commission: Money; shipping: Money; service_fee: Money; unit_cost: Money; packaging: Money; ad_cost: Money; profit: Money; margin_pct: Pct; markup_pct: Pct }
export interface PricingQuoteInput {
  product_id?: number; unit_cost: string; commission_pct: string; shipping: string; service_fee?: string; packaging?: string; ad_cost?: string;
  vat_pct?: string; target_margin_pct: string; min_margin_pct?: string; current_price?: string; campaign_discount_pct?: string; rounding?: 'none' | '90' | '99' | 'integer';
}
export interface PricingQuote {
  fixed_costs_ex_vat?: Money; break_even_price: Money; min_price: Money; target_price: Money; recommended_price: Money;
  recommended: PriceEval | null; current?: PriceEval | null; campaign?: PriceEval | null; comparison?: { price_delta: Money; profit_per_unit_delta: Money } | null; without_ads?: PriceEval | null; warnings?: string[];
}
export interface PricingDefaults { unit_cost: Money; commission_pct: Pct; shipping: Money; current_price: Money; vat_pct?: Pct; service_fee?: Money; packaging?: Money }
export interface SimulationRow { product_id: number | null; sku: string | null; name?: string; current: PriceEval; new: PriceEval; expected_qty: number }
export interface SimulationResult { rows: SimulationRow[]; totals: { current_profit: Money; new_profit: Money }; note: string }

// ------------------------------------------------------------------ hakediş
export interface SettlementSummary { expected_total: Money; received_total: Money; overdue_total: Money; difference_total: Money; upcoming: { date: DateStr; amount: Money }[]; by_store: { store_id: number; store_name: string; expected: Money; received: Money; difference?: Money }[] }
export interface Payout { id: number; store_id: number; store_name?: string; payout_date: DateStr; expected: Money; received: Money; difference: Money; status: 'matched' | 'difference' | 'unmatched'; reference?: string | null }
export interface SettlementTx extends OrderTransaction { order_id: number | null; order_number: string | null; store_name?: string; review_note?: string | null; resolution?: string | null }

// ------------------------------------------------------------------ uyarılar
export interface AlertSettings { low_margin_threshold_pct: Pct; target_margin_pct: Pct; return_rate_threshold_pct: Pct; shipping_increase_pct: Pct; [k: string]: unknown }

// ------------------------------------------------------------------ destek
export interface Ticket { id: number; subject: string; status: string; priority?: string; created_at: DateTimeStr; updated_at?: DateTimeStr; company_name?: string; last_message?: string }
export interface TicketMessage { id: number; body: string; author_name: string; is_staff: boolean; created_at: DateTimeStr }

// ------------------------------------------------------------------ super admin
export interface AdminMetrics {
  users: number; companies: number; active_subscriptions: number; trialing: number; cancelled: number; expired?: number;
  mrr: Money; arr: Money; churn_pct: Pct; plan_distribution: { plan: string; plan_name?: string; count: number }[]; [k: string]: unknown;
}
export interface AdminCompany { id: number; name: string; slug: string; status: string; is_demo: boolean | number; plan_code?: string | null; subscription_status?: string | null; users?: number; created_at: DateTimeStr; owner_email?: string | null }
export interface AdminUser { id: number; email: string; name: string; status: string; is_superadmin: boolean | number; last_login_at: DateTimeStr | null; created_at: DateTimeStr }
export interface Coupon { id: number; code: string; type?: 'percent' | 'fixed' | string; value?: string; percent_off?: Pct; amount_off?: Money; max_uses?: number | null; used?: number; valid_until?: DateStr | null; plan_codes?: string[] | null; active: boolean | number }
export interface AdminJob { id: number; type: string; status: string; attempts: number; last_error: string | null; run_at?: DateTimeStr; created_at: DateTimeStr; company_id?: number | null }
export interface IntegrationError { id: number; company_id: number | null; company_name?: string; source?: string; marketplace?: string; message: string; created_at: DateTimeStr; level?: string }
export interface AuditEntry { id: number; actor?: string; actor_type?: string; user_email?: string; action: string; target: string | null; ip?: string | null; created_at: DateTimeStr; data?: unknown }
export interface FeatureFlag { key: string; enabled: boolean; description?: string; value?: unknown }
