// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('OutletSettings route', () => {
  it('registers the unified outlet settings route for admin and manager only', () => {
    const route = router.getRoutes().find((candidate) => candidate.name === 'OutletSettings');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/settings/outlet');
    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager']);
  });
});
