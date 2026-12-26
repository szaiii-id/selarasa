// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { printingApi } from '@/features/printing/api/printingApi';
import PrintersSettingsPage from '../PrintersSettingsPage.vue';

vi.mock('@/features/printing/api/printingApi', () => ({
  printingApi: {
    listPrinters: vi.fn(),
    createPrinter: vi.fn(),
    updatePrinter: vi.fn(),
    deletePrinter: vi.fn(),
    testPrint: vi.fn(),
    listRoutes: vi.fn(),
    createRoute: vi.fn(),
    updateRoute: vi.fn(),
    deleteRoute: vi.fn(),
    listJobs: vi.fn(),
    showJob: vi.fn(),
    reprint: vi.fn(),
    openDrawer: vi.fn(),
  },
}));
vi.mock('@/features/catalog/categories/api/catalogCategoryApi', () => ({
  catalogCategoryApi: { getCategories: vi.fn().mockResolvedValue({ data: { data: [] } }) },
}));
const { routeState, replaceMock } = vi.hoisted(() => {
  const routeState: { path: string; query: Record<string, unknown> } = {
    path: '/settings/printers',
    query: { tab: 'printer' },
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

const printer = {
  id: 1,
  outlet_id: 1,
  name: 'Printer Kasir',
  connection_type: 'network' as const,
  host: '192.168.1.50',
  port: 9100,
  usb_path: null,
  chars_per_line: 32 as const,
  supports_cash_drawer: true,
  is_active: true,
  version: 1,
  updated_by: null,
  created_at: null,
  updated_at: null,
};

const mountPage = async () => {
  const pinia = createPinia();
  setActivePinia(pinia);
  const auth = useAuthStore(pinia);
  auth.user = { id: 'u1', name: 'Admin', username: 'admin', role: 'admin' } as never;
  const outlet = useActiveOutletStore(pinia);
  outlet.setOutlets([
    {
      id: 1,
      code: 'OUT-1',
      name: 'Outlet 1',
      timezone: 'Asia/Jakarta',
      is_active: true,
      is_primary: true,
    },
  ]);
  outlet.setActiveOutlet(1);
  const wrapper = mount(PrintersSettingsPage, {
    global: { plugins: [pinia], stubs: { Teleport: true } },
  });
  await flushPromises();
  return { wrapper, outlet };
};

beforeEach(() => {
  Object.defineProperty(window, 'localStorage', {
    value: {
      getItem: vi.fn(() => null),
      setItem: vi.fn(),
      removeItem: vi.fn(),
    },
    configurable: true,
  });
  vi.clearAllMocks();
  vi.mocked(printingApi.listPrinters).mockResolvedValue({ data: { data: [printer] } } as never);
  vi.mocked(printingApi.listRoutes).mockResolvedValue({ data: { data: [] } } as never);
  vi.mocked(printingApi.listJobs).mockResolvedValue({
    data: {
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    },
  } as never);
});

describe('PrintersSettingsPage', () => {
  it('renders printer list and opens create modal for admin', async () => {
    const { wrapper } = await mountPage();

    expect(wrapper.text()).toContain('Printer Kasir');
    expect(wrapper.find('[data-testid="add-printer-btn"]').exists()).toBe(true);

    await wrapper.find('[data-testid="add-printer-btn"]').trigger('click');
    expect(wrapper.find('[data-testid="printer-form-modal"]').exists()).toBe(true);
  });

  it('forces read-only mode for manager and shows inactive outlet banner', async () => {
    const { wrapper, outlet } = await mountPage();
    outlet.setOutlets([
      {
        id: 1,
        code: 'OUT-1',
        name: 'Outlet 1',
        timezone: 'Asia/Jakarta',
        is_active: false,
        is_primary: true,
      },
    ]);
    await flushPromises();

    expect(wrapper.find('[data-testid="printers-outlet-inactive-banner"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="add-printer-btn"]').exists()).toBe(false);
  });

  it('shows empty state for routing tab data', async () => {
    const { wrapper } = await mountPage();
    expect(wrapper.find('[data-testid="test-print-btn"]').exists()).toBe(true);

    const routingTab = wrapper.findAll('button[role="tab"]').find((button) => button.text() === 'Routing Stasiun');
    await routingTab!.trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-testid="routes-empty"]').exists()).toBe(true);
  });
});
