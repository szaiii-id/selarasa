import { describe, it, expect } from 'vitest';
import {
  apiPercentChange,
  formatApiCurrency,
  formatApiNumber,
  formatApiPercent,
  formatCurrencyID,
  formatNumberID,
  formatPercentID,
  formatSignedApiPercent,
  formatSignedPercentID,
  parseLocaleNumber,
  percentChange,
  toApiDecimal,
} from '../inventoryNumber';

describe('inventoryNumber', () => {
  describe('parseLocaleNumber', () => {
    it('parses plain integers and decimals', () => {
      expect(parseLocaleNumber('12')).toBe(12);
      expect(parseLocaleNumber('12.5')).toBe(12.5);
      expect(parseLocaleNumber('-3.25')).toBe(-3.25);
    });

    it('treats a dot as decimal for quantities', () => {
      expect(parseLocaleNumber('1.500', 'quantity')).toBe(1.5);
    });

    it('treats a dot as grouping for money', () => {
      expect(parseLocaleNumber('1.500', 'money')).toBe(1500);
      expect(parseLocaleNumber('1.234.567', 'money')).toBe(1234567);
    });

    it('treats comma as the decimal separator', () => {
      expect(parseLocaleNumber('12,75', 'money')).toBe(12.75);
      expect(parseLocaleNumber('1.234,5', 'money')).toBe(1234.5);
    });

    it('uses the last separator when both are present', () => {
      expect(parseLocaleNumber('1.234,56', 'quantity')).toBe(1234.56);
      expect(parseLocaleNumber('1,234.56', 'quantity')).toBe(1234.56);
    });

    it('returns null for empty or invalid input', () => {
      expect(parseLocaleNumber('')).toBeNull();
      expect(parseLocaleNumber('-')).toBeNull();
      expect(parseLocaleNumber('abc')).toBeNull();
    });

    it('passes finite numbers through', () => {
      expect(parseLocaleNumber(12.5)).toBe(12.5);
      expect(parseLocaleNumber(Number.NaN)).toBeNull();
    });
  });

  describe('toApiDecimal', () => {
    it('normalizes Indonesian input to a dot decimal string', () => {
      expect(toApiDecimal('1.234,5', 2, 'money')).toBe('1234.50');
      expect(toApiDecimal('12,3456', 4)).toBe('12.3456');
    });

    it('pads to the requested scale', () => {
      expect(toApiDecimal('12', 4)).toBe('12.0000');
      expect(toApiDecimal('12.5', 2, 'money')).toBe('12.50');
    });

    it('falls back to zero for invalid input', () => {
      expect(toApiDecimal('abc', 2, 'money')).toBe('0.00');
      expect(toApiDecimal(null, 4)).toBe('0.0000');
    });
  });

  describe('display formatters', () => {
    it('formats API decimal strings without regrouping the decimals', () => {
      expect(formatApiCurrency('10000.0000', 2)).toBe('Rp 10.000');
      expect(formatApiCurrency('16666.6667', 2)).toBe('Rp 16.666,67');
      expect(formatApiNumber('24.0000')).toBe('24');
      expect(formatApiPercent('12.34')).toBe('12,34%');
      expect(formatSignedApiPercent('-4.1')).toBe('-4,1%');
      expect(formatApiCurrency(null)).toBe('—');
    });

    it('formats numbers with Indonesian grouping', () => {
      expect(formatNumberID(12000)).toBe('12.000');
      expect(formatNumberID('0.5', 4)).toBe('0,5');
    });

    it('formats rupiah', () => {
      expect(formatCurrencyID(1234567)).toBe('Rp 1.234.567');
      expect(formatCurrencyID('1234.5', 2)).toBe('Rp 1.234,5');
      expect(formatCurrencyID(null)).toBe('—');
    });

    it('formats percentages with sign', () => {
      expect(formatPercentID(12.345)).toBe('12,35%');
      expect(formatSignedPercentID(12.345)).toBe('+12,35%');
      expect(formatSignedPercentID(-4.1)).toBe('-4,1%');
    });
  });

  describe('percentChange', () => {
    it('computes the relative change', () => {
      expect(percentChange('100', '125')).toBeCloseTo(25);
      expect(percentChange('100', '80')).toBeCloseTo(-20);
    });

    it('returns null when the base is zero', () => {
      expect(percentChange('0', '125')).toBeNull();
    });

    it('computes the change from API decimal strings', () => {
      expect(apiPercentChange('10000.0000', '12500.0000')).toBeCloseTo(25);
      expect(apiPercentChange('0.0000', '12500.0000')).toBeNull();
    });
  });
});
