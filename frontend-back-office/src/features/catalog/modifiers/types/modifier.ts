/**
 * ==========================================
 * MODIFIER GROUPS, OPTIONS AND RULES
 * ==========================================
 */

export type ModifierSelectionType = 'single' | 'multiple';

export type ModifierRuleAction = 'REMOVE' | 'REPLACE' | 'SCALE' | 'ADD';

export interface ModifierGroup {
  id: number;
  name: string;
  selection_type: ModifierSelectionType;
  min_select: number;
  max_select: number;
  sort_order: number;
  is_active: boolean;
  version: number;
  options_count?: number;
  products_count?: number;
  options?: ModifierOption[];
  created_at: string | null;
  updated_at: string | null;
}

export interface ModifierOption {
  id: number;
  modifier_group_id: number;
  name: string;
  /** Absent for the inventory role. */
  default_price_delta?: string;
  sort_order: number;
  is_active: boolean;
  version: number;
  rules_count?: number;
  outlet_settings?: OutletModifierSetting[];
  created_at: string | null;
  updated_at: string | null;
}

export interface OutletModifierSetting {
  id: number;
  outlet_id: number;
  modifier_option_id: number;
  /** Absent for the inventory role. */
  price_delta?: string;
  is_available: boolean;
  /** Absent for the inventory role. */
  unavailable_reason?: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface ModifierRule {
  id: number;
  action: ModifierRuleAction;
  target_raw_material_id: number;
  target_raw_material_name?: string | null;
  replacement_raw_material_id: number | null;
  replacement_raw_material_name?: string | null;
  qty: string | null;
  unit_id: number | null;
  unit_code?: string | null;
}

export interface ModifierRulesResponse {
  modifier_option_id: number;
  modifier_group_id: number;
  name: string;
  version: number;
  rules: ModifierRule[];
}

/**
 * One rule as sent to PUT /modifier-options/{option}/rules.
 */
export interface ModifierRulePayload {
  action: ModifierRuleAction;
  target_raw_material_id: number | null;
  replacement_raw_material_id: number | null;
  qty: string | null;
  unit_id: number | null;
}

export interface ModifierGroupPayload {
  name: string;
  selection_type: ModifierSelectionType;
  min_select: number;
  max_select: number;
  sort_order: number;
  is_active: boolean;
}

export interface ModifierGroupUpdatePayload extends ModifierGroupPayload {
  expected_version: number;
}

export interface ModifierOptionPayload {
  name: string;
  default_price_delta: string;
  sort_order: number;
  is_active: boolean;
}

export interface ModifierOptionUpdatePayload extends ModifierOptionPayload {
  expected_version: number;
}

export interface OutletModifierSettingPayload {
  price_delta: string;
  is_available: boolean;
  unavailable_reason: string | null;
}

// ==========================================
// PRODUCT ATTACHMENTS
// ==========================================

export interface ProductModifierAttachment {
  modifier_group_id: number;
  name: string | null;
  selection_type: ModifierSelectionType | null;
  min_select: number | null;
  max_select: number | null;
  is_active: boolean | null;
  min_select_override: number | null;
  max_select_override: number | null;
  effective_min_select: number | null;
  effective_max_select: number | null;
  options_count: number | null;
  sort_order: number;
}

export interface ProductModifierAttachmentPayload {
  modifier_group_id: number;
  min_select_override: number | null;
  max_select_override: number | null;
  sort_order: number;
}

// ==========================================
// SIMULATION
// ==========================================

export interface ModifierSimulationPayload {
  variant_id: number;
  selected_option_ids: number[];
}

export interface ModifierSimulationSelectedOption {
  id: number;
  name: string;
  modifier_group_id: number;
  modifier_group_name: string;
  price_delta: string | null;
  is_available: boolean | null;
  unavailable_reason: string | null;
}

export interface ModifierSimulationUnavailableOption {
  id: number;
  name: string;
  reason: string | null;
}

export interface ModifierSimulationComponent {
  raw_material_id: number;
  raw_material_name: string;
  raw_material_sku: string;
  base_unit_id: number;
  base_unit_code: string;
  net_qty_base: string;
  yield_percent: string;
  gross_qty_base: string;
  cost_available: boolean;
  wac_unit_cost: string | null;
  line_hpp: string | null;
}

export interface ModifierSimulationSummary {
  cost_status: 'not_applicable' | 'missing_recipe' | 'incomplete' | 'complete';
  margin_status:
    | 'not_applicable'
    | 'incomplete'
    | 'pricing_missing'
    | 'unpriced'
    | 'negative'
    | 'warning'
    | 'healthy';
  target_food_cost_percent: string;
  total_hpp: string | null;
  known_hpp_subtotal: string;
  uncosted_materials: number[];
  base_price: string | null;
  price_delta_total: string | null;
  outlet_price: string | null;
  gross_margin: string | null;
  food_cost_percent: string | null;
}

export interface ModifierSimulation {
  product_id: number;
  product_name: string;
  variant_id: number;
  variant_sku: string;
  variant_name: string;
  stock_mode: string;
  recipe_version: number;
  outlet_code: string;
  selected_options: ModifierSimulationSelectedOption[];
  unavailable_options: ModifierSimulationUnavailableOption[];
  components: ModifierSimulationComponent[];
  summary: ModifierSimulationSummary;
}

// ==========================================
// LOOKUPS (materials / units / variants)
// ==========================================

export interface ModifierLookupMaterial {
  id: number;
  name: string;
  sku: string;
  base_unit_id: number | null;
  is_active: boolean;
  is_deleted?: boolean;
  base_unit?: { id: number; code: string; name: string } | null;
}

export interface ModifierLookupUnit {
  id: number;
  code: string;
  name: string;
  dimension: string;
  is_active: boolean;
}

export interface ModifierLookupVariant {
  id: number;
  product_id: number;
  product_name: string;
  name: string;
  sku: string;
}

// ==========================================
// FILTERS AND PAGINATION
// ==========================================

export interface ModifierAffectedProduct {
  product_id: number;
  product_name: string;
  stock_mode?: string;
}

export interface ModifierGroupFilters {
  search?: string;
  selection_type?: ModifierSelectionType;
  is_active?: boolean;
  all?: 'true' | 'false';
  page?: number;
  per_page?: number;
}

export interface ModifierGroupFilterState {
  search: string;
  selection_type: string;
  is_active: string;
  page: number;
}

export interface ModifierPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}
