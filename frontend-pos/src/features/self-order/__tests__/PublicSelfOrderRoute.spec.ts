import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('public self order route', () => {
  it('registers /order/:token as a public route outside staff auth', () => {
    const route = router.getRoutes().find((item) => item.name === 'PublicSelfOrder');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/order/:token');
    expect(route?.meta.public).toBe(true);
    expect(route?.meta.requiresAuth).toBeUndefined();
  });
});
