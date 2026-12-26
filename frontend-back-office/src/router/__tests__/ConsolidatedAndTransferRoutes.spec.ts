// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('Consolidated reports and stock transfer routes', () => {
  it('registers /reports/consolidated for admin, manager, and inventory', () => {
    const route = router.getRoutes().find((candidate) => candidate.name === 'ConsolidatedReports');

    expect(route?.path).toBe('/reports/consolidated');
    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager', 'inventory']);
  });

  it('registers transfer list and detail routes for inventory-capable roles', () => {
    const list = router.getRoutes().find((candidate) => candidate.name === 'InventoryTransfers');
    const detail = router.getRoutes().find(
      (candidate) => candidate.name === 'InventoryTransferDetail',
    );

    expect(list?.path).toBe('/inventory/transfers');
    expect(detail?.path).toBe('/inventory/transfers/:id');
    expect(list?.meta.allowedRoles).toEqual(['admin', 'manager', 'inventory']);
    expect(detail?.meta.allowedRoles).toEqual(['admin', 'manager', 'inventory']);
  });
});
