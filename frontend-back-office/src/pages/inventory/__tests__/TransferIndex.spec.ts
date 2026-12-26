// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import TransferIndex from '../TransferIndex.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { stockTransferApi } from '@/features/inventory/transfers/api/stockTransferApi';

const { routerMock } = vi.hoisted(() => ({
  routerMock: { push: vi.fn() },
}));

vi.mock('vue-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-router')>();
  return {
    ...actual,
    useRoute: () => ({ path: '/inventory/transfers', query: {} }),
    useRouter: () => routerMock,
  };
});

vi.mock('@/features/inventory/transfers/api/stockTransferApi', () => ({
  stockTransferApi: {
    list: vi.fn(),
    show: vi.fn(),
    create: vi.fn(),
    dispatch: vi.fn(),
    receive: vi.fn(),
    cancel: vi.fn(),
  },
}));

beforeEach(() => {
  vi.clearAllMocks();
  Object.defineProperty(window, 'localStorage', {
    configurable: true,
    value: {
      getItem: vi.fn(() => null),
      setItem: vi.fn(),
      removeItem: vi.fn(),
      clear: vi.fn(),
    },
  });
});

describe('TransferIndex create form', () => {
  it('submits the selected material and numeric sent qty as a decimal string', async () => {
    vi.mocked(stockTransferApi.list).mockResolvedValue({
      data: { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } },
    } as never);
    vi.mocked(stockTransferApi.create).mockResolvedValue({
      data: { data: { id: 44 } },
    } as never);

    const pinia = createPinia();
    setActivePinia(pinia);
    useAuthStore().user = {
      id: 'user-1',
      name: 'Admin Sela',
      username: 'admin',
      role: 'admin',
      is_active: true,
    };
    const outletStore = useActiveOutletStore();
    outletStore.setOutlets([
      {
        id: 1,
        code: 'OUTLET-01',
        name: 'Outlet Utama',
        timezone: 'Asia/Makassar',
        is_active: true,
        is_primary: true,
      },
      {
        id: 2,
        code: 'OUTLET-02',
        name: 'Outlet Dua',
        timezone: 'Asia/Jakarta',
        is_active: true,
        is_primary: false,
      },
    ]);
    outletStore.setActiveOutlet(1);

    const wrapper = mount(TransferIndex, {
      global: {
        plugins: [pinia],
        stubs: {
          MaterialCombobox: {
            props: ['modelValue', 'comboLabel', 'excludedIds'],
            emits: ['update:modelValue'],
            template:
              '<button type="button" :aria-label="comboLabel" @click="$emit(\'update:modelValue\', 7)">pilih</button>',
          },
        },
      },
    });
    await flushPromises();

    await wrapper.find('[data-testid="open-transfer-create"]').trigger('click');
    await wrapper.find('select[aria-label="Outlet tujuan"]').setValue(2);
    await wrapper.find('button[aria-label="Pilih bahan baris 1"]').trigger('click');
    await wrapper.find('input[aria-label="Jumlah kirim baris 1"]').setValue('4');
    const saveButton = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Simpan Draft Transfer'));
    expect(saveButton).toBeDefined();
    await saveButton!.trigger('click');
    await flushPromises();

    expect(stockTransferApi.create).toHaveBeenCalledWith({
      destination_outlet_id: 2,
      notes: null,
      items: [{ raw_material_id: 7, sent_qty: '4' }],
    });
    expect(routerMock.push).toHaveBeenCalledWith({
      name: 'InventoryTransferDetail',
      params: { id: 44 },
    });
  });
});
