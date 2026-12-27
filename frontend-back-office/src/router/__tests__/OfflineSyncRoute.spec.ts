// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import router from '@/router';

describe('Offline sync review route', () => {
  it('registers /operations/offline-sync for admin and manager only', () => {
    const route = router.getRoutes().find((item) => item.name === 'OfflineSyncReview');

    expect(route).toBeDefined();
    expect(route?.path).toBe('/operations/offline-sync');
    expect(route?.meta.allowedRoles).toEqual(['admin', 'manager']);
  });
});
