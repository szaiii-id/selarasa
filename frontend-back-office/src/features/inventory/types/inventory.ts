import type { UserRole } from '@shared/types/auth';
import type { Unit } from '@/features/inventory/units/types/unit';

/**
 * ==========================================
 * RAW MATERIAL CATEGORY
 * ==========================================
 */

/**
 * Raw Material Category resource representation returned by the API.
 */
export interface RawMaterialCategory {
  id: number;
  name: string;
  description: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Payload for creating or updating a raw material category.
 */
export interface RawMaterialCategoryPayload {
  name: string;
  description?: string | null;
}

/**
 * Query parameters for filtering and paginating the category list.
 */
export interface RawMaterialCategoryFilters {
  keyword?: string;
  page?: number;
  per_page?: number;
  all?: 'true' | 'false';
}

/**
 * State for managing filter values in the UI components.
 */
export interface RawMaterialCategoryFilterState {
  keyword: string;
  page: number;
}

/**
 * ==========================================
 * RAW MATERIAL
 * ==========================================
 */

/**
 * Raw Material resource representation returned by the API.
 */
export interface RawMaterial {
  id: number;
  category_id: number;
  sku: string;
  name: string;
  unit: string;
  /**
   * Kolom satuan baru dari API. Opsional karena beberapa komponen
   * membangun potongan RawMaterial ringan hanya untuk preview.
   */
  base_unit_id?: number | null;
  default_purchase_unit_id?: number | null;
  default_recipe_unit_id?: number | null;
  yield_percent?: number;
  current_stock: number;
  minimum_stock: number;
  is_active: boolean;
  is_low_stock: boolean;
  /**
   * Valuasi persediaan dari outlet default. Opsional karena resource backend
   * belum selalu mengirimkannya; UI menyembunyikan kolom bila tidak ada.
   */
  wac_unit_cost?: string | number | null;
  inventory_value?: string | number | null;
  needs_cost_baseline?: boolean;
  
  category?: RawMaterialCategory;
  base_unit?: Unit | null;
  default_purchase_unit?: Unit | null;
  default_recipe_unit?: Unit | null;
  
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Payload for creating or updating a raw material.
 */
export interface RawMaterialPayload {
  category_id: number | '';
  sku: string;
  name: string;
  unit: string;
  base_unit_id?: number | null;
  default_purchase_unit_id?: number | null;
  default_recipe_unit_id?: number | null;
  yield_percent?: number;
  minimum_stock: number | '';
  is_active?: boolean;
}

/**
 * Query parameters for filtering and paginating the raw material list.
 */
export interface RawMaterialFilters {
  search?: string;
  category_id?: number | '';
  is_active?: boolean | '';
  is_low_stock?: boolean | '';
  is_out_of_stock?: boolean | '';
  page?: number;
  per_page?: number;
}

/**
 * State for managing filter values in the UI components.
 */
export interface RawMaterialFilterState {
  search: string;
  category_id: number | '';
  is_active: boolean | '';
  is_low_stock: boolean | '';
  is_out_of_stock: boolean | ''; 
  page: number;
}

/**
 * Total valuasi outlet default dari GET /inventory/valuation-summary.
 * Hanya tersedia untuk admin/manager; role inventory tidak boleh menerimanya.
 */
export interface ValuationSummary {
  outlet_id: number;
  outlet_code: string;
  total_inventory_value: string;
  materials_count: number;
  needs_cost_baseline_count: number;
}

/**
 * ==========================================
 * STOCK MOVEMENT (AUDIT TRAIL)
 * ==========================================
 */

/**
 * Available movement types. The first three are the legacy contract, the rest
 * is the costed vocabulary of the Moving WAC ledger (see StockMovement model
 * on the backend). REVERSAL is written only by the reversal endpoint.
 */
export type MovementType =
  | 'IN'
  | 'OUT'
  | 'ADJUSTMENT'
  | 'PURCHASE_IN'
  | 'BONUS_IN'
  | 'MANUAL_OUT'
  | 'WASTE_OUT'
  | 'MANUAL_ADJUST'
  | 'REVERSAL'
  | 'SALE_OUT'
  | 'SALE_REVERSAL'
  | 'REFUND_RESTOCK'
  | 'TRANSFER_OUT'
  | 'TRANSFER_IN'
  | 'TRANSFER_RETURN';

/**
 * Asal biaya yang ditulis backend pada setiap baris ledger.
 * Nilai ini datang apa adanya dari API (`cost_source`).
 */
export type CostSource =
  | 'purchase'
  | 'bonus'
  | 'manual'
  | 'wac'
  | 'reversal'
  | 'refund_restock'
  | 'legacy_unvalued';

/** Kategori tampilan untuk memilih tipe movement. */
export type MovementCategory = 'in' | 'out' | 'adjust';

/** How the nota cost is entered. */
export type CostInputMode = 'total' | 'per_unit';

/**
 * One hop of the conversion chain returned by the preview endpoint.
 */
export interface ConversionPathHop {
  from_unit_id: number;
  from_unit_code: string;
  to_unit_id: number;
  to_unit_code: string;
  multiplier: string;
  factor: string;
  direction: 'forward' | 'reverse';
  scope: 'global' | 'ingredient';
}

/**
 * Response of POST /inventory/movements/preview. Every quantity and money
 * field is a decimal string (bcmath) so no precision is lost in the browser.
 */
export interface MovementPreview {
  raw_material_id: number;
  outlet_id: number;
  movement_type: MovementType;
  input_unit_id: number | null;
  input_unit_code: string | null;
  input_qty: string;
  base_unit_id: number | null;
  base_unit_code: string | null;
  conversion_factor: string;
  conversion_path: ConversionPathHop[];
  qty_delta: string;
  stock_before: string;
  stock_after: string;
  wac_before: string;
  wac_after: string;
  unit_cost: string | null;
  gross_total_cost: string | null;
  discount_amount: string | null;
  allocated_extra_cost: string | null;
  net_total_cost: string | null;
  cost_source: string | null;
  value_before: string;
  value_delta: string;
  value_after: string;
  requires_approval: boolean;
  variance_percent: string | null;
}

/**
 * Stock Movement resource representation returned by the API.
 */
export interface StockMovement {
  id: number;
  raw_material_id: number;
  user_id: string;
  movement_type: MovementType;
  
  quantity: number;
  balance_before: number;
  balance_after: number;
  outlet_id?: number | null;
  qty_delta?: string;
  input_unit_id?: number | null;
  input_qty?: string | null;
  cost_input_mode?: CostInputMode | null;
  gross_total_cost?: string | null;
  discount_amount?: string | null;
  allocated_extra_cost?: string | null;
  net_total_cost?: string | null;
  unit_cost_snapshot?: string | null;
  wac_before?: string | null;
  wac_after?: string | null;
  value_before?: string | null;
  value_delta?: string | null;
  value_after?: string | null;
  cost_source?: CostSource | string | null;
  reference_movement_id?: number | null;
  /** True untuk baris REVERSAL hasil endpoint koreksi. */
  is_reversal?: boolean;
  /** ID baris REVERSAL yang mengoreksi movement ini (dimuat pada list). */
  reversed_by_movement_id?: number | null;
  approved_by?: string | null;
  
  reason: string;
  reference_id: string | null;
  
  created_at: string | null;
  created_at_human: string | null;
  
  raw_material?: RawMaterial;
  user?: {
    id: string;
    name: string;
    role: UserRole;
  };
}

/**
 * Payload for creating a new stock movement.
 * Note: Stock movements are immutable and cannot be updated.
 *
 * Quantities and costs are sent as decimal strings with a dot separator
 * ("12.5", "12500.00") so the backend bcmath pipeline keeps full precision.
 * Send either `quantity` (base unit) or `input_qty` + `input_unit_id`.
 */
export interface StockMovementPayload {
  raw_material_id: number | '';
  movement_type: MovementType | '';
  quantity?: number | string | '';
  input_qty?: string;
  input_unit_id?: number | '';
  cost_input_mode?: CostInputMode;
  gross_total_cost?: string;
  unit_cost?: string;
  discount_amount?: string;
  allocated_extra_cost?: string;
  /** Admin/manager verification of an anomalous purchase price. */
  anomaly_acknowledged?: boolean;
  reason: string;
  reference_id?: string | null;
}

/**
 * Query parameters for filtering and paginating the stock movement list.
 */
export interface StockMovementFilters {
  raw_material_id?: number | '';
  movement_type?: MovementType | '';
  user_id?: string | '';
  start_date?: string;
  end_date?: string;
  page?: number;
  per_page?: number;
}

/**
 * State for managing filter values in the UI components.
 */
export interface StockMovementFilterState {
  raw_material_id: number | '';
  movement_type: MovementType | '';
  /**
   * Filter cost_source diterapkan di sisi klien: endpoint index backend
   * belum menerima parameter ini, jadi hanya menyaring baris halaman aktif.
   */
  cost_source: CostSource | '';
  start_date: string;
  end_date: string;
  page: number;
}