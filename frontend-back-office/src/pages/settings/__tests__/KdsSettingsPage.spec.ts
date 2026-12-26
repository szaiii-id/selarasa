// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { kdsApi } from '@/features/kds/api/kdsApi';
import { printingApi } from '@/features/printing/api/printingApi';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import KdsSettingsPage from '../KdsSettingsPage.vue';

vi.mock('@/features/kds/api/kdsApi', () => ({
  kdsApi: {
    listStations: vi.fn(),
    createStation: vi.fn(),
    updateStation: vi.fn(),
    deleteStation: vi.fn(),
    listRoutes: vi.fn(),
    replaceRoutes: vi.fn(),
  },
}));

vi.mock('@/features/printing/api/printingApi', () => ({
  printingApi: {
    listPrinters: vi.fn(),
  },
}));

vi.mock('@/features/catalog/categories/api/catalogCategoryApi', () => ({
  catalogCategoryApi: {
    getCategories: vi.fn(),
  },
}));

vi.mock('@/features/catalog/products/api/catalogProductApi', () => ({
  catalogProductApi: {
    getProducts: vi.fn(),
  },
}));

const kitchenStation = {
  id: 1,
  outlet_id: 1,
  code: 'kitchen',
  name: 'Dapur Utama',
  role: 'kitchen' as const,
  linked_printer_id: 11,
  linked_printer: {
    id: 11,
    name: 'Printer Dapur',
    connection_type: 'network' as const,
    supports_cash_drawer: true,
    is_active: true,
  },
  warning_minutes: 10,
  overdue_minutes: 15,
  recall_window_minutes: 120,
  sound_enabled: true,
  is_default_for_role: true,
  is_active: true,
  active_tickets_count: 2,
  version: 3,
  created_at: null,
  updated_at: null,
};

const barStation = {
  ...kitchenStation,
  id: 2,
  code: 'bar',
  name: 'Bar',
  role: 'bar' as const,
  linked_printer_id: null,
  linked_printer: null,
  warning_minutes: 3,
  overdue_minutes: 5,
  is_default_for_role: false,
  active_tickets_count: 0,
  version: 1,
};

const printer = {
  id: 11,
  outlet_id: 1,
  name: 'Printer Dapur',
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

const setRole = (role: 'admin' | 'manager') => {
  const authStore = useAuthStore();
  authStore.user = {
    id: 'u1',
    name: role === 'admin' ? 'Admin' : 'Manager',
    username: role,
    role,
    is_active: true,
    joined_at: null,
  };
};

const mountPage = async () => {
  const wrapper = mount(KdsSettingsPage, {
    global: { stubs: { Teleport: true } },
  });
  await flushPromises();
  await flushPromises();
  return wrapper;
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
  setActivePinia(createPinia());
  vi.clearAllMocks();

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
  ]);
  outletStore.setActiveOutlet(1);
  setRole('admin');

  vi.mocked(kdsApi.listStations).mockResolvedValue({
    data: { data: [kitchenStation, barStation] },
  } as never);
  vi.mocked(kdsApi.listRoutes).mockResolvedValue({
    data: { data: [] },
  } as never);
  vi.mocked(printingApi.listPrinters).mockResolvedValue({ data: { data: [printer] } } as never);
  vi.mocked(catalogCategoryApi.getCategories).mockResolvedValue({
    data: { data: [{ id: 7, name: 'Minuman' }] },
  } as never);
  vi.mocked(catalogProductApi.getProducts).mockResolvedValue({
    data: { data: [{ id: 9, name: 'Latte', sku: 'LAT-01' }] },
  } as never);
});

describe('KdsSettingsPage', () => {
  it('renders stations and creates a bar station with role SLA defaults', async () => {
    const wrapper = await mountPage();

    expect(wrapper.text()).toContain('Dapur Utama');
    expect(wrapper.text()).toContain('Bar');
    expect(wrapper.text()).toContain('Printer Dapur');

    await wrapper.find('[data-testid="add-kds-station-btn"]').trigger('click');
    const modal = wrapper.find('[data-testid="kds-station-form-modal"]');
    expect(modal.exists()).toBe(true);

    const codeInput = wrapper.find('[data-testid="kds-station-code-input"]');
    await codeInput.setValue('bar-2');
    await wrapper.find('[data-testid="kds-station-name-input"]').setValue('Bar Dua');
    await wrapper.find('[data-testid="kds-station-role-select"]').setValue('bar');

    expect(
      (wrapper.find('[data-testid="kds-station-warning-input"]').element as HTMLInputElement).value,
    ).toBe('3');
    expect(
      (wrapper.find('[data-testid="kds-station-overdue-input"]').element as HTMLInputElement).value,
    ).toBe('5');

    vi.mocked(kdsApi.createStation).mockResolvedValue({
      data: { message: 'created', data: { ...barStation, id: 3 } },
    } as never);

    await wrapper.find('[data-testid="kds-station-form-modal"]').trigger('submit');
    await flushPromises();

    expect(kdsApi.createStation).toHaveBeenCalledWith(
      expect.objectContaining({
        code: 'bar-2',
        name: 'Bar Dua',
        role: 'bar',
        warning_minutes: 3,
        overdue_minutes: 5,
      }),
    );
    expect(wrapper.find('[data-testid="kds-settings-notice"]').exists()).toBe(true);
  });

  it('disables linked printer for checker stations and updates stations with expected_version', async () => {
    const wrapper = await mountPage();

    await wrapper.find('[data-testid="edit-kds-station-btn"]').trigger('click');
    const roleSelect = wrapper.find('[data-testid="kds-station-role-select"]');
    expect(
      (wrapper.find('[data-testid="kds-station-printer-select"]').element as HTMLSelectElement)
        .disabled,
    ).toBe(false);

    await roleSelect.setValue('checker');
    expect(
      (wrapper.find('[data-testid="kds-station-printer-select"]').element as HTMLSelectElement)
        .disabled,
    ).toBe(true);

    await roleSelect.setValue('kitchen');
    await wrapper.find('[data-testid="kds-station-printer-select"]').setValue('11');
    vi.mocked(kdsApi.updateStation).mockResolvedValue({
      data: { message: 'updated', data: { ...kitchenStation, version: 4 } },
    } as never);

    await wrapper.find('[data-testid="kds-station-form-modal"]').trigger('submit');
    await flushPromises();

    expect(kdsApi.updateStation).toHaveBeenCalledWith(
      1,
      expect.objectContaining({
        expected_version: 3,
        role: 'kitchen',
        linked_printer_id: 11,
      }),
    );
  });

  it('asks to detach routes when station deletion returns kds_station_in_use', async () => {
    vi.mocked(kdsApi.deleteStation)
      .mockRejectedValueOnce({
        response: { status: 409, data: { code: 'kds_station_in_use' } },
      })
      .mockResolvedValueOnce({
        data: { message: 'deactivated', data: { ...kitchenStation, is_active: false } },
      } as never);

    const wrapper = await mountPage();

    await wrapper.find('[data-testid="delete-kds-station-btn"]').trigger('click');
    const confirms = wrapper.findAllComponents(ConfirmModal);
    const firstConfirm = confirms[0]!;
    expect(firstConfirm.props('isOpen')).toBe(true);

    const confirmButton = firstConfirm
      .findAll('button')
      .find((button) => button.text().includes('Nonaktifkan'));
    await confirmButton!.trigger('click');
    await flushPromises();

    expect(kdsApi.deleteStation).toHaveBeenNthCalledWith(1, 1, { expected_version: 3 });

    const updatedConfirms = wrapper.findAllComponents(ConfirmModal);
    const detachConfirm = updatedConfirms.find((component) => component.props('isOpen'));
    expect(detachConfirm).toBeTruthy();
    const detachButton = detachConfirm!
      .findAll('button')
      .find((button) => button.text().includes('Nonaktifkan & Lepaskan'));
    await detachButton!.trigger('click');
    await flushPromises();

    expect(kdsApi.deleteStation).toHaveBeenNthCalledWith(2, 1, {
      expected_version: 3,
      detach_routes: true,
    });
  });

  it('saves replacement routing overrides from the editor', async () => {
    vi.mocked(kdsApi.replaceRoutes).mockResolvedValue({
      data: { message: 'saved', data: [] },
    } as never);
    const wrapper = await mountPage();

    expect(wrapper.find('[data-testid="kds-routes-empty"]').exists()).toBe(true);
    await wrapper.find('[data-testid="kds-add-route-btn"]').trigger('click');

    const row = wrapper.find('[data-testid="kds-route-row"]');
    await row.find('[data-testid="kds-route-target-select"]').setValue('7');
    await row.find('[data-testid="kds-route-station-select"]').setValue('2');
    await wrapper.find('[data-testid="kds-save-routes-btn"]').trigger('click');
    await flushPromises();

    expect(kdsApi.replaceRoutes).toHaveBeenCalledWith([
      { scope_type: 'category', category_id: 7, station_id: 2 },
    ]);
  });

  it('is read-only for inactive outlets and still allows manager station management when active', async () => {
    setRole('manager');
    const wrapper = await mountPage();
    expect(wrapper.find('[data-testid="add-kds-station-btn"]').exists()).toBe(true);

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
    await flushPromises();

    expect(wrapper.find('[data-testid="kds-outlet-inactive-banner"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="add-kds-station-btn"]').exists()).toBe(false);
    expect(wrapper.findAll('[data-testid="edit-kds-station-btn"]')).toHaveLength(0);
  });
});
