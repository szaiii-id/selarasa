// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import BackofficeSidebar from '../BackofficeSidebar.vue';

const mockRole = vi.hoisted(() => ({ value: 'admin' }));

vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: () => ({ user: { role: mockRole.value } }),
}));

vi.mock('@/shared/composables/useLowStockAlert', () => ({
  useLowStockAlert: () => ({ count: 0 }),
}));

const makeRouter = async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div />' } }],
  });
  await router.push('/dashboard');
  await router.isReady();
  return router;
};

const mountSidebar = async () => {
  const router = await makeRouter();
  const wrapper = mount(BackofficeSidebar, {
    props: { pendingApprovalCount: 0, canReviewCostApprovals: true },
    global: { plugins: [router] },
  });
  await flushPromises();
  return wrapper;
};

describe('BackofficeSidebar.vue — Pengaturan Outlet menu', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockRole.value = 'admin';
  });

  it('shows the outlet settings link for admin with the right href', async () => {
    const wrapper = await mountSidebar();
    const link = wrapper.findAll('a').find((anchor) => anchor.text().includes('Pengaturan Outlet'));

    expect(link).toBeDefined();
    expect(link!.attributes('href')).toBe('/settings/outlet');
  });

  it('shows the outlet settings link for manager too', async () => {
    mockRole.value = 'manager';
    const wrapper = await mountSidebar();
    expect(wrapper.text()).toContain('Pengaturan Outlet');
  });

  it('hides the outlet settings link for inventory', async () => {
    mockRole.value = 'inventory';
    const wrapper = await mountSidebar();
    expect(wrapper.text()).not.toContain('Pengaturan Outlet');
  });

  it('shows Laporan Inventory to inventory but not the financial Laporan link', async () => {
    mockRole.value = 'inventory';
    const wrapper = await mountSidebar();
    const hrefs = wrapper.findAll('a').map((anchor) => anchor.attributes('href'));

    expect(hrefs).toContain('/reports/inventory');
    expect(hrefs).not.toContain('/reports');
    expect(wrapper.text()).toContain('Laporan Inventory');
  });

  it('shows both Laporan and Laporan Inventory to admin and manager', async () => {
    for (const role of ['admin', 'manager'] as const) {
      mockRole.value = role;
      const wrapper = await mountSidebar();
      const hrefs = wrapper.findAll('a').map((anchor) => anchor.attributes('href'));

      expect(hrefs).toContain('/reports');
      expect(hrefs).toContain('/reports/inventory');
    }
  });
});
