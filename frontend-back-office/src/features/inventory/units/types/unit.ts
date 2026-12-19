/**
 * ==========================================
 * UNIT MASTER
 * ==========================================
 * Satuan bersifat global (tidak per bahan). Konversi bisa global
 * atau spesifik per bahan (ingredient_id).
 */

export type UnitDimension = 'mass' | 'volume' | 'count' | 'packaging';

/** Tab pada halaman Satuan & Konversi. */
export type UnitTabKey = 'units' | 'global' | 'ingredient';

/**
 * Label tampilan untuk setiap dimensi. Nilai enum tetap bahasa Inggris
 * karena dikirim apa adanya ke API.
 */
export const UNIT_DIMENSION_OPTIONS: ReadonlyArray<{
  value: UnitDimension;
  label: string;
}> = [
  { value: 'mass', label: 'Massa' },
  { value: 'volume', label: 'Volume' },
  { value: 'count', label: 'Hitungan' },
  { value: 'packaging', label: 'Kemasan' },
];

/**
 * Unit resource representation returned by the API.
 */
export interface Unit {
  id: number;
  code: string;
  name: string;
  dimension: UnitDimension;
  is_active: boolean;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Payload for creating or updating a unit.
 */
export interface UnitPayload {
  code: string;
  name: string;
  dimension: UnitDimension;
  is_active?: boolean;
}

/**
 * Query parameters for the unit list.
 */
export interface UnitFilters {
  search?: string;
  dimension?: UnitDimension | '';
  is_active?: 'true' | 'false' | '';
  all?: 'true' | 'false';
  page?: number;
  per_page?: number;
}

/**
 * ==========================================
 * UNIT CONVERSION
 * ==========================================
 */

export type UnitConversionScope = 'global' | 'ingredient';

/**
 * Conversion resource representation returned by the API.
 * `multiplier` is a decimal string (NUMERIC(18,4)), mis. "12.0000".
 */
export interface UnitConversion {
  id: number;
  ingredient_id: number | null;
  scope: UnitConversionScope;
  from_unit_id: number;
  to_unit_id: number;
  multiplier: string;
  is_active: boolean;
  from_unit?: Unit;
  to_unit?: Unit;
  ingredient?: {
    id: number;
    sku: string;
    name: string;
  } | null;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Payload for creating or updating a unit conversion.
 * `ingredient_id` null/absent = aturan global.
 */
export interface UnitConversionPayload {
  ingredient_id?: number | null;
  from_unit_id: number | '';
  to_unit_id: number | '';
  multiplier: number | string | '';
  is_active?: boolean;
}

/**
 * Query parameters for the conversion list.
 * `ingredient_id` dan `scope` tidak boleh dikirim bersamaan (backend 422).
 */
export interface UnitConversionFilters {
  ingredient_id?: number | '';
  scope?: UnitConversionScope | '';
  unit_id?: number | '';
  is_active?: 'true' | 'false' | '';
  all?: 'true' | 'false';
  page?: number;
  per_page?: number;
}

/**
 * ==========================================
 * MATERIAL UNITS (GET materials/{id}/units)
 * ==========================================
 */

/**
 * Satu unit yang valid untuk sebuah bahan, lengkap dengan faktor ke
 * satuan dasar. `factor_to_base` null berarti tidak ada jalur konversi.
 */
export interface MaterialUnitOption {
  id: number;
  code: string;
  name: string;
  dimension: UnitDimension;
  is_active: boolean;
  is_base_unit: boolean;
  is_default_purchase_unit: boolean;
  is_default_recipe_unit: boolean;
  factor_to_base: string | null;
}

/**
 * Ringkasan rantai konversi yang ditampilkan ke pengguna.
 */
export interface ConversionSummary {
  /** "1 KARTON = 12 KOTAK" */
  direct: string;
  /** "setara 12.000 ML" (jika satuan dasar bahan diketahui) */
  equivalent: string | null;
  /** "Konsisten dengan rantai: 1 KARTON = 12 KOTAK" */
  alternate: string | null;
  /** Peringatan arah terbalik / tidak konsisten. */
  warning: 'reversed' | 'inconsistent' | null;
  warningText: string | null;
}
