export type OfflineIssueSeverity = 'info' | 'needs_review';

export type OfflineIssueStatus = 'open' | 'resolved' | 'ignored_info';

export type OfflineIssueType =
  | 'stock_shortage_deferred'
  | 'baseline_blocked_deferred'
  | 'price_mismatch'
  | 'late_after_shift_close'
  | 'catalog_item_missing'
  | 'clock_skew_detected'
  | 'kds_suppressed'
  | 'inactive_outlet_override'
  | 'deactivated_device_override';

export interface OfflineSyncOrderSummary {
  id: number;
  order_number: string;
  client_order_uuid: string | null;
  offline_ref_number: string | null;
  cashier_shift_id: number;
  completed_at: string;
  offline_occurred_at: string | null;
  device_occurred_at: string | null;
  grand_total: string;
  rounding_amount: string;
  status: string;
  inventory_deduction_status: 'posted' | 'deferred' | 'not_required';
  sync_review_status: 'none' | 'needs_review' | 'resolved';
  catalog_version_snapshot: string | null;
}

export interface OfflineSyncDeviceSummary {
  id: number;
  device_code: string;
  label: string;
  is_active: boolean;
}

export interface OfflineSyncIssue {
  id: number;
  outlet_id: number;
  order_id: number;
  pos_device_id: number | null;
  severity: OfflineIssueSeverity;
  issue_type: OfflineIssueType;
  status: OfflineIssueStatus;
  details: Record<string, unknown>;
  resolved_by: string | null;
  resolved_at: string | null;
  resolution_note: string | null;
  created_at: string;
  updated_at: string;
  is_retryable: boolean;
  order?: OfflineSyncOrderSummary | null;
  device?: OfflineSyncDeviceSummary | null;
}

export interface OfflinePosDevice {
  id: number;
  outlet_id: number;
  device_uuid: string;
  device_code: string;
  label: string;
  is_active: boolean;
  last_catalog_version: string | null;
  last_seen_at: string | null;
  last_synced_at: string | null;
  deactivated_by: string | null;
  deactivated_at: string | null;
  created_at: string | null;
}

export interface OfflineIssueMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  open_needs_review: number;
}

export interface OfflineIssueListParams {
  page?: number;
  per_page?: number;
  status?: string;
  severity?: string;
  issue_type?: string;
  date_from?: string;
  date_to?: string;
}

export interface OfflineSyncActionResult {
  message: string;
  data: {
    issue: OfflineSyncIssue;
    order: {
      id: number;
      order_number: string;
      inventory_deduction_status: 'posted' | 'deferred' | 'not_required';
      sync_review_status: 'none' | 'needs_review' | 'resolved';
    };
    issues: OfflineSyncIssue[];
  };
}
