import type {
  ApAgingBucketKey,
  GoodsReceiptStatus,
  PurchaseOrderStatus,
  SupplierInvoiceStatus,
  SupplierPaymentStatus,
} from '../types/purchasing';

export const PO_STATUS_LABELS: Record<PurchaseOrderStatus, string> = {
  draft: 'Draft',
  issued: 'Diterbitkan',
  partially_received: 'Diterima Sebagian',
  received: 'Diterima Lengkap',
  short_closed: 'Ditutup Kurang',
  cancelled: 'Dibatalkan',
};

export const PO_STATUS_CLASSES: Record<PurchaseOrderStatus, string> = {
  draft: 'bg-text-disabled/10 text-text-secondary',
  issued: 'bg-info/10 text-info',
  partially_received: 'bg-warning/10 text-warning',
  received: 'bg-success/10 text-success',
  short_closed: 'bg-text-disabled/15 text-text-secondary',
  cancelled: 'bg-error/10 text-error',
};

export const GR_STATUS_LABELS: Record<GoodsReceiptStatus, string> = {
  draft: 'Draft',
  posted: 'Diposting',
  cancelled: 'Dibatalkan',
};

export const GR_STATUS_CLASSES: Record<GoodsReceiptStatus, string> = {
  draft: 'bg-text-disabled/10 text-text-secondary',
  posted: 'bg-success/10 text-success',
  cancelled: 'bg-error/10 text-error',
};

export const INVOICE_STATUS_LABELS: Record<SupplierInvoiceStatus, string> = {
  unpaid: 'Belum Dibayar',
  partially_paid: 'Dibayar Sebagian',
  paid: 'Lunas',
  voided: 'Dibatalkan',
};

export const INVOICE_STATUS_CLASSES: Record<SupplierInvoiceStatus, string> = {
  unpaid: 'bg-warning/10 text-warning',
  partially_paid: 'bg-info/10 text-info',
  paid: 'bg-success/10 text-success',
  voided: 'bg-error/10 text-error',
};

export const PAYMENT_STATUS_LABELS: Record<SupplierPaymentStatus, string> = {
  posted: 'Tercatat',
  voided: 'Dibatalkan',
};

export const PAYMENT_STATUS_CLASSES: Record<SupplierPaymentStatus, string> = {
  posted: 'bg-success/10 text-success',
  voided: 'bg-error/10 text-error',
};

export const PAYMENT_METHOD_OPTIONS = [
  { value: 'cash', label: 'Tunai' },
  { value: 'bank_transfer', label: 'Transfer Bank' },
  { value: 'transfer', label: 'Transfer' },
  { value: 'giro', label: 'Giro' },
  { value: 'cheque', label: 'Cek' },
  { value: 'other', label: 'Lainnya' },
] as const;

export const PAYMENT_METHOD_LABELS: Record<string, string> = Object.fromEntries(
  PAYMENT_METHOD_OPTIONS.map((option) => [option.value, option.label]),
);

export const AP_BUCKET_LABELS: Record<ApAgingBucketKey, string> = {
  not_due: 'Belum Jatuh Tempo',
  overdue_1_7: 'Terlambat 1–7 hari',
  overdue_8_30: 'Terlambat 8–30 hari',
  overdue_31_60: 'Terlambat 31–60 hari',
  overdue_61_plus: 'Terlambat 61+ hari',
};

export const AP_BUCKET_ORDER: ApAgingBucketKey[] = [
  'not_due',
  'overdue_1_7',
  'overdue_8_30',
  'overdue_31_60',
  'overdue_61_plus',
];

export const REJECT_REASON_OPTIONS = [
  { value: 'damaged', label: 'Rusak' },
  { value: 'expired', label: 'Kedaluwarsa' },
  { value: 'wrong_spec', label: 'Spesifikasi Salah' },
  { value: 'short_weight', label: 'Berat Kurang' },
  { value: 'other', label: 'Lainnya' },
] as const;

export const REJECT_REASON_LABELS: Record<string, string> = Object.fromEntries(
  REJECT_REASON_OPTIONS.map((option) => [option.value, option.label]),
);

export const formatDateID = (value: string | null | undefined): string => {
  if (!value) return '—';
  const parsed = new Date(value.length === 10 ? `${value}T00:00:00` : value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleDateString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  });
};

export const formatDateTimeID = (value: string | null | undefined): string => {
  if (!value) return '—';
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return value;
  return parsed.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

export const todayLocalDate = (): string => {
  const now = new Date();
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');
  return `${now.getFullYear()}-${month}-${day}`;
};
