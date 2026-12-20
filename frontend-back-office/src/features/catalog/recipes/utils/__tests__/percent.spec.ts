import { describe, it, expect } from 'vitest';
import {
  formatPercentDisplay,
  formatPercentInput,
  normalizePercentInput,
} from '../percent';

describe('normalizePercentInput', () => {
  it('keeps a dot decimal and pads it to two decimals', () => {
    expect(normalizePercentInput('35')).toBe('35.00');
    expect(normalizePercentInput('35.5')).toBe('35.50');
    expect(normalizePercentInput('0.01')).toBe('0.01');
    expect(normalizePercentInput('100')).toBe('100.00');
  });

  it('accepts the id-ID comma decimal and a percent suffix', () => {
    expect(normalizePercentInput('32,5')).toBe('32.50');
    expect(normalizePercentInput(' 20 % ')).toBe('20.00');
  });

  it('normalises leading zeroes', () => {
    expect(normalizePercentInput('007')).toBe('7.00');
  });

  it('rejects empty, malformed and out-of-range values', () => {
    expect(normalizePercentInput('')).toBeNull();
    expect(normalizePercentInput('   ')).toBeNull();
    expect(normalizePercentInput('abc')).toBeNull();
    expect(normalizePercentInput('1.234')).toBeNull();
    expect(normalizePercentInput('0')).toBeNull();
    expect(normalizePercentInput('0.001')).toBeNull();
    expect(normalizePercentInput('100.01')).toBeNull();
    expect(normalizePercentInput('1000')).toBeNull();
  });
});

describe('formatPercentInput', () => {
  it('renders a comma decimal without trailing zeroes', () => {
    expect(formatPercentInput('35.00')).toBe('35');
    expect(formatPercentInput('32.50')).toBe('32,5');
    expect(formatPercentInput('18.75')).toBe('18,75');
  });

  it('passes unparseable values through untouched', () => {
    expect(formatPercentInput(null)).toBe('');
    expect(formatPercentInput('abc')).toBe('abc');
  });
});

describe('formatPercentDisplay', () => {
  it('renders the id-ID percentage with two decimals', () => {
    expect(formatPercentDisplay('18.75')).toBe('18,75%');
    expect(formatPercentDisplay('35')).toBe('35,00%');
  });

  it('renders an en dash when the value cannot be evaluated', () => {
    expect(formatPercentDisplay(null)).toBe('–');
    expect(formatPercentDisplay(undefined)).toBe('–');
    expect(formatPercentDisplay('')).toBe('–');
    expect(formatPercentDisplay('abc')).toBe('–');
  });
});
