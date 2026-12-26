import { fromMinorUnits, toMinorUnits } from '@shared/utils/money';

/**
 * Integer-rupiah equal split preview. Matches the backend allocation: floor
 * cents per share, with the remainder cents spread one-by-one over the last
 * shares, so the preview always sums to the bill grand total.
 */
export const allocateEqualSplitGrandTotals = (grandTotal: string, parts: number): string[] => {
  if (!Number.isInteger(parts) || parts < 2 || parts > 20) return [];

  const cents = toMinorUnits(grandTotal);
  const divisor = BigInt(parts);
  const base = cents / divisor;
  const remainder = Number(cents % divisor);
  const firstExtraIndex = parts - remainder;

  return Array.from({ length: parts }, (_, index) =>
    fromMinorUnits(base + (index >= firstExtraIndex ? 1n : 0n)),
  );
};
