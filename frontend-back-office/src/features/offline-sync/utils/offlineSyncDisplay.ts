import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  OfflineIssueSeverity,
  OfflineIssueStatus,
  OfflineIssueType,
} from '../types/offlineSync';

export const ISSUE_TYPE_LABELS: Record<OfflineIssueType, string> = {
  stock_shortage_deferred: 'Stok Kurang (Ditunda)',
  baseline_blocked_deferred: 'Baseline Biaya (Ditunda)',
  price_mismatch: 'Selisih Harga',
  late_after_shift_close: 'Setelah Shift Ditutup',
  catalog_item_missing: 'Item Katalog Hilang',
  clock_skew_detected: 'Jam Perangkat Bergeser',
  kds_suppressed: 'KDS Ditahan',
  inactive_outlet_override: 'Override Outlet Nonaktif',
  deactivated_device_override: 'Override Perangkat Nonaktif',
};

export const ISSUE_SEVERITY_LABELS: Record<OfflineIssueSeverity, string> = {
  info: 'Info',
  needs_review: 'Perlu Review',
};

export const ISSUE_STATUS_LABELS: Record<OfflineIssueStatus, string> = {
  open: 'Terbuka',
  resolved: 'Selesai',
  ignored_info: 'Info Diabaikan',
};

export const ISSUE_SEVERITY_CLASSES: Record<OfflineIssueSeverity, string> = {
  info: 'bg-info/10 text-info',
  needs_review: 'bg-warning/10 text-warning',
};

export const ISSUE_STATUS_CLASSES: Record<OfflineIssueStatus, string> = {
  open: 'bg-warning/10 text-warning',
  resolved: 'bg-success/10 text-success',
  ignored_info: 'bg-text-disabled/10 text-text-secondary',
};

const CODE_MESSAGES: Record<string, string> = {
  outlet_inactive: 'Outlet sedang nonaktif. Hanya data yang dapat dibaca.',
  outlet_context_mismatch: 'Data ini milik outlet lain.',
  issue_not_deferred: 'Issue ini bukan pemotongan stok yang tertunda.',
  issue_already_resolved: 'Issue ini sudah selesai sebelumnya.',
  stock_still_unavailable:
    'Stok masih belum dapat dipotong. Periksa stok dan baseline biaya bahan terlebih dahulu.',
  invalid_status: 'Status data tidak mengizinkan aksi ini.',
};

export const formatOfflineDateTime = (value: string | null | undefined): string => {
  if (value === null || value === undefined || value === '') return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
};

export const formatOfflineRupiah = (value: string | null | undefined): string => {
  if (value === null || value === undefined || value === '') return '—';
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return value;
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 2,
  }).format(numeric);
};

export interface OfflineSyncErrorInfo {
  message: string;
  code: string | null;
  errors: Record<string, string[]>;
}

export const parseOfflineSyncError = (error: unknown, fallback: string): OfflineSyncErrorInfo => {
  if (!isApiError(error)) {
    return { message: getErrorMessage(error, fallback), code: null, errors: {} };
  }

  const data = (error.response?.data ?? {}) as {
    code?: unknown;
    message?: unknown;
    errors?: unknown;
  };
  const code = typeof data.code === 'string' ? data.code : null;
  const message =
    (code !== null ? CODE_MESSAGES[code] : undefined) ??
    (typeof data.message === 'string' && data.message.trim() !== '' ? data.message : null) ??
    getErrorMessage(error, fallback);

  const errors: Record<string, string[]> = {};
  if (typeof data.errors === 'object' && data.errors !== null && !Array.isArray(data.errors)) {
    for (const [key, value] of Object.entries(data.errors as Record<string, unknown>)) {
      if (Array.isArray(value)) errors[key] = value.map((item) => String(item));
    }
  }

  return { message, code, errors };
};
