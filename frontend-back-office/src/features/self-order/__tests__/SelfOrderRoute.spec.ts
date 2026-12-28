import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('back office self order route', () => {
  it('registers /self-order for admin and manager only', () => {
    const route = router.getRoutes().find((item) => item.name === 'SelfOrder');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/self-order');
    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager']);
  });
});
