import type { UserRole } from '@shared/types/auth';
import type {
  CostInputMode,
  MovementType,
  RawMaterial,
  StockMovement,
} from '@/features/inventory/types/inventory';

/**
 * ==========================================
 * PENGAJUAN PERSETUJUAN BIAYA
 * ==========================================
 * Pembelian dengan harga di luar ambang batas disimpan sebagai
 * stock_movement_request sampai admin/manager meninjau.
 */

export type MovementRequestStatus = 'pending' | 'approved' | 'rejected';

/** Label & gaya tampilan status pengajuan. Teks selalu text-primary agar kontras. */
export const MOVEMENT_REQUEST_STATUS_META: Readonly<
  Record<MovementRequestStatus, { label: string; badgeClass: string }>
> = {
  pending: {
    label: 'Menunggu',
    badgeClass: 'bg-warning/15 text-text-primary border border-warning/30',
  },
  approved: {
    label: 'Disetujui',
    badgeClass: 'bg-success/15 text-text-primary border border-success/30',
  },
  rejected: {
    label: 'Ditolak',
    badgeClass: 'bg-error/15 text-text-primary border border-error/30',
  },
};

/** Pilihan filter status pada halaman Persetujuan Biaya. */
export const MOVEMENT_REQUEST_STATUS_OPTIONS: ReadonlyArray<{
  value: MovementRequestStatus | '';
  label: string;
}> = [
  { value: 'pending', label: 'Menunggu' },
  { value: 'approved', label: 'Disetujui' },
  { value: 'rejected', label: 'Ditolak' },
  { value: '', label: 'Semua' },
];

/** Pengguna ringkas yang ikut dalam pengajuan/review. */
export interface MovementRequestUser {
  id: string;
  name: string;
  role: UserRole;
}

/**
 * Payload movement yang disimpan apa adanya untuk diputar ulang saat
 * disetujui. Angka tetap string desimal (bcmath di backend).
 */
export interface MovementRequestPayload {
  raw_material_id?: number;
  movement_type?: string;
  quantity?: string | number | null;
  input_qty?: string | null;
  input_unit_id?: number | null;
  cost_input_mode?: CostInputMode | null;
  gross_total_cost?: string | null;
  unit_cost?: string | null;
  discount_amount?: string | null;
  allocated_extra_cost?: string | null;
  reason?: string | null;
  reference_id?: string | null;
  [key: string]: unknown;
}

/** StockMovementRequest resource dari API. */
export interface StockMovementRequest {
  id: number;
  status: MovementRequestStatus;
  outlet_id: number;
  raw_material_id: number;
  movement_type: MovementType | string;

  payload: MovementRequestPayload;
  quantity: string | number | null;
  input_qty: string | null;
  input_unit_id: number | null;
  cost_input_mode: CostInputMode | null;
  gross_total_cost: string | null;
  unit_cost: string | null;
  discount_amount: string | null;
  allocated_extra_cost: string | null;
  reason: string | null;
  reference_id: string | null;

  variance_percent: string | number | null;
  unit_cost_snapshot: string | null;
  wac_before: string | null;

  request_fingerprint: string;
  resulting_movement_id: number | null;
  review_note: string | null;
  reviewed_at: string | null;

  requested_by?: MovementRequestUser;
  reviewed_by?: MovementRequestUser | null;
  raw_material?: RawMaterial;
  resulting_movement?: StockMovement | null;

  created_at: string | null;
  updated_at: string | null;
}

/** Query params untuk daftar pengajuan. */
export interface MovementRequestFilters {
  status?: MovementRequestStatus | '';
  raw_material_id?: number | '';
  requested_by?: string;
  start_date?: string;
  end_date?: string;
  page?: number;
  per_page?: number;
}

/** State filter halaman (disinkronkan ke URL). */
export interface MovementRequestFilterState {
  status: MovementRequestStatus | '';
  page: number;
}

/** Body approve: catatan opsional, wajib dari UI saat deviasi masih tinggi. */
export interface ApproveMovementRequestPayload {
  review_note?: string;
}

/** Body reject: catatan wajib (backend min. 3 karakter). */
export interface RejectMovementRequestPayload {
  review_note: string;
}

/**
 * ==========================================
 * PENGATURAN INVENTORY
 * ==========================================
 */

/** GET/PUT /inventory/settings. */
export interface InventorySetting {
  id: number;
  outlet_id: number;
  outlet_code?: string;
  outlet_name?: string;
  cost_variance_threshold_percent: string | number;
  created_at: string | null;
  updated_at: string | null;
}

/** Payload PUT settings (admin saja). */
export interface InventorySettingPayload {
  cost_variance_threshold_percent: number;
}

/** Nilai ambang bawaan backend saat setting belum termuat. */
export const DEFAULT_COST_VARIANCE_THRESHOLD = 30;
