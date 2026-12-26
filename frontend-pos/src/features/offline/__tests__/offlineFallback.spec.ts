import 'fake-indexeddb/auto';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { orderApi } from '@/features/order/api/orderApi';
import { useOrderStore } from '@/features/order/stores/orderStore';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { resetOfflineDatabaseForTests, writeDeviceMeta } from '@/features/offline/db/offlineDb';
import type { OfflineBootstrap } from '@/features/offline/types';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { OrderQuote } from '@shared/types/order';
import type { CashierShift } from '@/features/shift/types/shift';
import type { User } from '@shared/types/auth';

vi.mock('@/features/order/api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
  },
}));

const taxConfig = {
  tax_rate_percent: '0.00',
  service_charge_rate_percent: '0.00',
  tax_inclusive: false,
  service_charge_taxable: true,
};

const bootstrap: OfflineBootstrap = {
  catalog_version: 'b'.repeat(64),
  server_time: '2026-12-26T10:00:00.000Z',
  offline_session_max_hours: 24,
  outlet: { id: 1, code: 'OUTLET-01', name: 'Outlet Utama', timezone: 'Asia/Jakarta' },
  channels: [
    {
      id: 1,
      code: 'dine_in',
      name: 'Dine In',
      channel_type: 'direct',
      tax_config: taxConfig,
    },
  ],
  tax_config: taxConfig,
  payment_methods: ['cash', 'edc_debit', 'edc_credit'],
  payment_config: {
    cash_rounding_mode: 'none',
    require_reference_for_edc: false,
    max_split_payments: 4,
  },
  categories: [],
  products: [
    {
      id: 1,
      name: 'Latte',
      category: null,
      image_url: null,
      is_taxable: false,
      is_service_chargeable: false,
      variants: [
        {
          id: 10,
          name: 'Large',
          sku: 'LAT-L',
          price: '25000.00',
          status: 'available',
          is_orderable: true,
          blocking_reason: null,
          blocking_group_ids: [],
          modifier_groups: [],
        },
      ],
    },
  ],
  catalogs: {
    '1': {
      products: [],
      categories: [],
    },
  },
};

const line: CartLine = {
  lineKey: '10',
  variantId: 10,
  productId: 1,
  productName: 'Latte',
  variantName: 'Large',
  unitPrice: '25000.00',
  optionIds: [],
  optionNames: [],
  qty: 1,
  sku: 'LAT-L',
  isTaxable: false,
  isServiceChargeable: false,
  unitBasePrice: '25000.00',
  unitModifiersTotal: '0.00',
  modifiers: [],
};

const quote = (): OrderQuote => ({
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_config_hash: 'sha256:abc',
  tax_inclusive: false,
  subtotal_amount: '25000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  rounding_amount: '0.00',
  grand_total: '25000.00',
  items: [
    {
      variant_id: 10,
      product_name: 'Latte',
      variant_name: 'Large',
      quantity: 1,
      unit_base_price: '25000.00',
      unit_modifiers_total: '0.00',
      unit_price: '25000.00',
      line_subtotal: '25000.00',
      modifiers: [],
    },
  ],
});

const user: User = {
  id: 'cashier-uuid',
  name: 'Kasir',
  username: 'cashier',
  role: 'cashier',
  is_active: true,
  joined_at: null,
};

const shift: CashierShift = {
  id: 7,
  outlet_id: 1,
  user_id: user.id,
  shift_id: 1,
  opening_balance: '500000.00',
  closing_balance: null,
  expected_balance: null,
  variance: null,
  status: 'open',
  version: 0,
  reconciliation_status: 'open',
  notes: null,
  started_at: '2026-12-26T08:00:00+00:00',
  ended_at: null,
};

beforeEach(async () => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
  await resetOfflineDatabaseForTests();
});

describe('offline checkout fallback', () => {
  it('queues a timed-out online checkout with the same client_order_uuid', async () => {
    const offline = useOfflineStore();
    const orderStore = useOrderStore();
    const device = { key: 'device' as const, device_uuid: 'device-uuid', device_code: 'POS1', local_seq: 0 };

    await writeDeviceMeta(device);
    offline.device = device;
    offline.bootstrap = bootstrap;
    offline.catalogCache = {
      key: 'catalog',
      bootstrap,
      clock_offset_ms: 0,
      cached_at: '2026-12-26T10:00:00.000Z',
      last_online_verified_at: '2026-12-26T10:00:00.000Z',
      storage_persisted: false,
    };
    offline.sessionMeta = {
      key: 'session',
      user,
      accessible_outlets: [],
      default_outlet_id: 1,
      outlet: bootstrap.outlet,
      cashier_shift: shift,
      last_online_verified_at: '2026-12-26T10:00:00.000Z',
      expires_at: new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString(),
    };
    offline.setOnline(true);

    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);
    // Network error without a response -> timeout/offline fallback.
    vi.mocked(orderApi.checkout).mockRejectedValue(new Error('Network Error'));

    expect(await orderStore.loadQuote(1, [line])).toBe(true);
    const key = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    const payments = [{ payment_method: 'cash' as const, amount: '25000.00', cash_received: '50000.00' }];

    const onlineOrder = await orderStore.checkout(payments, key, 'none');
    expect(onlineOrder).toBeNull();
    expect(orderStore.lastNetworkFailure).toBe(true);

    const offResult = await orderStore.checkoutOffline(payments, key, 'none', [line]);
    expect(offResult).not.toBeNull();
    expect(offResult?.client_order_uuid).toBe(key);
    expect(offline.outbox).toHaveLength(1);
    expect(offline.outbox[0]?.client_order_uuid).toBe(key);
    expect(orderApi.checkout).toHaveBeenCalledWith(expect.anything(), key);
  });

  it('builds an offline quote from the cached bootstrap without calling the API', async () => {
    const offline = useOfflineStore();
    const orderStore = useOrderStore();
    offline.bootstrap = bootstrap;
    offline.setOnline(false);

    const loaded = await orderStore.loadQuote(1, [line]);

    expect(loaded).toBe(true);
    expect(orderStore.quote?.offline).toBe(true);
    expect(orderStore.quote?.grand_total).toBe('25000.00');
    expect(orderApi.quote).not.toHaveBeenCalled();
  });
});
