// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import OfflineSyncIndex from '../OfflineSyncIndex.vue';
import { offlineSyncApi } from '@/features/offline-sync/api/offlineSyncApi';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import type {
  OfflinePosDevice,
  OfflineSyncIssue,
} from '@/features/offline-sync/types/offlineSync';

vi.mock('@/features/offline-sync/api/offlineSyncApi', () => ({
  offlineSyncApi: {
    listDevices: vi.fn(),
    deactivateDevice: vi.fn(),
    listIssues: vi.fn(),
    retryStockDeduction: vi.fn(),
    resolveIssue: vi.fn(),
  },
}));

const deferredIssue = (overrides: Partial<OfflineSyncIssue> = {}): OfflineSyncIssue => ({
  id: 11,
  outlet_id: 1,
  order_id: 21,
  pos_device_id: 3,
  severity: 'needs_review',
  issue_type: 'stock_shortage_deferred',
  status: 'open',
  details: { raw_material_ids: [5] },
  resolved_by: null,
  resolved_at: null,
  resolution_note: null,
  created_at: '2026-12-26T10:00:00+00:00',
  updated_at: '2026-12-26T10:00:00+00:00',
  is_retryable: true,
  order: {
    id: 21,
    order_number: 'ORD-OUTLET-01-20261226-0003',
    client_order_uuid: '11111111-1111-4111-8111-111111111111',
    offline_ref_number: 'OFF-POS1-20261226-0003',
    cashier_shift_id: 1,
    completed_at: '2026-12-26T10:00:00+00:00',
    offline_occurred_at: '2026-12-26T10:00:00+00:00',
    device_occurred_at: '2026-12-26T10:00:00+00:00',
    grand_total: '25000.00',
    rounding_amount: '0.00',
    status: 'completed',
    inventory_deduction_status: 'deferred',
    sync_review_status: 'needs_review',
    catalog_version_snapshot: 'v1',
  },
  device: { id: 3, device_code: 'POS1', label: 'Kasir Depan', is_active: true },
  ...overrides,
});

const priceIssue = deferredIssue({
  id: 12,
  issue_type: 'price_mismatch',
  is_retryable: false,
  details: {
    catalog_version_snapshot: 'v1',
    items: [
      {
        variant_id: 10,
        field: 'unit_base_price',
        snapshot: '25000.00',
        active: '30000.00',
      },
    ],
  },
});

const device = (): OfflinePosDevice => ({
  id: 3,
  outlet_id: 1,
  device_uuid: '11111111-1111-4111-8111-111111111111',
  device_code: 'POS1',
  label: 'Kasir Depan',
  is_active: true,
  last_catalog_version: 'v1',
  last_seen_at: '2026-12-26T10:00:00+00:00',
  last_synced_at: null,
  deactivated_by: null,
  deactivated_at: null,
  created_at: '2026-12-26T09:00:00+00:00',
});

const meta = (open = 2) => ({
  current_page: 1,
  last_page: 1,
  per_page: 20,
  total: 2,
  open_needs_review: open,
});

const seedOutlet = () => {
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
};

const mountPage = () =>
  mount(OfflineSyncIndex, {
    global: {
      stubs: {
        RouterLink: { template: '<a><slot /></a>' },
        Teleport: true,
      },
    },
  });

beforeEach(() => {
  Object.defineProperty(window, 'localStorage', {
    value: { getItem: vi.fn(() => null), setItem: vi.fn(), removeItem: vi.fn() },
    configurable: true,
  });
  setActivePinia(createPinia());
  vi.clearAllMocks();
  seedOutlet();

  vi.mocked(offlineSyncApi.listIssues).mockResolvedValue({
    data: { data: [deferredIssue(), priceIssue], meta: meta(2) },
  } as never);
  vi.mocked(offlineSyncApi.listDevices).mockResolvedValue({
    data: { data: [device()] },
  } as never);
  vi.mocked(offlineSyncApi.retryStockDeduction).mockResolvedValue({
    data: {
      message: 'Stok berhasil dipotong ulang.',
      data: {
        issue: deferredIssue({
          status: 'resolved',
          is_retryable: false,
          resolution_note: 'Stok berhasil dipotong ulang.',
        }),
        order: {
          id: 21,
          order_number: 'ORD-OUTLET-01-20261226-0003',
          inventory_deduction_status: 'posted',
          sync_review_status: 'resolved',
        },
        issues: [],
      },
    },
  } as never);
  vi.mocked(offlineSyncApi.resolveIssue).mockResolvedValue({
    data: {
      message: 'Issue selesai.',
      data: {
        issue: { ...priceIssue, status: 'resolved', resolution_note: 'Harga sudah dikonfirmasi' },
        order: {
          id: 21,
          order_number: 'ORD-OUTLET-01-20261226-0003',
          inventory_deduction_status: 'posted',
          sync_review_status: 'resolved',
        },
        issues: [],
      },
    },
  } as never);
  vi.mocked(offlineSyncApi.deactivateDevice).mockResolvedValue({
    data: { message: 'ok', data: { ...device(), is_active: false } },
  } as never);
});

describe('OfflineSyncIndex page', () => {
  it('lists issues, applies filters and shows open count', async () => {
    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.text()).toContain('Sinkronisasi Offline');
    expect(wrapper.get('[data-testid="offline-sync-open-count"]').text()).toContain('2');
    expect(wrapper.get('[data-testid="offline-issue-row-11"]').text()).toContain('OFF-POS1-20261226-0003');
    expect(wrapper.get('[data-testid="offline-issue-row-11"]').text()).toContain('Stok Kurang (Ditunda)');
    expect(wrapper.get('[data-testid="offline-issue-row-12"]').text()).toContain('Selisih Harga');

    await wrapper.get('[data-testid="offline-filter-severity"]').setValue('needs_review');
    await wrapper.get('[data-testid="offline-filter-type"]').setValue('price_mismatch');
    await wrapper.get('[data-testid="offline-sync-apply-filter"]').trigger('click');
    await flushPromises();

    expect(offlineSyncApi.listIssues).toHaveBeenLastCalledWith(
      expect.objectContaining({
        status: 'open',
        severity: 'needs_review',
        issue_type: 'price_mismatch',
        page: 1,
        per_page: 20,
      }),
    );
  });

  it('shows the snapshot comparison, retries deferred stock and requires a resolution note', async () => {
    const wrapper = mountPage();
    await flushPromises();

    // Deferred issue: retry button visible and warning note shown.
    await wrapper.get('[data-testid="offline-issue-detail-11"]').trigger('click');
    expect(wrapper.get('[data-testid="offline-issue-detail-modal"]').text()).toContain(
      'Order dengan pemotongan stok tertunda sementara dapat memicu selisih',
    );
    expect(wrapper.get('[data-testid="offline-issue-retry"]').exists()).toBe(true);

    await wrapper.get('[data-testid="offline-issue-retry"]').trigger('click');
    await flushPromises();
    expect(offlineSyncApi.retryStockDeduction).toHaveBeenCalledWith(11);
    expect(wrapper.text()).toContain('Stok berhasil dipotong ulang.');
    await wrapper.get('[data-testid="offline-issue-detail-close"]').trigger('click');

    // Price mismatch: shows snapshot vs active and resolution requires a note.
    await wrapper.get('[data-testid="offline-issue-detail-12"]').trigger('click');
    expect(wrapper.get('[data-testid="offline-issue-compare-snapshot"]').text()).toBe('25000.00');
    expect(wrapper.get('[data-testid="offline-issue-compare-active"]').text()).toBe('30000.00');
    expect(wrapper.find('[data-testid="offline-issue-retry"]').exists()).toBe(false);

    const resolveBtn = wrapper.get('[data-testid="offline-issue-resolve"]');
    expect(resolveBtn.attributes('disabled')).toBeDefined();

    await wrapper.get('[data-testid="offline-issue-resolution-note"]').setValue('Harga sudah dikonfirmasi');
    await wrapper.vm.$nextTick();
    const enabledResolveBtn = wrapper.get('[data-testid="offline-issue-resolve"]');
    expect(enabledResolveBtn.attributes('disabled')).toBeUndefined();
    await enabledResolveBtn.trigger('click');
    await flushPromises();

    expect(offlineSyncApi.resolveIssue).toHaveBeenCalledWith(12, {
      resolution_note: 'Harga sudah dikonfirmasi',
    });
    expect(wrapper.text()).toContain('Issue selesai.');
  });

  it('switches to the device tab and deactivates a device', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.get('[data-testid="offline-sync-tab-devices"]').trigger('click');
    await flushPromises();

    expect(offlineSyncApi.listDevices).toHaveBeenCalledTimes(1);
    expect(wrapper.get('[data-testid="offline-device-row-3"]').text()).toContain('POS1');
    expect(wrapper.get('[data-testid="offline-device-row-3"]').text()).toContain('Aktif');

    await wrapper.get('[data-testid="offline-device-deactivate-3"]').trigger('click');
    await flushPromises();

    expect(offlineSyncApi.deactivateDevice).toHaveBeenCalledWith(3, {});
    expect(wrapper.get('[data-testid="offline-device-row-3"]').text()).toContain('Nonaktif');
  });
});
