import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('payment links finance route', () => {
  it('registers /finance/payment-links for admin and manager only', () => {
    const route = router.getRoutes().find((item) => item.name === 'PaymentLinks');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/finance/payment-links');
    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager']);
  });
});
