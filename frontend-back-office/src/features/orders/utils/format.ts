import { formatRupiah, toMinorUnits } from '@shared/utils/money';

/**
 * Exact money display for order amounts: 2-decimal strings are summed as
 * BigInt minor units, never parsed as floats.
 */
export const formatOrderMoney = (value: string | null | undefined): string => {
  if (value === null || value === undefined || value === '') return '-';

  try {
    return formatRupiah(toMinorUnits(value));
  } catch {
    return '-';
  }
};
