export type StockOpnameStatus = 'draft' | 'in_progress' | 'submitted' | 'posted' | 'cancelled';
export type StockOpnameScope = 'full' | 'category' | 'selected';

export interface StockOpnameUnitRef {
  id: number;
  code: string;
  name: string;
}

export interface StockOpnameMaterialRef {
  id: number;
  sku: string;
  name: string;
  base_unit_id: number | null;
  is_active: boolean;
  is_deleted: boolean;
  deleted_at: string | null;
  base_unit: StockOpnameUnitRef | null;
}

export interface StockOpnameItem {
  id: number;
  stock_opname_id: number;
  raw_material_id: number;
  base_unit_id: number | null;
  base_unit: StockOpnameUnitRef | null;
  counted_qty: string | null;
  input_unit_id: number | null;
  input_qty: string | null;
  reason_code: string | null;
  notes: string | null;
  stock_movement_id: number | null;
  counted_by: string | null;
  counted_at: string | null;
  is_recount_flagged: boolean;
  has_concurrent_movements: boolean;
  raw_material: StockOpnameMaterialRef | null;
  system_qty_snapshot?: string | null;
  variance_qty?: string | null;
  concurrent_movements_qty?: string | null;
  wac_snapshot?: string | null;
  variance_value?: string | null;
}

export interface StockOpnameEventItem {
  id: number;
  stock_opname_id: number;
  event_type: string;
  actor_id: string;
  actor: { id: string; name: string } | null;
  payload: Record<string, unknown>;
  created_at: string | null;
}

export interface StockOpname {
  id: number;
  outlet_id: number;
  opname_number: string;
  scope_type: StockOpnameScope;
  scope_meta: Record<string, unknown> | null;
  status: StockOpnameStatus;
  is_blind_count: boolean;
  cutoff_at: string | null;
  snapshot_refresh_count: number;
  notes: string | null;
  rejection_reason: string | null;
  cancel_reason: string | null;
  created_by: string;
  submitted_by: string | null;
  approved_by: string | null;
  cancelled_by: string | null;
  submitted_at: string | null;
  posted_at: string | null;
  cancelled_at: string | null;
  version: number;
  created_at: string | null;
  updated_at: string | null;
  items_count: number | null;
  counted_items_count: number | null;
  recount_items_count: number | null;
  items: StockOpnameItem[];
  events: StockOpnameEventItem[];
}

export interface StockOpnameMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface StockOpnameListResponse {
  data: StockOpname[];
  meta: StockOpnameMeta;
}

export interface StockOpnameResponse {
  data: StockOpname;
}

export interface StockOpnameCreatePayload {
  scope_type: StockOpnameScope;
  scope_meta?: Record<string, unknown>;
  notes?: string | null;
  is_blind_count?: boolean;
}

export interface StockOpnameItemPayload {
  id: number;
  counted_qty?: string | null;
  input_unit_id?: number | null;
  input_qty?: string | null;
  reason_code?: string | null;
  notes?: string | null;
}

export interface StockOpnameLookupMaterial {
  id: number;
  sku: string;
  name: string;
  base_unit_id: number | null;
  is_active: boolean;
  is_deleted?: boolean;
  category_id?: number | null;
  category?: { id: number; name: string } | null;
  base_unit?: StockOpnameUnitRef | null;
}

export interface StockOpnameLookupUnit {
  id: number;
  code: string;
  name: string;
  dimension: string;
  is_active: boolean;
}

export const OPNAME_REASON_CODES = [
  'spoilage',
  'shrinkage',
  'measurement_error',
  'unrecorded_waste',
  'found_stock',
  'other',
] as const;
