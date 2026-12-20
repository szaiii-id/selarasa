import { describe, it, expect } from 'vitest';
import { normalizeMoneyInput } from '../money';

describe('normalizeMoneyInput', () => {
  it('pads whole amounts to two decimals', () => {
    expect(normalizeMoneyInput('28000')).toBe('28000.00');
    expect(normalizeMoneyInput('0')).toBe('0.00');
  });

  it('keeps up to two decimals and pads the rest', () => {
    expect(normalizeMoneyInput('28000.5')).toBe('28000.50');
    expect(normalizeMoneyInput('28000.50')).toBe('28000.50');
  });

  it('understands id-ID thousands and comma decimals', () => {
    expect(normalizeMoneyInput('28.000')).toBe('28000.00');
    expect(normalizeMoneyInput('10.999')).toBe('10999.00');
    expect(normalizeMoneyInput('1.234.567')).toBe('1234567.00');
    expect(normalizeMoneyInput('28.000,5')).toBe('28000.50');
    expect(normalizeMoneyInput('28000,25')).toBe('28000.25');
  });

  it('ignores surrounding space and an "Rp" prefix', () => {
    expect(normalizeMoneyInput('  Rp 28.000 ')).toBe('28000.00');
  });

  it('rejects values that would need truncation or are malformed', () => {
    expect(normalizeMoneyInput('')).toBeNull();
    expect(normalizeMoneyInput('abc')).toBeNull();
    expect(normalizeMoneyInput('-5')).toBeNull();
    expect(normalizeMoneyInput('28000.999')).toBeNull();
    expect(normalizeMoneyInput('1,50,00')).toBeNull();
    expect(normalizeMoneyInput('12345678901234567.00')).toBeNull();
  });
});
