import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { orderApi } from '../../api/orderApi';
import { useOrderStore } from '../orderStore';
import type { BackOfficeOrderDetail, BackOfficeOrderSummary } from '@shared/types/order';

vi.mock('../../api/orderApi', () => ({
  orderApi: {
    index: vi.fn(),
    show: vi.fn(),
    void: vi.fn(),
  },
}));

const summary = (overrides: Partial<BackOfficeOrderSummary> = {}): BackOfficeOrderSummary => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 0,
  outlet: { id: 1, code: 'OUTLET-01', name: 'SelaRasa' },
  cashier: { id: 'user-1', name: 'Kasir' },
  shift: { id: 5, name: 'Pagi' },
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  item_count: 2,
  payment_method: 'cash',
  grand_total: '58000.00',
  commission_amount: '0.00',
  net_proceeds: '58000.00',
  merchant_payout_estimate: '58000.00',
  total_hpp: '20000.00',
  hpp_status: 'complete',
  is_grace_period_order: false,
  has_stock_warning: false,
  completed_at: '2026-12-23T10:00:00+00:00',
  voided_at: null,
  ...overrides,
});

const detail = (overrides: Partial<BackOfficeOrderDetail> = {}): BackOfficeOrderDetail => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 0,
  is_grace_period_order: false,
  has_stock_warning: false,
  outlet: { id: 1, code: 'OUTLET-01', name: 'SelaRasa', timezone: 'Asia/Makassar' },
  cashier: { id: 'user-1', name: 'Kasir', username: 'kasir' },
  cashier_shift_id: 5,
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_config_snapshot: {
    commission_percent: '0.00',
    tax_rate_percent: '0.00',
    service_charge_rate_percent: '0.00',
    tax_inclusive: false,
    service_charge_taxable: true,
  },
  amounts: {
    subtotal_amount: '58000.00',
    service_charge_amount: '0.00',
    item_tax_amount: '0.00',
    service_charge_tax_amount: '0.00',
    tax_amount: '0.00',
    rounding_amount: '0.00',
    grand_total: '58000.00',
  },
  financials: {
    commission_amount: '0.00',
    net_proceeds: '58000.00',
    merchant_payout_estimate: '58000.00',
    total_hpp: '20000.00',
    gross_margin: '38000.00',
  },
  hpp_status: 'complete',
  items: [],
  payments: [],
  stock_movements: [],
  customer_note: null,
  void: { voided_at: null, voided_by: null, void_reason: null },
  completed_at: '2026-12-23T10:00:00+00:00',
  created_at: '2026-12-23T10:00:00+00:00',
  updated_at: '2026-12-23T10:00:00+00:00',
  ...overrides,
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useOrderStore (Back Office)', () => {
  it('loads the paginated order list', async () => {
    vi.mocked(orderApi.index).mockResolvedValue({
      data: {
        data: [summary()],
        meta: { current_page: 2, last_page: 4, per_page: 15, total: 55 },
      },
    } as never);

    const store = useOrderStore();
    const loaded = await store.fetchOrders({ status: 'completed' });

    expect(loaded).toBe(true);
    expect(store.orders).toHaveLength(1);
    expect(store.pagination).toEqual({ current_page: 2, last_page: 4, per_page: 15, total: 55 });
    expect(orderApi.index).toHaveBeenCalledWith({ per_page: 15, status: 'completed' });
  });

  it('loads one order detail', async () => {
    vi.mocked(orderApi.show).mockResolvedValue({ data: { data: detail() } } as never);

    const store = useOrderStore();
    const loaded = await store.fetchOrder(101);

    expect(loaded).toBe(true);
    expect(store.detail?.order_number).toBe('ORD-OUTLET-01-20261223-0001');
    expect(store.detailError).toBeNull();
  });

  it('voids an order, keeps the replay flag and refreshes the list', async () => {
    vi.mocked(orderApi.void).mockResolvedValue({
      data: { data: detail({ status: 'voided', version: 1 }) },
      headers: { 'idempotent-replay': 'true' },
    } as never);
    vi.mocked(orderApi.index).mockResolvedValue({
      data: { data: [summary({ status: 'voided' })], meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 } },
    } as never);

    const store = useOrderStore();
    const voided = await store.voidOrder(
      101,
      { expected_version: 0, reason: 'Salah input pesanan' },
      '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
    );

    expect(voided).toBe(true);
    expect(store.detail?.status).toBe('voided');
    expect(store.voidReplayed).toBe(true);
    expect(orderApi.void).toHaveBeenCalledWith(
      101,
      { expected_version: 0, reason: 'Salah input pesanan' },
      '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
    );
    expect(orderApi.index).toHaveBeenCalled();
  });

  it('maps void conflicts to the shared order error shape', async () => {
    vi.mocked(orderApi.void).mockRejectedValue({
      response: {
        status: 409,
        data: { code: 'already_voided', message: 'This order has already been voided.' },
      },
    });

    const store = useOrderStore();
    const voided = await store.voidOrder(
      101,
      { expected_version: 0, reason: 'Salah input pesanan' },
      '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
    );

    expect(voided).toBe(false);
    expect(store.voidError?.code).toBe('already_voided');
    expect(store.voidError?.status).toBe(409);
  });
});
