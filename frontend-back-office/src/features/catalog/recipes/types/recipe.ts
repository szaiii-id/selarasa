import type { StockMode } from '@/features/catalog/products/types/product';

/**
 * ==========================================
 * RECIPE OVERVIEW, COST SUMMARY & SETTINGS
 * ==========================================
 * Money and percentages are decimal strings ("6000.00", "18.75") as sent by
 * the backend; Number() is only ever used for display, never for a payload.
 */

export type CostStatus = 'not_applicable' | 'missing_recipe' | 'incomplete' | 'complete';

export type MarginStatus =
  | 'not_applicable'
  | 'incomplete'
  | 'pricing_missing'
  | 'unpriced'
  | 'negative'
  | 'warning'
  | 'healthy';

/** One recipe line. Cost fields are absent for the inventory role. */
export interface RecipeOverviewItem {
  raw_material_id: number;
  raw_material_name: string;
  raw_material_sku: string;
  input_unit_id: number;
  input_unit_code: string;
  net_qty: string;
  base_unit_code: string;
  net_qty_base: string;
  yield_percent: string;
  gross_qty_base: string;
  conversion_path: string;
  cost_available?: boolean;
  wac_unit_cost?: string | null;
  line_hpp?: string | null;
}

/**
 * Costing and pricing summary of a variant's resolved recipe.
 * `total_hpp` is null unless costing is complete; price, margin and food cost
 * are null when they cannot be evaluated.
 */
export interface RecipeOverviewSummary {
  cost_status: CostStatus;
  margin_status: MarginStatus;
  target_food_cost_percent: string;
  total_hpp: string | null;
  known_hpp_subtotal: string;
  uncosted_materials: number[];
  outlet_price: string | null;
  gross_margin: string | null;
  food_cost_percent: string | null;
}

/**
 * One overview row: a variant with its recipe identity and, for admin and
 * manager only, the cost summary. The inventory resource omits `summary`.
 */
export interface RecipeOverviewRow {
  product_id: number;
  product_name: string;
  product_sku: string;
  category_id: number;
  category_name: string | null;
  variant_id: number;
  variant_sku: string;
  variant_name: string;
  is_active: boolean;
  stock_mode: StockMode;
  recipe_version: number;
  has_recipe: boolean;
  items: RecipeOverviewItem[];
  summary?: RecipeOverviewSummary;
}

/** Query parameters accepted by GET /backoffice/catalog/recipes. */
export interface RecipeOverviewFilters {
  search?: string;
  category_id?: number;
  stock_mode?: StockMode;
  is_active?: boolean;
  has_recipe?: boolean;
  /** Admin / manager only: inventory receives 403. */
  cost_status?: CostStatus;
  margin_status?: MarginStatus;
  page?: number;
  per_page?: number;
}

/**
 * Filter values kept in the page and synced to the URL.
 * Everything but `page` stays a string so URL hydration is lossless.
 */
export interface RecipeOverviewFilterState {
  search: string;
  category_id: string;
  stock_mode: string;
  is_active: string;
  has_recipe: string;
  cost_status: string;
  margin_status: string;
  page: number;
}

/** Pagination metadata sent by Laravel for paginated listings. */
export interface RecipeOverviewPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/** The catalogue policy of the active outlet. */
export interface CatalogSetting {
  outlet_id: number;
  target_food_cost_percent: string;
  updated_by: string | null;
  updated_at: string | null;
}

/** PUT /backoffice/catalog/settings: a dot-decimal string, e.g. "35.00". */
export interface CatalogSettingPayload {
  target_food_cost_percent: string;
}

/** The four attention counters above the overview table. */
export type RecipeSummaryKey =
  | 'missing_recipe'
  | 'incomplete_hpp'
  | 'over_target'
  | 'negative_margin';

/**
 * Counts are read from each filtered query's `meta.total`, so they cover the
 * whole catalogue rather than the visible page. Null while loading or when
 * the count could not be fetched.
 */
export type RecipeSummaryCounts = Record<RecipeSummaryKey, number | null>;
