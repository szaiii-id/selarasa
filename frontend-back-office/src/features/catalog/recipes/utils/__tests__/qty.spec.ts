import { describe, it, expect } from 'vitest';
import { formatQtyDisplay, formatQtyInput, normalizeQtyInput } from '../qty';

describe('recipe qty utils', () => {
  describe('normalizeQtyInput', () => {
    it('accepts a comma decimal and returns the dot form', () => {
      expect(normalizeQtyInput('1,5')).toBe('1.5');
      expect(normalizeQtyInput(' 2 ')).toBe('2');
      expect(normalizeQtyInput('0,25')).toBe('0.25');
    });

    it('strips trailing zeroes and leading zeroes', () => {
      expect(normalizeQtyInput('1.5000')).toBe('1.5');
      expect(normalizeQtyInput('1.0000')).toBe('1');
      expect(normalizeQtyInput('007.5000')).toBe('7.5');
    });

    it('rejects empty, zero and malformed values', () => {
      expect(normalizeQtyInput('')).toBeNull();
      expect(normalizeQtyInput('0')).toBeNull();
      expect(normalizeQtyInput('0.0000')).toBeNull();
      expect(normalizeQtyInput('abc')).toBeNull();
      expect(normalizeQtyInput('-1')).toBeNull();
      expect(normalizeQtyInput('1e3')).toBeNull();
    });

    it('rejects more than four decimals and more than fourteen whole digits', () => {
      expect(normalizeQtyInput('1.23456')).toBeNull();
      expect(normalizeQtyInput('123456789012345')).toBeNull();
      expect(normalizeQtyInput('12345678901234.1234')).toBe('12345678901234.1234');
    });
  });

  describe('formatQtyInput', () => {
    it('renders the id-ID form without trailing zeroes', () => {
      expect(formatQtyInput('1.5000')).toBe('1,5');
      expect(formatQtyInput('2.0500')).toBe('2,05');
      expect(formatQtyInput('2')).toBe('2');
    });

    it('passes unknown values through', () => {
      expect(formatQtyInput('')).toBe('');
      expect(formatQtyInput(null)).toBe('');
      expect(formatQtyInput('abc')).toBe('abc');
    });
  });

  describe('formatQtyDisplay', () => {
    it('formats with id-ID separators', () => {
      expect(formatQtyDisplay('1176.4706')).toBe('1.176,4706');
      expect(formatQtyDisplay('2.5')).toBe('2,5');
    });

    it('falls back to an en dash', () => {
      expect(formatQtyDisplay(null)).toBe('–');
      expect(formatQtyDisplay('')).toBe('–');
      expect(formatQtyDisplay('abc')).toBe('–');
    });
  });
});
