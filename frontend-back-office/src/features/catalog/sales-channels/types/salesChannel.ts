/**
 * ==========================================
 * SALES CHANNELS & OUTLET CONFIGURATION
 * ==========================================
 */

export type SalesChannelType = 'direct' | 'aggregator';

export interface OutletSalesChannel {
  id: number;
  outlet_id: number;
  sales_channel_id: number;
  is_active: boolean;
  commission_percent: string;
  tax_rate_percent: string;
  service_charge_rate_percent: string;
  tax_inclusive: boolean;
  service_charge_taxable: boolean;
  version: number;
  updated_by: string | null;
  updated_at: string | null;
}

export interface SalesChannel {
  id: number;
  code: string;
  name: string;
  channel_type: SalesChannelType;
  is_default: boolean;
  sort_order: number;
  is_active: boolean;
  version: number;
  /** Present on index/show, null when the outlet has no row yet. */
  outlet_setting?: OutletSalesChannel | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface SalesChannelFilters {
  search?: string;
  is_active?: 'true' | 'false';
  channel_type?: SalesChannelType;
  page?: number;
  per_page?: number;
  all?: 'true' | 'false';
}

export interface SalesChannelPayload {
  code: string;
  name: string;
  channel_type: SalesChannelType;
  sort_order?: number;
  is_active?: boolean;
}

/** `expected_version` is the optimistic lock (409 when stale). */
export interface SalesChannelUpdatePayload {
  name?: string;
  sort_order?: number;
  is_active?: boolean;
  expected_version: number;
}

export interface OutletSalesChannelPayload {
  is_active?: boolean;
  commission_percent?: string;
  tax_rate_percent?: string;
  service_charge_rate_percent?: string;
  tax_inclusive?: boolean;
  service_charge_taxable?: boolean;
  expected_version: number;
}

export interface SalesChannelPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/**
 * ==========================================
 * PER-CHANNEL ITEM PRICES
 * ==========================================
 */

export type ChannelPriceStatus =
  | 'available'
  | 'channel_price_missing'
  | 'unavailable'
  | 'outlet_not_assigned';

export interface ChannelVariantPrice {
  id: number;
  product_variant_id: number;
  variant_name: string;
  sku: string;
  product_id: number;
  product_name: string | null;
  outlet_price: string;
  outlet_available: boolean;
  outlet_unavailable_reason: string | null;
  /** Null when the channel has no explicit row for this item. */
  channel_price: string | null;
  channel_available: boolean | null;
  channel_unavailable_reason: string | null;
  /** Null when there is no channel row: availability cannot be patched yet. */
  channel_price_version: number | null;
  status: ChannelPriceStatus;
}

export interface ChannelPriceFilters {
  search?: string;
  product_id?: number;
  availability?: 'available' | 'unavailable' | 'price_missing';
  page?: number;
  per_page?: number;
  all?: 'true' | 'false';
}

/** `expected_version` 0 creates the row; it starts at version 1. */
export interface VariantChannelPricePayload {
  price: string;
  expected_version: number;
}

export interface ChannelAvailabilityPayload {
  is_available_on_channel: boolean;
  unavailable_reason?: string | null;
  expected_version: number;
}

export interface ChannelModifierPrice {
  id: number;
  modifier_option_id: number;
  option_name: string;
  modifier_group_id: number;
  modifier_group_name: string | null;
  outlet_price_delta: string;
  outlet_available: boolean;
  outlet_unavailable_reason: string | null;
  /** Null when the channel has no explicit row for this option. */
  channel_price_delta: string | null;
  channel_available: boolean | null;
  channel_unavailable_reason: string | null;
  channel_price_version: number | null;
  status: ChannelPriceStatus;
}

export interface ModifierChannelPricePayload {
  price_delta: string;
  expected_version: number;
}

export interface BulkPricingPayload {
  scope: 'variants' | 'modifier_options' | 'all';
  source_ref: string;
  markup_type: 'percent' | 'nominal';
  markup_value: string;
  rounding_step?: number;
  rounding_mode?: 'up' | 'down' | 'nearest';
  reason?: string;
}

export interface BulkPricingCounts {
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
}

export interface BulkPricingItem {
  type: 'variant' | 'modifier_option';
  item_id: number;
  status: 'created' | 'updated' | 'unchanged' | 'skipped';
  source_price?: string;
  price?: string;
  reason?: string;
}

export interface BulkPricingPreview {
  summary: {
    variants: BulkPricingCounts;
    modifier_options: BulkPricingCounts;
  };
  items: BulkPricingItem[];
}

export interface VariantChannelPriceRow {
  id: number;
  outlet_id: number;
  product_variant_id: number;
  sales_channel_id: number;
  price: string;
  is_available_on_channel: boolean;
  unavailable_reason: string | null;
  version: number;
  updated_by: string | null;
  updated_at: string | null;
}

export interface ModifierChannelPriceRow {
  id: number;
  outlet_id: number;
  modifier_option_id: number;
  sales_channel_id: number;
  price_delta: string;
  is_available_on_channel: boolean;
  unavailable_reason: string | null;
  version: number;
  updated_by: string | null;
  updated_at: string | null;
}
