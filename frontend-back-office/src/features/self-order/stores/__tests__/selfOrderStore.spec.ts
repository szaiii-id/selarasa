import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useSelfOrderStore } from '../selfOrderStore';
import { selfOrderApi } from '../../api/selfOrderApi';
import type {
  SelfOrderHistoryItem,
  SelfOrderQrTable,
  SelfOrderSetting,
} from '../../types/selfOrder';

vi.mock('../../api/selfOrderApi', () => ({
  selfOrderApi: {
    listTables: vi.fn(),
    generateQr: vi.fn(),
    revokeQr: vi.fn(),
    getSettings: vi.fn(),
    updateSettings: vi.fn(),
    listSalesChannels: vi.fn(),
    listRequests: vi.fn(),
  },
}));

const table: SelfOrderQrTable = {
  table_id: 3,
  code: 'A01',
  name: 'Meja A01',
  is_active: true,
  qr_status: 'active',
  issued_at: '2026-12-28T10:00:00+00:00',
  revoked_at: null,
  last_scanned_at: null,
};

const setting: SelfOrderSetting = {
  outlet_id: 1,
  self_order_enabled: true,
  self_order_require_confirmation: true,
  self_order_sales_channel_id: 2,
  max_pending_per_table: 3,
  max_items_per_request: 30,
  request_ttl_minutes: 30,
  version: 0,
  updated_by: null,
  updated_at: null,
};

const historyItem: SelfOrderHistoryItem = {
  id: 5,
  request_code: 'SO-20261228-000001',
  status: 'confirmed',
  table_id: 3,
  table_label: 'Meja A01',
  guest_name: 'Budi',
  order_note: null,
  subtotal: '25000.00',
  service_charge_amount: '0.00',
  tax_amount: '0.00',
  estimated_total: '25000.00',
  expires_at: '2026-12-28T12:00:00+00:00',
  open_bill_id: 9,
  open_bill_round_no: 1,
  reject_reason: null,
  reviewed_by: 'cashier',
  reviewed_at: '2026-12-28T11:35:00+00:00',
  created_at: '2026-12-28T11:30:00+00:00',
  items: [],
};

describe('selfOrderStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('loads tables and returns a one-time generated QR token', async () => {
    vi.mocked(selfOrderApi.listTables)
      .mockResolvedValueOnce({ data: { data: [table] } } as never)
      .mockResolvedValueOnce({ data: { data: [{ ...table, qr_status: 'active' }] } } as never);
    vi.mocked(selfOrderApi.generateQr).mockResolvedValue({
      data: {
        data: {
          table_id: 3,
          token: 'plain-token',
          public_url: 'https://pos.example.test/order/plain-token',
          issued_at: '2026-12-28T11:40:00+00:00',
        },
      },
    } as never);

    const store = useSelfOrderStore();
    await store.loadTables();
    expect(store.tables).toHaveLength(1);

    const qr = await store.generateQr(3);
    expect(qr?.token).toBe('plain-token');
    expect(qr?.public_url).toBe('https://pos.example.test/order/plain-token');
    expect(selfOrderApi.generateQr).toHaveBeenCalledWith(3);
    expect(store.notice).toContain('hanya ditampilkan sekali');
    expect(store.tables[0]?.qr_status).toBe('active');
  });

  it('revokes QR and captures backend error messages', async () => {
    vi.mocked(selfOrderApi.revokeQr).mockResolvedValue({
      data: { data: { table_id: 3, qr_status: 'revoked', revoked_at: null } },
    } as never);
    vi.mocked(selfOrderApi.listTables).mockResolvedValue({ data: { data: [table] } } as never);

    const store = useSelfOrderStore();
    await expect(store.revokeQr(3)).resolves.toBe(true);
    expect(selfOrderApi.revokeQr).toHaveBeenCalledWith(3, 'Dinonaktifkan dari Back Office');

    vi.mocked(selfOrderApi.listTables).mockRejectedValueOnce({
      response: { status: 409, data: { code: 'outlet_inactive', message: 'raw' } },
    });
    await store.loadTables();
    expect(store.errorMessage).toBe('Outlet nonaktif. Data hanya dapat dibaca.');
  });

  it('loads settings with direct channels and saves with optimistic version', async () => {
    vi.mocked(selfOrderApi.getSettings).mockResolvedValue({ data: { data: setting } } as never);
    vi.mocked(selfOrderApi.listSalesChannels).mockResolvedValue({
      data: { data: [{ id: 2, code: 'dine_in', name: 'Dine In', channel_type: 'direct', is_active: true }] },
    } as never);
    vi.mocked(selfOrderApi.updateSettings).mockResolvedValue({
      data: { message: 'ok', data: { ...setting, max_pending_per_table: 5, version: 1 } },
    } as never);

    const store = useSelfOrderStore();
    await store.loadSettings();
    expect(store.setting?.self_order_sales_channel_id).toBe(2);
    expect(store.channels).toHaveLength(1);

    await expect(
      store.saveSettings({
        expected_version: 0,
        self_order_enabled: true,
        self_order_require_confirmation: true,
        self_order_sales_channel_id: 2,
        max_pending_per_table: 5,
        max_items_per_request: 30,
        request_ttl_minutes: 30,
      }),
    ).resolves.toBe(true);
    expect(selfOrderApi.updateSettings).toHaveBeenCalledWith(
      expect.objectContaining({ expected_version: 0, max_pending_per_table: 5 }),
    );
    expect(store.setting?.version).toBe(1);

    vi.mocked(selfOrderApi.updateSettings).mockRejectedValueOnce({
      response: {
        status: 422,
        data: {
          message: 'validation',
          errors: { self_order_sales_channel_id: ['Channel wajib dipilih.'] },
        },
      },
    });
    await expect(
      store.saveSettings({
        expected_version: 1,
        self_order_enabled: true,
        self_order_require_confirmation: true,
        self_order_sales_channel_id: null,
        max_pending_per_table: 5,
        max_items_per_request: 30,
        request_ttl_minutes: 30,
      }),
    ).resolves.toBe(false);
    expect(store.errors.self_order_sales_channel_id?.[0]).toBe('Channel wajib dipilih.');
  });

  it('loads request history with filters and pagination meta', async () => {
    vi.mocked(selfOrderApi.listRequests).mockResolvedValue({
      data: {
        data: [historyItem],
        meta: { current_page: 1, last_page: 2, per_page: 15, total: 16 },
      },
    } as never);

    const store = useSelfOrderStore();
    await store.loadRequests({ status: 'confirmed', table_id: 3, search: 'SO-2026', page: 1 });

    expect(selfOrderApi.listRequests).toHaveBeenCalledWith({
      status: 'confirmed',
      table_id: 3,
      search: 'SO-2026',
      page: 1,
    });
    expect(store.requests[0]?.request_code).toBe('SO-20261228-000001');
    expect(store.meta.total).toBe(16);
    expect(store.meta.last_page).toBe(2);
  });
});
