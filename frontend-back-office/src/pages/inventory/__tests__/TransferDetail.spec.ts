// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import TransferDetail from '../TransferDetail.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { stockTransferApi } from '@/features/inventory/transfers/api/stockTransferApi';
import type { StockTransfer } from '@/features/inventory/transfers/types/transfer';

const { routeState, routerMock } = vi.hoisted(() => ({
  routeState: { params: { id: '11' } },
  routerMock: { push: vi.fn() },
}));

vi.mock('vue-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-router')>();
  return {
    ...actual,
    useRoute: () => routeState,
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

const outlets = [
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
];

const baseTransfer = {
  id: 11,
  transfer_number: 'TRF-OUTLET-01-20261226-0001',
  source_outlet_id: 1,
  destination_outlet_id: 2,
  source_outlet: { id: 1, code: 'OUTLET-01', name: 'Outlet Utama', timezone: 'Asia/Makassar' },
  destination_outlet: { id: 2, code: 'OUTLET-02', name: 'Outlet Dua', timezone: 'Asia/Jakarta' },
  status: 'draft',
  discrepancy_resolution: null,
  notes: 'Kiriman pagi',
  discrepancy_notes: null,
  cancel_reason: null,
  created_by: 'user-1',
  dispatched_by: null,
  dispatched_at: null,
  received_by: null,
  received_at: null,
  cancelled_by: null,
  cancelled_at: null,
  version: 1,
  in_transit_age_hours: null,
  is_overdue_24h: false,
  is_critical_48h: false,
  created_at: '2026-12-26T02:00:00+00:00',
  updated_at: '2026-12-26T02:00:00+00:00',
  items: [
    {
      id: 100,
      stock_transfer_id: 11,
      raw_material_id: 7,
      base_unit_id: 3,
      base_unit: { id: 3, code: 'kg', name: 'Kilogram' },
      sent_qty: '4.0000',
      input_unit_id: null,
      input_qty: null,
      received_qty: null,
      shortage_qty: null,
      discrepancy_reason: null,
      out_movement_id: null,
      in_movement_id: null,
      return_movement_id: null,
      raw_material: {
        id: 7,
        sku: 'RM-7',
        name: 'Bahan Uji',
        base_unit_id: 3,
        is_active: true,
        is_deleted: false,
      },
      unit_cost_snapshot: '1000.0000',
      line_value: '4000.00',
      received_value: null,
      discrepancy_value: null,
      is_unvalued: false,
      cost_source: 'wac',
    },
  ],
  events: [
    {
      id: 1,
      stock_transfer_id: 11,
      event_type: 'created',
      actor_id: 'user-1',
      actor: { id: 'user-1', name: 'Manager Sela' },
      payload: {},
      created_at: '2026-12-26T02:00:00+00:00',
    },
  ],
} as StockTransfer;

const setup = (role: 'admin' | 'inventory', activeOutletId: number) => {
  const pinia = createPinia();
  setActivePinia(pinia);
  const authStore = useAuthStore();
  authStore.user = {
    id: 'user-1',
    name: 'Manager Sela',
    username: 'manager',
    role,
    is_active: true,
  };
  const outletStore = useActiveOutletStore();
  outletStore.setOutlets(outlets);
  outletStore.setActiveOutlet(activeOutletId);
  return { pinia, outletStore };
};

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

describe('TransferDetail page', () => {
  it('warns on outlet mismatch and switches to the source outlet for dispatch', async () => {
    vi.mocked(stockTransferApi.show).mockResolvedValue({ data: { data: baseTransfer } } as never);
    const { pinia, outletStore } = setup('admin', 2);

    const wrapper = mount(TransferDetail, { global: { plugins: [pinia] } });
    await flushPromises();

    expect(wrapper.find('[data-testid="transfer-outlet-mismatch"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="transfer-dispatch"]').exists()).toBe(false);

    await wrapper.find('[data-testid="transfer-switch-outlet"]').trigger('click');
    await flushPromises();

    expect(outletStore.activeOutletId).toBe(1);
    expect(stockTransferApi.show).toHaveBeenCalledTimes(2);
    expect(wrapper.find('[data-testid="transfer-dispatch"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="transfer-outlet-mismatch"]').exists()).toBe(false);
  });

  it('validates received qty with shortage preview, reason and resolution before receiving', async () => {
    const inTransit = {
      ...baseTransfer,
      status: 'in_transit',
      version: 2,
      dispatched_at: '2026-12-26T03:00:00+00:00',
      in_transit_age_hours: 26,
      is_overdue_24h: true,
      is_critical_48h: false,
    } as StockTransfer;
    const received = {
      ...inTransit,
      status: 'received',
      version: 3,
      received_at: '2026-12-26T06:00:00+00:00',
      discrepancy_resolution: 'transit_loss',
      items: [
        {
          ...inTransit.items![0]!,
          received_qty: '3.0000',
          shortage_qty: '1.0000',
          discrepancy_reason: 'lost',
        },
      ],
    } as StockTransfer;

    vi.mocked(stockTransferApi.show).mockResolvedValue({ data: { data: inTransit } } as never);
    vi.mocked(stockTransferApi.receive).mockResolvedValue({ data: { data: received } } as never);
    const { pinia } = setup('admin', 2);

    const wrapper = mount(TransferDetail, { global: { plugins: [pinia] } });
    await flushPromises();

    expect(wrapper.find('[data-testid="transfer-receive-panel"]').exists()).toBe(true);
    const receivedInput = wrapper.find('input[aria-label="Jumlah diterima Bahan Uji"]');
    await receivedInput.setValue('3');
    const preview = wrapper.find('[data-testid="shortage-preview-100"]');
    expect(preview.text()).toBe('1 kg');

    await wrapper.find('select[aria-label="Alasan selisih Bahan Uji"]').setValue('lost');
    await wrapper
      .find('input[aria-label="Catat sebagai selisih transit (loss)"]')
      .setValue(true);
    await wrapper.find('[data-testid="transfer-receive-submit"]').trigger('click');
    await flushPromises();

    expect(stockTransferApi.receive).toHaveBeenCalledWith(
      11,
      expect.objectContaining({
        version: 2,
        discrepancy_resolution: 'transit_loss',
        items: [
          expect.objectContaining({
            raw_material_id: 7,
            received_qty: '3',
            discrepancy_reason: 'lost',
          }),
        ],
      }),
      expect.any(String),
    );
    expect(wrapper.find('[data-testid="transfer-status"]').text()).toContain('Diterima');
  });

  it('hides all Rupiah valuation fields for the inventory role', async () => {
    vi.mocked(stockTransferApi.show).mockResolvedValue({ data: { data: baseTransfer } } as never);
    const { pinia } = setup('inventory', 2);

    const wrapper = mount(TransferDetail, { global: { plugins: [pinia] } });
    await flushPromises();

    expect(wrapper.text()).not.toContain('Nilai Baris');
    expect(wrapper.text()).not.toContain('Rp');
    expect(wrapper.text()).toContain('nilai rupiah disembunyikan');
  });
});
