import type {
  DiscrepancyReason,
  DiscrepancyResolution,
  StockTransferStatus,
} from '../types/transfer';

export const TRANSFER_STATUS_LABELS: Record<StockTransferStatus, string> = {
  draft: 'Draft',
  in_transit: 'Dalam Perjalanan',
  received: 'Diterima',
  cancelled: 'Dibatalkan',
};

export const TRANSFER_STATUS_CLASSES: Record<StockTransferStatus, string> = {
  draft: 'bg-text-disabled/10 text-text-secondary',
  in_transit: 'bg-warning/15 text-warning',
  received: 'bg-success/10 text-success',
  cancelled: 'bg-error/10 text-error',
};

export const DISCREPANCY_REASON_LABELS: Record<DiscrepancyReason, string> = {
  damaged_in_transit: 'Rusak di perjalanan',
  spoilage: 'Basi / busuk',
  short_shipped: 'Kurang dikirim',
  lost: 'Hilang',
  other: 'Lainnya',
};

export const DISCREPANCY_RESOLUTION_LABELS: Record<DiscrepancyResolution, string> = {
  transit_loss: 'Catat sebagai selisih transit (loss)',
  return_to_source: 'Kembalikan ke outlet sumber',
};

export const TRANSFER_EVENT_LABELS: Record<string, string> = {
  created: 'Draft dibuat',
  updated: 'Draft diperbarui',
  dispatched: 'Dikirim',
  received: 'Diterima',
  cancelled: 'Dibatalkan',
};

export const ageBadgeLabel = (isCritical48h: boolean, isOverdue24h: boolean): string => {
  if (isCritical48h) return '>48 jam';
  if (isOverdue24h) return '>24 jam';
  return '';
};

export const computeShortagePreview = (
  sentQty: string,
  receivedQty: string | number | null | undefined,
): string => {
  const sent = Number(sentQty);
  const receivedText = receivedQty === null || receivedQty === undefined ? '' : String(receivedQty).trim();
  const received = receivedText === '' ? Number.NaN : Number(receivedText);

  if (!Number.isFinite(sent) || !Number.isFinite(received)) {
    return '0.0000';
  }

  const shortage = sent - received;
  if (!Number.isFinite(shortage) || shortage <= 0) {
    return '0.0000';
  }

  return shortage.toFixed(4);
};
