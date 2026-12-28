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

  it('denies /order and every nested path without blocking /orders', () => {
    expect(matchesAny(navigateFallbackDenylist, '/order')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/order/token')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/orders')).toBe(false);
    expect(matchesAny(navigateFallbackDenylist, '/api/v1/public/self-order/token/menu')).toBe(true);
    expect(matchesAny(navigateFallbackAllowlist, '/order/token')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/orders')).toBe(true);
  });

  it('excludes public pay paths from the dev fallback allowlist only', () => {
    expect(matchesAny(navigateFallbackAllowlist, '/pay')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/pay/abc')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/payments')).toBe(true);
    expect(matchesAny(navigateFallbackAllowlist, '/home')).toBe(true);
  });

  it('denies every /storage path without blocking similarly named routes', () => {
    expect(matchesAny(navigateFallbackDenylist, '/storage')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/storage/products/a.jpg')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/storage/other/file.pdf')).toBe(true);
    expect(matchesAny(navigateFallbackDenylist, '/storage-location')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/storage')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/storage/products/a.jpg')).toBe(false);
    expect(matchesAny(navigateFallbackAllowlist, '/storage-location')).toBe(true);
  });
});
