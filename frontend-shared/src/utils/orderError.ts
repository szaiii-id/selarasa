import { isApiError } from './getErrorMessage';
import type {
  OrderCatalogChange,
  OrderError,
  OrderErrorCode,
  OrderStockShortage,
} from '../types/order';

interface OrderErrorPayload {
  code?: string;
  message?: string;
  changes?: OrderCatalogChange[];
  errors?: OrderStockShortage[] | Record<string, string[]>;
}

const KNOWN_ERROR_CODES: OrderErrorCode[] = [
  'no_open_shift',
  'shift_not_open',
  'grace_period_exhausted',
  'catalog_changed',
  'insufficient_stock',
  'insufficient_payment',
  'idempotency_conflict',
  'already_voided',
  'version_conflict',
  'open_bill_not_open',
  'table_occupied',
  'has_draft_items',
  'empty_bill',
  'item_not_fired',
  'split_leaves_no_fired_item',
  'cannot_move_split_bill',
  'cannot_modify_equal_split_share',
  'equal_split_partially_settled',
  'supervisor_approval_required',
  'invalid_supervisor_credentials',
  'insufficient_available_stock',
  'shift_overtime_locked',
  'channel_mismatch',
  'item_already_fired',
  'payment_intent_pending',
  'payment_unsettled_exists',
  'pending_payment_intents',
  'gateway_refund_required',
  'invalid_intent_state',
  'gateway_disabled',
  'sandbox_forbidden_in_production',
  'refund_exceeds_amount',
  'refund_item_exceeds_quantity',
  'invalid_refund_state',
  'partial_refund_requires_order',
  'unsettled_refund_must_be_full',
  'mdr_rate_overlap',
  'shift_has_partially_paid_orders',
  'active_qris_intent_exists',
  'order_partially_paid',
  'payment_exceeds_remaining',
  'edc_void_reference_required',
  'product_not_restockable',
  'restock_blocked_offline_deferred',
  'restock_missing_sale_out_snapshot',
  'restock_exceeds_refunded',
  'invalid_refund_restock_state',
  'inventory_target_needs_cost_baseline',
  'inventory_unvalued_into_valued_stock',
  'validation',
];

/**
 * Normalises an API failure into the stable order error shape used by both
 * the POS and the Back Office. The backend error envelope is
 * `{ code, message, changes?, errors? }`; 422 validation failures have no
 * code and land on `validation`.
 */
export const toOrderError = (error: unknown): OrderError => {
  if (isApiError(error)) {
    const status = error.response?.status ?? null;
    const data = error.response?.data as OrderErrorPayload | undefined;
    const rawCode = data?.code;
    const code: OrderErrorCode = KNOWN_ERROR_CODES.includes(rawCode as OrderErrorCode)
      ? (rawCode as OrderErrorCode)
      : status === 422
        ? 'validation'
        : 'unknown';

    const errors = data?.errors;
    const isShortageList = Array.isArray(errors);

    return {
      code,
      status,
      message: data?.message ?? error.message ?? 'Permintaan order gagal.',
      changes: data?.changes,
      stockShortages: isShortageList ? (errors as OrderStockShortage[]) : undefined,
      validationErrors:
        !isShortageList && errors !== undefined
          ? (errors as Record<string, string[]>)
          : undefined,
    };
  }

  return {
    code: 'unknown',
    status: null,
    message: error instanceof Error ? error.message : 'Permintaan order gagal.',
  };
};
