import type { CashRoundingMode } from '@shared/utils/paymentRounding';
import type { OutletSummary, User } from '@shared/types/auth';
import type { PosCatalogCategory, PosCatalogProduct } from '@shared/types/posCatalog';
import type { CashierShift } from '@/features/shift/types/shift';

export interface OfflineTaxConfig {
  tax_rate_percent: string;
  service_charge_rate_percent: string;
  tax_inclusive: boolean;
  service_charge_taxable: boolean;
}

export interface OfflineChannel {
  id: number;
  code: string;
  name: string;
  channel_type: 'direct';
  tax_config: OfflineTaxConfig;
}

export interface OfflinePaymentConfig {
  cash_rounding_mode: CashRoundingMode;
  require_reference_for_edc: boolean;
  max_split_payments: number;
}

export interface OfflineCatalogProduct extends PosCatalogProduct {
  is_taxable?: boolean;
  is_service_chargeable?: boolean;
}

export interface OfflineCatalogBundle {
  products: OfflineCatalogProduct[];
  categories: PosCatalogCategory[];
}

export interface OfflineBootstrap {
  catalog_version: string;
  server_time: string;
  offline_session_max_hours: number;
  outlet: {
    id: number;
    code: string;
    name: string;
    timezone: string;
  };
  channels: OfflineChannel[];
  tax_config: OfflineTaxConfig;
  payment_methods: string[];
  payment_config: OfflinePaymentConfig;
  categories: PosCatalogCategory[];
  products: OfflineCatalogProduct[];
  catalogs: Record<string, OfflineCatalogBundle>;
}

export interface OfflineDeviceMeta {
  key: 'device';
  device_uuid: string;
  device_id?: number | null;
  device_code?: string | null;
  label?: string | null;
  last_catalog_version?: string | null;
  local_seq: number;
}

export interface OfflineCatalogCache {
  key: 'catalog';
  bootstrap: OfflineBootstrap;
  clock_offset_ms: number;
  cached_at: string;
  last_online_verified_at: string;
  storage_persisted: boolean;
}

export interface OfflineSessionMeta {
  key: 'session';
  user: User;
  accessible_outlets: OutletSummary[];
  default_outlet_id: number | null;
  outlet: OfflineBootstrap['outlet'] | null;
  cashier_shift: CashierShift | null;
  last_online_verified_at: string;
  expires_at: string;
}

export interface OfflineSyncLease {
  key: 'sync_lease';
  owner: string;
  expires_at: number;
}

export type OfflinePaymentMethod = 'cash' | 'edc_debit' | 'edc_credit';

export interface OfflineOrderModifier {
  modifier_option_id: number;
  group_name: string;
  option_name: string;
  price_delta: string;
}

export interface OfflineOrderItemPayload {
  variant_id: number;
  quantity: number;
  product_name: string;
  variant_name: string;
  sku: string;
  unit_base_price: string;
  unit_modifiers_total: string;
  unit_price: string;
  line_subtotal: string;
  is_taxable: boolean;
  is_service_chargeable: boolean;
  selected_option_ids: number[];
  modifiers: OfflineOrderModifier[];
  notes: string | null;
}

export interface OfflineOrderPaymentPayload {
  payment_method: OfflinePaymentMethod;
  amount: string;
  cash_received: string | null;
  reference_number: string | null;
  issuer_label: string | null;
  card_last4: string | null;
}

export interface OfflineOrderPayload {
  client_order_uuid: string;
  offline_ref_number: string;
  cashier_shift_id: number;
  cashier_user_id: string;
  channel_id: number;
  tax_config: OfflineTaxConfig;
  rounding_mode: CashRoundingMode;
  device_occurred_at: string;
  occurred_at: string;
  catalog_version: string;
  customer_note: string | null;
  subtotal_amount: string;
  service_charge_amount: string;
  item_tax_amount: string;
  service_charge_tax_amount: string;
  tax_amount: string;
  rounding_amount: string;
  grand_total: string;
  items: OfflineOrderItemPayload[];
  payments: OfflineOrderPaymentPayload[];
}

export type OfflineOutboxStatus = 'pending' | 'failed_retryable' | 'rejected_validation';

export interface OfflineOutboxOrder extends OfflineOrderPayload {
  status: OfflineOutboxStatus;
  local_seq: number;
  created_at: string;
  last_attempt_at: string | null;
  last_error: string | null;
  sync_attempts: number;
  channel_name: string;
  channel_code: string;
  tax_inclusive: boolean;
}

export interface OfflineSyncIssue {
  id: number;
  issue_type: string;
  severity: 'info' | 'needs_review';
  status: string;
  details: Record<string, unknown>;
}

export interface OfflineSyncOrderResult {
  client_order_uuid: string;
  status: 'synced' | 'synced_with_review' | 'already_synced' | 'rejected_validation';
  order_id?: number;
  order_number?: string;
  offline_ref_number?: string;
  inventory_deduction_status?: string;
  sync_review_status?: string;
  issues?: OfflineSyncIssue[];
  code?: string;
  message?: string;
  errors?: Record<string, string[]>;
}

export interface OfflineSyncResponse {
  server_time: string;
  results: OfflineSyncOrderResult[];
}

export interface OfflineOverrideState {
  code: 'outlet_inactive' | 'device_deactivated';
  message: string;
}

export interface OfflineGuardState {
  action: string;
  pendingCount: number;
}
