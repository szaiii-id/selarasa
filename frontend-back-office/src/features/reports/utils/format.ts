import { formatRupiah, toMinorUnits } from '@shared/utils/money';

/** Exact money display for report payloads (2-decimal strings). */
export const formatReportMoney = (value: string | null | undefined): string => {
  if (value === null || value === undefined || value === '') return '-';

  try {
    return formatRupiah(toMinorUnits(value));
  } catch {
    return '-';
  }
};

/** Percent badge: the API already returns 2-decimal strings or null. */
export const formatPercent = (value: string | null | undefined): string =>
  value === null || value === undefined ? '-' : `${value}%`;

/** Signed delta badge, null-safe. */
export const formatDelta = (value: string | null | undefined): string =>
  value === null || value === undefined ? 'Baru' : `${value}%`;
