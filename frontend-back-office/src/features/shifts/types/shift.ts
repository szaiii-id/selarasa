import type {
  CashDrawerMovement,
  ShiftReconciliationReport,
  XReport,
} from '@shared/types/shiftReconciliation';

/**
 * Defines the possible statuses for a cashier shift session.
 */
export type ShiftStatus = 'open' | 'closed';

export type ReconciliationStatus = 'open' | 'pending_count' | 'reconciled' | 'legacy_unreconciled';

/**
 * Represents the master shift data (e.g., Morning, Evening, Night).
 */
export interface MasterShift {
    id: number;
    name: string;
    start_time: string;
    end_time: string;
    is_active: boolean;
    created_at: string;
    updated_at: string;
}

/**
 * Represents an individual cashier's shift session for backoffice monitoring.
 * Money is a 2-decimal bcmath string, never a float.
 */
export interface CashierShift {
    id: number;
    outlet_id?: number;
    user_id: string;
    shift_id: number;
    opening_balance: string;
    closing_balance: string | null;
    expected_balance: string | null;
    variance: string | null;
    status: ShiftStatus;
    version: number;
    reconciliation_status: ReconciliationStatus;
    notes: string | null;
    started_at: string;
    ended_at: string | null;

    shift?: MasterShift;
    user?: {
        id: string;
        name: string;
        username: string;
    };
    closed_by_user?: {
        id: string;
        name: string;
        username: string;
    };

    handovers?: ShiftHandover[];
    reconciliation?: ShiftReconciliationReport | null;
}

/**
 * Payload for a two-stage force close: a closing balance reconciles now, a
 * null closing balance only cuts the session (`pending_count`).
 */
export interface ForceClosePayload {
    expected_version: number;
    closing_balance: string | null;
    notes: string;
    denomination_breakdown?: Record<number, number> | null;
}

/**
 * Physical count for a shift already cut by a force close.
 */
export interface ReconcilePayload {
    expected_version: number;
    closing_balance: string;
    denomination_breakdown?: Record<number, number> | null;
    notes?: string | null;
}

export interface CashMovementPayload {
    type: 'CASH_IN' | 'CASH_OUT';
    category: string;
    amount: string;
    reason: string;
    reference_note?: string | null;
    approval_username?: string | null;
    approval_pin?: string | null;
}

export interface PaymentSetting {
    outlet_id: number;
    cash_rounding_mode: 'none' | 'nearest_100' | 'nearest_500' | 'down_100' | 'down_500';
    enabled_payment_methods: string[];
    require_reference_for_edc: boolean;
    require_reference_for_transfer: boolean;
    max_split_payments: number;
    gateway_enabled: boolean;
    gateway_provider: 'sandbox' | 'midtrans' | null;
    credential_profile_key: string | null;
    qris_mode: 'manual_static' | 'dynamic_gateway' | 'both';
    qris_expiry_seconds: number;
    version: number;
    updated_by: string | null;
    updated_at: string | null;
}

export interface ReconciliationSetting {
    outlet_id: number;
    cash_out_approval_threshold: string;
    variance_note_threshold: string;
    blind_close_enabled: boolean;
    enforce_cash_out_balance_guard: boolean;
    version: number;
    updated_by: string | null;
    updated_at: string | null;
}

/**
 * Standard API Response wrapper.
 */
export interface ApiResponse<T> {
    message: string;
    data: T;
}

/**
 * Standard Paginated API Response wrapper.
 */
export interface PaginatedResponse<T> {
    data: T[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

/**
 * Represents a handover record when a cashier shift is transferred from one user to another.
 */
export interface ShiftHandover {
    id: number;
    from_user_id?: string;
    to_user_id?: string;
    amount_counted: string;
    expected_at_handover?: string | null;
    variance_at_handover?: string | null;
    blind_close_applied?: boolean;
    denomination_breakdown?: Record<string, number> | null;
    notes: string | null;
    counted_at?: string | null;
    created_at: string;
    from_user: {
        id: string;
        name: string;
    } | null;
    to_user: {
        id: string;
        name: string;
    } | null;
}

export type { CashDrawerMovement, ShiftReconciliationReport, XReport };
