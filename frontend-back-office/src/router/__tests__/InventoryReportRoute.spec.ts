// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('InventoryReports route', () => {
  it('registers /reports/inventory for admin, manager, and inventory', () => {
    const route = router.getRoutes().find((candidate) => candidate.name === 'InventoryReports');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/reports/inventory');
    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager', 'inventory']);
  });

  it('keeps the financial /reports route limited to admin and manager', () => {
    const route = router.getRoutes().find((candidate) => candidate.name === 'Reports');

    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager']);
  });
});
