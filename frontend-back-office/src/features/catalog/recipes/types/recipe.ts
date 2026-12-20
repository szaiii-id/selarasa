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

/**
 * ==========================================
 * VARIANT RECIPE BUILDER (detail, preview, save, copy, clear)
 * ==========================================
 * The payload shapes mirror the BOM FormRequests: quantities are plain
 * dot-decimal strings and the version is the optimistic lock.
 */

/** One recipe line of the builder, as sent by RecipeItemResource. */
export interface RecipeDetailItem {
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
  /** Absent for the inventory role. */
  cost_available?: boolean;
  wac_unit_cost?: string | null;
  line_hpp?: string | null;
}

/**
 * Costing and pricing summary of one variant's resolved recipe.
 * The inventory resource omits it entirely, together with every money field.
 */
export type RecipeDetailSummary = RecipeOverviewSummary;

/**
 * GET /backoffice/catalog/variants/{variant}/recipe.
 * `outlet_code`, `summary` and the per-line cost fields are absent for the
 * inventory role (RecipeInventoryResource).
 */
export interface RecipeDetail {
  product_id: number;
  product_name: string;
  variant_id: number;
  variant_sku: string;
  variant_name: string;
  stock_mode: StockMode;
  recipe_version: number;
  outlet_code?: string;
  items: RecipeDetailItem[];
  summary?: RecipeDetailSummary;
}

/** One line in a preview or save payload. */
export interface RecipeItemPayload {
  raw_material_id: number;
  unit_id: number;
  /** Dot decimal, at most 4 decimals: "1.5000" is valid, "1,5" is not. */
  net_qty: string;
  sort_order: number;
}

/** POST .../recipe/preview. */
export interface RecipePreviewPayload {
  items: RecipeItemPayload[];
}

/** PUT .../recipe. `reason` is optional for a save, mandatory for a clear. */
export interface RecipeSavePayload {
  items: RecipeItemPayload[];
  expected_version: number;
  reason?: string | null;
}

/** DELETE .../recipe: the reason is mandatory. */
export interface RecipeClearPayload {
  expected_version: number;
  reason: string;
}

/** POST .../recipe/copy: the source variant must not be the target. */
export interface RecipeCopyPayload {
  source_variant_id: number;
  expected_version: number;
  reason?: string | null;
}

/**
 * A line being edited before it is sent to the API.
 * `net_qty` keeps the id-ID display form (comma decimal) while typing.
 */
export interface RecipeLineDraft {
  /** Local-only key so reordering keeps the input focus stable. */
  key: string;
  raw_material_id: number | '';
  unit_id: number | '';
  net_qty: string;
}

/** Where the debounced preview stands for the current draft. */
export type RecipePreviewStatus = 'idle' | 'pending' | 'ready' | 'error';

/** Minimal material shape the builder dropdowns need. */
export interface RecipeMaterialOption {
  value: number;
  label: string;
  sku: string;
}

/**
 * ==========================================
 * RECIPE REVISION HISTORY
 * ==========================================
 * Append-only audit log of a variant's recipe. The list endpoint sends the
 * metadata only; one revision's snapshot and diff are loaded on demand.
 * The snapshot never contains rupiah, so it is safe for the inventory role.
 */

export type RecipeRevisionChangeType = 'create' | 'update' | 'copy' | 'clear';

/** One entry of GET .../recipe/revisions. */
export interface RecipeRevisionListItem {
  id: number;
  version: number;
  change_type: RecipeRevisionChangeType;
  reason: string | null;
  changed_by: number | null;
  changed_by_name: string | null;
  /** Source version, only for a copy. */
  source_version: number | null;
  created_at: string;
}

/** One stored line of a revision snapshot. */
export interface RecipeRevisionSnapshotItem {
  raw_material_id: number;
  unit_id: number;
  net_qty: string;
  yield_percent: string | null;
  net_qty_base: string | null;
  gross_qty_base: string | null;
}

/** A line that was added to or removed from the recipe. */
export interface RecipeRevisionDiffLine {
  raw_material_id: number;
  unit_id: number;
  net_qty: string;
}

/** A line whose quantity or unit changed, with the previous values. */
export interface RecipeRevisionChangedLine extends RecipeRevisionDiffLine {
  previous_unit_id: number;
  previous_net_qty: string;
}

export interface RecipeRevisionDiff {
  added: RecipeRevisionDiffLine[];
  removed: RecipeRevisionDiffLine[];
  changed: RecipeRevisionChangedLine[];
}

/** GET .../recipe/revisions/{revision}. */
export interface RecipeRevisionDetail extends RecipeRevisionListItem {
  source_variant_id: number | null;
  items_snapshot: RecipeRevisionSnapshotItem[];
  diff: RecipeRevisionDiff;
}

/** Pagination metadata of the revision history. */
export interface RecipeRevisionPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}
