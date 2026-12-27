import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

/**
 * ==========================================
 * MENU PRODUCTS & VARIANTS
 * ==========================================
 */

export type StockMode = 'recipe' | 'direct' | 'none';

/**
 * Current outlet's row for a variant.
 *
 * `price` is deliberately optional: the backend hides it (with
 * `default_price`) from the inventory role, so the UI must treat it as
 * possibly absent instead of rendering a fallback.
 */
export interface OutletVariantSettings {
  id: number;
  outlet_id: number;
  product_variant_id: number;
  price?: string;
  is_available: boolean;
  unavailable_reason: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Payload for PUT /variants/{variant}/outlet-settings.
 *
 * `price` is a plain decimal string ("28000.00"), never a float and never a
 * pre-formatted Rupiah value. The backend clears the reason when the variant
 * is available, so the UI sends null explicitly in that case.
 */
export interface OutletSettingsPayload {
  price: string;
  is_available: boolean;
  unavailable_reason: string | null;
}

/**
 * Variant returned by /products/{product}/variants.
 *
 * An empty `outlet_settings` list means the variant is unassigned at the
 * current outlet (never a fallback to `default_price`).
 */
export interface ProductVariant {
  id: number;
  product_id: number;
  name: string;
  sku: string;
  /** Template price. Absent for the inventory role. */
  default_price?: string;
  is_default: boolean;
  is_active: boolean;
  effectively_available: boolean;
  outlet_settings: OutletVariantSettings[];
  sort_order: number;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Product list row (GET /backoffice/catalog/products).
 */
export interface Product {
  id: number;
  category_id: number;
  category?: ProductCategory;
  name: string;
  sku: string;
  stock_mode: StockMode;
  is_taxable: boolean;
  is_service_chargeable: boolean;
  is_active: boolean;
  allow_restock_on_refund?: boolean;
  /** Product active AND a variant active AND available at the current outlet. */
  effectively_available: boolean;
  sort_order: number;
  description: string | null;
  image_url: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Product detail (GET /products/{id}, POST /products, PUT /products/{id}).
 */
export interface ProductDetail extends Product {
  variants: ProductVariant[];
}

/**
 * Query parameters accepted by the product index endpoint.
 */
export interface ProductFilters {
  search?: string;
  category_id?: number;
  stock_mode?: StockMode;
  is_active?: boolean;
  is_available?: boolean;
  page?: number;
  per_page?: number;
}

/**
 * Filter values kept in the page and synced to the URL.
 * Everything but `page` stays a string so URL hydration is lossless.
 */
export interface ProductFilterState {
  search: string;
  category_id: string;
  stock_mode: string;
  is_active: string;
  is_available: string;
  page: number;
}

/**
 * Payload for creating (all fields + default variant) or updating a product.
 * Money stays a plain decimal string ("28000.00"), never a float.
 */
export interface ProductPayload {
  category_id: number;
  name: string;
  sku: string;
  stock_mode: StockMode;
  is_taxable: boolean;
  is_service_chargeable: boolean;
  is_active: boolean;
  allow_restock_on_refund?: boolean;
  sort_order: number;
  description: string | null;
  /** Create only: template price of the default variant. */
  default_price?: string;
  /** Create only: overrides the "Default" variant name. */
  default_variant_name?: string;
  /** Create only: overrides the derived "{SKU}-DEFAULT" variant SKU. */
  default_variant_sku?: string;
}

/**
 * Payload for creating or updating a variant.
 */
export interface VariantPayload {
  name: string;
  sku: string;
  default_price?: string;
  is_default?: boolean;
  is_active?: boolean;
  sort_order?: number;
}

/**
 * Pagination metadata sent by Laravel for paginated listings.
 */
export interface ProductPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/**
 * What the product form emits: the product payload plus the staged image
 * changes, applied after the product itself is saved.
 */
export interface ProductFormSubmission {
  payload: ProductPayload;
  imageFile: File | null;
  removeImage: boolean;
}

/**
 * Outcome of saving a product with its optional image.
 * A product can be saved while its image upload fails; `imageError` then
 * carries the reason so the page can report it without losing the save.
 */
export interface SaveProductResult {
  ok: boolean;
  imageError: string | null;
}
