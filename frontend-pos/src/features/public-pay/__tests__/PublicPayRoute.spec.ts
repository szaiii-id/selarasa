import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('public payment link route', () => {
  it('registers /pay/:token as a public route outside staff auth', () => {
    const route = router.getRoutes().find((item) => item.name === 'PublicPayLink');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/pay/:token');
    expect(route?.meta.public).toBe(true);
    expect(route?.meta.requiresAuth).toBeUndefined();
  });
});
