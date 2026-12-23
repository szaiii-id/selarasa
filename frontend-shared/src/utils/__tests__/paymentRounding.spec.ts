import { describe, expect, it } from 'vitest';
import { calculateCashRounding } from '../paymentRounding';

describe('calculateCashRounding', () => {
  it('mirrors the backend rounding matrix', () => {
    const cases = [
      ['100440.00', 'nearest_100', '100400.00', '-40.00'],
      ['100450.00', 'nearest_100', '100500.00', '50.00'],
      ['100250.00', 'nearest_500', '100500.00', '250.00'],
      ['100249.00', 'nearest_500', '100000.00', '-249.00'],
      ['100485.00', 'down_100', '100400.00', '-85.00'],
      ['100485.00', 'down_500', '100000.00', '-485.00'],
      ['485.00', 'down_500', '485.00', '0.00'],
      ['100485.00', 'none', '100485.00', '0.00'],
    ] as const;

    for (const [amount, mode, rounded, rounding] of cases) {
      expect(calculateCashRounding(amount, mode)).toEqual({
        roundedAmount: rounded,
        roundingAmount: rounding,
      });
    }
  });

  it('never rounds a small amount to zero', () => {
    expect(calculateCashRounding('49.00', 'down_500')).toEqual({
      roundedAmount: '49.00',
      roundingAmount: '0.00',
    });
  });
});
