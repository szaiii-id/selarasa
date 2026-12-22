import { describe, expect, it } from 'vitest';
import { formatRupiah, fromMinorUnits, toMinorUnits } from '../money';

describe('money', () => {
  it('parses money strings into minor units exactly', () => {
    expect(toMinorUnits('35000')).toBe(3500000n);
    expect(toMinorUnits('35000.5')).toBe(3500050n);
    expect(toMinorUnits('35000.50')).toBe(3500050n);
    expect(toMinorUnits('-0.01')).toBe(-1n);
    // Beyond Number.MAX_SAFE_INTEGER: still exact.
    expect(toMinorUnits('9999999999999999.99')).toBe(999999999999999999n);
  });

  it('rejects malformed money', () => {
    expect(() => toMinorUnits('abc')).toThrow();
    expect(() => toMinorUnits('1e3')).toThrow();
    expect(() => toMinorUnits('1.001')).toThrow();
  });

  it('renders minor units as two decimals', () => {
    expect(fromMinorUnits(3500050n)).toBe('35000.50');
    expect(fromMinorUnits(0n)).toBe('0.00');
    expect(fromMinorUnits(-1n)).toBe('-0.01');
  });

  it('formats Rupiah from the string without floats', () => {
    expect(formatRupiah(3500000n)).toBe('Rp 35.000');
    expect(formatRupiah(3500050n)).toBe('Rp 35.000,50');
    expect(formatRupiah(999999999999999999n)).toBe('Rp 9.999.999.999.999.999,99');
  });
});
