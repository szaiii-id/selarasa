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

const mountSidebar = async (count: number) => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div />' } }],
  });
  await router.push('/dashboard');
  await router.isReady();

  const wrapper = mount(BackofficeSidebar, {
    props: {
      pendingApprovalCount: 0,
      canReviewCostApprovals: true,
      openOfflineReviewCount: count,
    },
    global: { plugins: [router] },
  });
  await flushPromises();

  return wrapper;
};

describe('Offline sync sidebar section', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockRole.value = 'admin';
  });

  it('shows Operasional group and badge to admin/manager', async () => {
    const wrapper = await mountSidebar(7);
    expect(wrapper.text()).toContain('Operasional');
    const link = wrapper.findAll('a').find((anchor) => anchor.text().includes('Antrean Review Sync'));
    expect(link?.attributes('href')).toBe('/operations/offline-sync');
    expect(wrapper.get('[data-testid="sidebar-nav-badge"]').text()).toBe('7');
  });

  it('hides the section for inventory', async () => {
    mockRole.value = 'inventory';
    const wrapper = await mountSidebar(3);
    expect(wrapper.text()).not.toContain('Antrean Review Sync');
    expect(wrapper.find('[data-testid="sidebar-nav-badge"]').exists()).toBe(false);
  });
});
