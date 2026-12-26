/**
 * POS catalog contracts shared by the POS app and its tests.
 * Mirrors the cashier-safe payload of GET /api/v1/pos/catalog.
 */

export type PosItemStatus = 'available' | 'outlet_sold_out';

export interface PosChannel {
  id: number;
  code: string;
  name: string;
  is_default: boolean;
}

export interface PosCatalogCategory {
  id: number;
  name: string;
}

export interface PosModifierOption {
  id: number;
  name: string;
  price_delta: string;
  status: PosItemStatus;
}

export interface PosModifierGroup {
  id: number;
  name: string;
  selection_type: 'single' | 'multiple';
  effective_min_select: number;
  effective_max_select: number;
  options: PosModifierOption[];
}

export interface PosCatalogVariant {
  id: number;
  name: string;
  sku: string;
  /** Channel price, 2-decimal string. Never the template or outlet price. */
  price: string;
  status: PosItemStatus;
  is_orderable: boolean;
  blocking_reason: string | null;
  blocking_group_ids: number[];
  modifier_groups: PosModifierGroup[];
}

export interface PosCatalogProduct {
  id: number;
  name: string;
  category: { id: number; name: string } | null;
  image_url: string | null;
  variants: PosCatalogVariant[];
  /** Selling-tax flags (also present in the offline bootstrap snapshot). */
  is_taxable?: boolean;
  is_service_chargeable?: boolean;
}

export interface PosCatalogChannelMeta {
  id: number;
  code: string;
  name: string;
}

export interface PosCatalogMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  channel: PosCatalogChannelMeta;
  generated_at: string;
  /** Present only for admin/manager. */
  hidden_missing_price_count?: number;
}

export interface PosCatalogFilters {
  channel_id?: number;
  category_id?: number;
  search?: string;
  page?: number;
  per_page?: number;
}
