// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import OutletSettingsPage from '../OutletSettingsPage.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { shiftApi } from '@/features/shifts/api/shiftApi';
import { diningApi } from '@/features/dining/api/diningApi';

const { routeState, replaceMock } = vi.hoisted(() => {
  const routeState: { path: string; query: Record<string, unknown> } = {
    path: '/settings/outlet',
    query: { tab: 'katalog' },
  };
  const replaceMock = vi.fn(async (to: { path?: string; query?: Record<string, unknown> }) => {
    if (to?.query) routeState.query = { ...to.query };
  });
  return { routeState, replaceMock };
});

vi.mock('vue-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-router')>();
  return {
    ...actual,
    useRoute: () => routeState,
    useRouter: () => ({ replace: replaceMock }),
  };
});

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getCatalogSetting: vi.fn(),
    updateCatalogSetting: vi.fn(),
  },
}));

vi.mock('@/features/shifts/api/shiftApi', () => ({
  shiftApi: {
    getReconciliationSettings: vi.fn(),
    updateReconciliationSettings: vi.fn(),
    getPaymentSettings: vi.fn(),
    updatePaymentSettings: vi.fn(),
  },
}));

vi.mock('@/features/dining/api/diningApi', () => ({
  diningApi: {
    settings: vi.fn(),
    updateSettings: vi.fn(),
  },
}));

const catalogSetting = {
  outlet_id: 1,
  target_food_cost_percent: '35.00',
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const reconciliationSetting = {
  outlet_id: 1,
  cash_out_approval_threshold: '500000.00',
  variance_note_threshold: '10000.00',
  blind_close_enabled: true,
  enforce_cash_out_balance_guard: true,
  version: 2,
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const paymentSetting = {
  outlet_id: 1,
  cash_rounding_mode: 'nearest_100' as const,
  enabled_payment_methods: ['cash', 'qris'],
  require_reference_for_edc: false,
  require_reference_for_transfer: true,
  max_split_payments: 3,
  gateway_enabled: false,
  gateway_provider: null,
  credential_profile_key: null,
  qris_mode: 'manual_static' as const,
  qris_expiry_seconds: 300,
  version: 4,
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const diningSetting = {
  outlet_id: 1,
  enforce_stock_soft_check: true,
  require_pin_for_reprint: false,
  allow_hold_without_table: true,
  version: 5,
};

const setRole = (role: 'admin' | 'manager') => {
  const authStore = useAuthStore();
  authStore.user = {
    id: '1',
    name: role === 'admin' ? 'Admin' : 'Manager',
    username: role,
    role,
    is_active: true,
    joined_at: null,
  };
};

const mountPage = () =>
  mount(OutletSettingsPage, {
    global: {
      stubs: {
        RouterLink: RouterLinkStub,
      },
    },
  });

describe('OutletSettingsPage.vue', () => {
  beforeEach(() => {
    Object.defineProperty(window, 'localStorage', {
      value: {
        getItem: vi.fn(() => null),
        setItem: vi.fn(),
        removeItem: vi.fn(),
      },
      configurable: true,
    });
    setActivePinia(createPinia());
    vi.clearAllMocks();
    routeState.path = '/settings/outlet';
    routeState.query = { tab: 'katalog' };

    vi.mocked(recipeApi.getCatalogSetting).mockResolvedValue({
      data: { data: catalogSetting },
    } as never);
    vi.mocked(recipeApi.updateCatalogSetting).mockResolvedValue({
      data: { data: catalogSetting },
    } as never);
    vi.mocked(shiftApi.getReconciliationSettings).mockResolvedValue({
      data: { data: reconciliationSetting },
    } as never);
    vi.mocked(shiftApi.updateReconciliationSettings).mockResolvedValue({
      data: { data: reconciliationSetting },
    } as never);
    vi.mocked(shiftApi.getPaymentSettings).mockResolvedValue({
      data: { data: paymentSetting },
    } as never);
    vi.mocked(shiftApi.updatePaymentSettings).mockResolvedValue({
      data: { data: paymentSetting },
    } as never);
    vi.mocked(diningApi.settings).mockResolvedValue({
      data: { data: diningSetting },
    } as never);
    vi.mocked(diningApi.updateSettings).mockResolvedValue({
      data: { data: diningSetting },
    } as never);

    const outletStore = useActiveOutletStore();
    outletStore.setOutlets([
      {
        id: 1,
        code: 'OUTLET-01',
        name: 'Outlet Utama',
        timezone: 'Asia/Jakarta',
        is_active: true,
        is_primary: true,
      },
      {
        id: 2,
        code: 'OUTLET-02',
        name: 'Outlet Jakarta',
        timezone: 'Asia/Jakarta',
        is_active: true,
        is_primary: false,
      },
    ]);
    outletStore.setActiveOutlet(1);
    setRole('admin');
  });

  it('canonicalizes a missing or invalid tab query to katalog', async () => {
    routeState.query = {};
    mountPage();
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith({
      path: '/settings/outlet',
      query: { tab: 'katalog' },
    });

    routeState.query = { tab: 'tidak-ada' };
    replaceMock.mockClear();
    mountPage();
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith({
      path: '/settings/outlet',
      query: { tab: 'katalog' },
    });
  });

  it('renders all four tab forms and syncs the selected tab to the URL', async () => {
    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('[data-testid="catalog-settings-form"]').exists()).toBe(true);

    replaceMock.mockClear();
    await wrapper.find('[data-tab="pembayaran"]').trigger('click');
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith(
      expect.objectContaining({ path: '/settings/outlet', query: { tab: 'pembayaran' } }),
    );
    expect(wrapper.find('[data-testid="payment-settings-form"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="catalog-settings-form"]').exists()).toBe(false);

    await wrapper.find('[data-tab="rekonsiliasi"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="reconciliation-settings-form"]').exists()).toBe(true);

    await wrapper.find('[data-tab="dining"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="dining-settings-form"]').exists()).toBe(true);
  });

  it('remounts the active form and refetches when the active outlet changes', async () => {
    mountPage();
    await flushPromises();

    expect(recipeApi.getCatalogSetting).toHaveBeenCalledTimes(1);

    const outletStore = useActiveOutletStore();
    outletStore.setActiveOutlet(2);
    await flushPromises();

    expect(recipeApi.getCatalogSetting).toHaveBeenCalledTimes(2);
  });

  it('gives admin editable forms and manager read-only forms', async () => {
    const adminWrapper = mountPage();
    await flushPromises();
    expect(adminWrapper.find<HTMLInputElement>('#food-cost-target').element.disabled).toBe(false);
    expect(adminWrapper.text()).toContain('Simpan target');
    adminWrapper.unmount();

    setRole('manager');
    const managerWrapper = mountPage();
    await flushPromises();
    expect(managerWrapper.find<HTMLInputElement>('#food-cost-target').element.disabled).toBe(true);
    expect(managerWrapper.text()).toContain('Hanya admin yang dapat mengubah target food cost.');
    expect(managerWrapper.text()).not.toContain('Simpan target');
  });

  it('forces read-only forms and shows a banner when the active outlet is inactive', async () => {
    const outletStore = useActiveOutletStore();
    outletStore.setOutlets([
      {
        id: 1,
        code: 'OUTLET-01',
        name: 'Outlet Utama',
        timezone: 'Asia/Jakarta',
        is_active: false,
        is_primary: true,
      },
    ]);
    outletStore.setActiveOutlet(1);

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('[data-testid="outlet-inactive-banner"]').exists()).toBe(true);
    expect(wrapper.find<HTMLInputElement>('#food-cost-target').element.disabled).toBe(true);
    expect(wrapper.text()).not.toContain('Simpan target');
  });

  it('shows a note with links for sales channels and outlet profile instead of embedding them', async () => {
    const wrapper = mountPage();
    await flushPromises();

    const notes = wrapper.find('[data-testid="outlet-settings-notes"]');
    expect(notes.text()).toContain('Sales Channels');
    expect(notes.text()).toContain('Outlet Management');

    const linkTargets = wrapper.findAllComponents(RouterLinkStub).map((link) => link.props('to'));
    expect(linkTargets).toContain('/catalog/sales-channels');
    expect(linkTargets).toContain('/outlets');
  });
});
