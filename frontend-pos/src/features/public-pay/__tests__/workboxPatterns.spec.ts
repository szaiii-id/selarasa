import { describe, expect, it } from 'vitest';
import {
  navigateFallbackAllowlist,
  navigateFallbackDenylist,
} from '../constants/workboxPatterns';

const matchesAny = (patterns: RegExp[], value: string): boolean =>
  patterns.some((pattern) => pattern.test(value));

describe('public pay Workbox fallback patterns', () => {
  it('denies /pay and every nested path without blocking /payments', () => {
    expect(matchesAny(navigateFallbackDenylist, '/pay')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/pay/abc')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/pay/abc/nested')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/payments')).toBe(false);
    expect(matchesAny(navigateFallbackDenylist, '/api/v1/public/pay/token')).toBe(true);
  });

  it('excludes public pay paths from the dev fallback allowlist only', () => {
    expect(matchesAny(navigateFallbackAllowlist, '/pay')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/pay/abc')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/payments')).toBe(true);
    expect(matchesAny(navigateFallbackAllowlist, '/home')).toBe(true);
  });
});
