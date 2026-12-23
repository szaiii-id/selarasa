import { fromMinorUnits, toMinorUnits } from './money';

export type CashRoundingMode = 'none' | 'nearest_100' | 'nearest_500' | 'down_100' | 'down_500';

export interface CashRoundingResult {
  roundedAmount: string;
  roundingAmount: string;
}

/**
 * BigInt mirror of backend CashRoundingCalculator (PRD-SR-PAY-002 §6.2).
 * Amounts are 2-decimal strings; the step is expressed in minor units (sen).
 */
export const calculateCashRounding = (
  cashAmount: string,
  mode: CashRoundingMode,
): CashRoundingResult => {
  const cashMinor = toMinorUnits(cashAmount);

  if (mode === 'none' || cashMinor <= 0n) {
    return { roundedAmount: fromMinorUnits(cashMinor), roundingAmount: '0.00' };
  }

  const step = mode === 'nearest_100' || mode === 'down_100' ? 10000n : 50000n;
  const remainder = cashMinor % step;

  if (remainder === 0n) {
    return { roundedAmount: fromMinorUnits(cashMinor), roundingAmount: '0.00' };
  }

  const delta = mode.startsWith('down')
    ? -remainder
    : remainder * 2n >= step
      ? step - remainder
      : -remainder;

  const rounded = cashMinor + delta;

  if (rounded <= 0n) {
    return { roundedAmount: fromMinorUnits(cashMinor), roundingAmount: '0.00' };
  }

  return {
    roundedAmount: fromMinorUnits(rounded),
    roundingAmount: fromMinorUnits(delta),
  };
};
