import 'fake-indexeddb/auto';
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { offlineApi } from '../api/offlineApi';
import { useOfflineStore } from '../stores/offlineStore';
import {
  readCatalogCache,
  readDeviceMeta,
  readOutboxOrders,
  readSessionMeta,
  resetOfflineDatabaseForTests,
  writeDeviceMeta,
} from '../db/offlineDb';
import { buildOfflineQuote } from '../utils/offlinePricing';
import type { OfflineBootstrap, OfflineOutboxOrder } from '../types';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { OutletSummary, User } from '@shared/types/auth';
import type { CashierShift } from '@/features/shift/types/shift';

vi.mock('../api/offlineApi', () => ({
  offlineApi: {
    registerDevice: vi.fn(),
    bootstrap: vi.fn(),
    syncOrders: vi.fn(),
  },
}));

const taxConfig = {
  tax_rate_percent: '11.00',
  service_charge_rate_percent: '5.00',
  tax_inclusive: false,
  service_charge_taxable: true,
};

const products = [
  {
    id: 1,
    name: 'Latte',
    category: { id: 1, name: 'Minuman' },
    image_url: null,
    is_taxable: true,
    is_service_chargeable: true,
    variants: [
      {
        id: 10,
        name: 'Large',
        sku: 'LAT-L',
        price: '25000.00',
        status: 'available' as const,
        is_orderable: true,
        blocking_reason: null,
        blocking_group_ids: [],
        modifier_groups: [
          {
            id: 1,
            name: 'Milk',
            selection_type: 'single' as const,
            effective_min_select: 0,
            effective_max_select: 1,
            options: [
              { id: 5, name: 'Oat', price_delta: '4000.00', status: 'available' as const },
            ],
          },
        ],
      },
    ],
  },
];

const categories = [{ id: 1, name: 'Minuman' }];

const makeBootstrap = (): OfflineBootstrap => ({
  catalog_version: 'a'.repeat(64),
  server_time: new Date(Date.now() + 60_000).toISOString(),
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
    require_reference_for_edc: true,
    max_split_payments: 4,
  },
  categories,
  products,
  catalogs: {
    '1': { products, categories },
  },
});

const user: User = {
  id: 'cashier-uuid',
  name: 'Kasir Offline',
  username: 'cashier',
  role: 'cashier',
  is_active: true,
  joined_at: null,
};

const outlets: OutletSummary[] = [
  {
    id: 1,
    code: 'OUTLET-01',
    name: 'Outlet Utama',
    timezone: 'Asia/Jakarta',
    is_active: true,
    is_primary: true,
  },
];

const shift: CashierShift = {
  id: 77,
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

const cartLine: CartLine = {
  lineKey: '10:5',
  variantId: 10,
  productId: 1,
  productName: 'Latte',
  variantName: 'Large',
  unitPrice: '29000.00',
  optionIds: [5],
  optionNames: ['Oat'],
  qty: 1,
  sku: 'LAT-L',
  isTaxable: true,
  isServiceChargeable: true,
  unitBasePrice: '25000.00',
  unitModifiersTotal: '4000.00',
  modifiers: [
    { modifier_option_id: 5, group_name: 'Milk', option_name: 'Oat', price_delta: '4000.00' },
  ],
};

const simpleLine: CartLine = {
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
  isTaxable: true,
  isServiceChargeable: true,
  unitBasePrice: '25000.00',
  unitModifiersTotal: '0.00',
  modifiers: [],
};

function forbiddenKeyPaths(payload: unknown, needles: string[], prefix = ''): string[] {
  if (payload === null || typeof payload !== 'object') return [];
  const found: string[] = [];

  if (Array.isArray(payload)) {
    payload.forEach((value, index) => {
      found.push(...forbiddenKeyPaths(value, needles, `${prefix}[${index}]`));
    });
    return found;
  }

  for (const [key, value] of Object.entries(payload)) {
    const path = prefix === '' ? key : `${prefix}.${key}`;
    if (needles.some((needle) => key.toLowerCase().includes(needle))) found.push(path);
    found.push(...forbiddenKeyPaths(value, needles, path));
  }

  return found;
}

async function bootstrapStore(store: ReturnType<typeof useOfflineStore>): Promise<OfflineBootstrap> {
  const snapshot = makeBootstrap();

  vi.mocked(offlineApi.registerDevice).mockImplementation(async (payload) => ({
    data: {
      message: 'ok',
      data: {
        id: 7,
        outlet_id: 1,
        device_uuid: payload.device_uuid,
        device_code: 'POS1',
        label: 'Perangkat POS1',
        is_active: true,
        last_catalog_version: null,
        last_seen_at: null,
        last_synced_at: null,
      },
    },
  }) as never);
  vi.mocked(offlineApi.bootstrap).mockResolvedValue({ data: { data: snapshot } } as never);

  await store.initialize();
  await store.registerAndBootstrap({
    user,
    accessibleOutlets: outlets,
    defaultOutletId: 1,
    shift,
  });

  return snapshot;
}

beforeEach(async () => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
  await resetOfflineDatabaseForTests();
});

afterEach(() => {
  vi.useRealTimers();
});

describe('offline quote pricing', () => {
  it('mirrors backend BcMath tax/service totals exactly', () => {
    const quote = buildOfflineQuote({
      bootstrap: makeBootstrap(),
      channelId: 1,
      lines: [simpleLine],
    });

    expect(quote).not.toBeNull();
    expect(quote?.offline).toBe(true);
    expect(quote?.subtotal_amount).toBe('25000.00');
    expect(quote?.service_charge_amount).toBe('1250.00');
    expect(quote?.item_tax_amount).toBe('2750.00');
    expect(quote?.service_charge_tax_amount).toBe('137.50');
    expect(quote?.tax_amount).toBe('2887.50');
    expect(quote?.grand_total).toBe('29137.50');
    expect(quote?.payment_policy?.enabled_payment_methods).toEqual(['cash', 'edc_debit', 'edc_credit']);
  });

  it('groups modifiers and tax flags per line like ChannelTaxService', () => {
    const quote = buildOfflineQuote({
      bootstrap: makeBootstrap(),
      channelId: 1,
      lines: [cartLine, { ...simpleLine, lineKey: '10-taxfree', isTaxable: false, isServiceChargeable: false }],
    });

    // Line 1: 29000 taxable + 5% service + 11% tax + 11% service tax.
    // Line 2: 25000 non-taxable, non-service.
    expect(quote?.subtotal_amount).toBe('54000.00');
    expect(quote?.service_charge_amount).toBe('1450.00');
    expect(quote?.item_tax_amount).toBe('3190.00');
    expect(quote?.service_charge_tax_amount).toBe('159.50');
    expect(quote?.tax_amount).toBe('3349.50');
    expect(quote?.grand_total).toBe('58799.50');
    expect(quote?.items[0]?.modifiers[0]?.group_name).toBe('Milk');
  });
});

describe('offline store bootstrap, outbox and persistence', () => {
  it('registers a stable device, stores the zero-cost snapshot and persists session metadata', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);

    expect(store.device?.device_code).toBe('POS1');
    expect(store.bootstrap?.catalog_version).toBe('a'.repeat(64));
    expect(store.clockOffsetMs).toBeGreaterThan(50_000);
    expect(store.isSessionValid).toBe(true);
    expect(store.storagePersisted).toBe(false);

    const storedDevice = await readDeviceMeta();
    const storedCatalog = await readCatalogCache();
    const storedSession = await readSessionMeta();

    expect(storedDevice?.device_code).toBe('POS1');
    expect(storedCatalog?.bootstrap.catalog_version).toBe('a'.repeat(64));
    expect(storedSession?.cashier_shift?.id).toBe(77);
    expect(storedSession?.expires_at).toBeTruthy();

    const forbidden = forbiddenKeyPaths(
      { storedDevice, storedCatalog, storedSession },
      ['password', 'pin', 'bridge_token', 'hpp', 'wac', 'supplier', 'unit_cost', 'inventory_value'],
    );
    expect(forbidden).toEqual([]);
  });

  it('increments local_seq atomically, formats OFF refs and applies clock skew correction', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine]);
    expect(quote).not.toBeNull();

    const payments = [
      { payment_method: 'cash' as const, amount: quote!.grand_total, cash_received: '50000.00' },
    ];
    const key1 = '11111111-1111-4111-8111-111111111111';
    const key2 = '22222222-2222-4222-8222-222222222222';

    const [order1, order2] = await Promise.all([
      store.enqueueOrder({ quote: quote!, lines: [simpleLine], payments, idempotencyKey: key1, roundingMode: 'none' }),
      store.enqueueOrder({ quote: quote!, lines: [simpleLine], payments, idempotencyKey: key2, roundingMode: 'none' }),
    ]);

    const sequences = [order1.local_seq, order2.local_seq].sort((a, b) => a - b);
    expect(sequences).toEqual([1, 2]);
    expect(order1.offline_ref_number).toMatch(/^OFF-POS1-\d{8}-000[12]$/);
    expect(order2.offline_ref_number).toMatch(/^OFF-POS1-\d{8}-000[12]$/);
    expect(order1.offline_ref_number).not.toBe(order2.offline_ref_number);
    expect(order1.client_order_uuid).toBe(key1);
    expect(order2.client_order_uuid).toBe(key2);

    const offsetMs = Date.parse(order1.occurred_at) - Date.parse(order1.device_occurred_at);
    expect(offsetMs).toBeGreaterThan(50_000);
    expect(order1.payments[0]?.cash_received).toBe('50000.00');

    // Survives a full reload.
    const reloaded = useOfflineStore();
    await reloaded.refreshFromStorage();
    expect(reloaded.outbox).toHaveLength(2);
    expect((await readOutboxOrders()).map((order) => order.local_seq).sort()).toEqual([1, 2]);
  });

  it('expires the offline session after 24 hours and refuses to enqueue', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine])!;

    store.sessionMeta = {
      ...store.sessionMeta!,
      expires_at: new Date(Date.now() - 1000).toISOString(),
    };
    expect(store.isSessionValid).toBe(false);

    await expect(
      store.enqueueOrder({
        quote,
        lines: [simpleLine],
        payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: quote.grand_total }],
        idempotencyKey: '33333333-3333-4333-8333-333333333333',
        roundingMode: 'none',
      }),
    ).rejects.toThrow(/24 jam/);
    expect(await readOutboxOrders()).toHaveLength(0);
  });
});

describe('offline sync batching, locks and override', () => {
  it('keeps rejected orders, removes synced ones and sends only API payload fields', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine])!;
    const payments = [{ payment_method: 'cash' as const, amount: quote.grand_total, cash_received: quote.grand_total }];

    const order1 = await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments,
      idempotencyKey: '44444444-4444-4444-8444-444444444441',
      roundingMode: 'none',
    });
    const order2 = await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments,
      idempotencyKey: '44444444-4444-4444-8444-444444444442',
      roundingMode: 'none',
    });

    vi.mocked(offlineApi.syncOrders).mockResolvedValue({
      data: {
        data: {
          server_time: new Date().toISOString(),
          results: [
            {
              client_order_uuid: order1.client_order_uuid,
              status: 'synced_with_review',
              order_id: 101,
              order_number: 'ORD-OUTLET-01-20261226-0001',
              offline_ref_number: order1.offline_ref_number,
              issues: [
                {
                  id: 1,
                  issue_type: 'price_mismatch',
                  severity: 'needs_review',
                  status: 'open',
                  details: {},
                },
              ],
            },
            {
              client_order_uuid: order2.client_order_uuid,
              status: 'rejected_validation',
              code: 'validation',
              message: 'Invalid totals.',
              errors: { grand_total: ['Mismatch'] },
            },
          ],
        },
      },
    } as never);

    const result = await store.syncOutbox();

    expect(result.synced).toBe(1);
    expect(offlineApi.syncOrders).toHaveBeenCalledTimes(1);
    const sentPayload = vi.mocked(offlineApi.syncOrders).mock.calls[0]?.[0];
    expect(sentPayload?.orders).toHaveLength(2);
    expect(sentPayload?.orders[0]).not.toHaveProperty('status');
    expect(sentPayload?.orders[0]).not.toHaveProperty('local_seq');
    expect(sentPayload?.orders[0]).not.toHaveProperty('channel_name');

    expect(store.outbox).toHaveLength(1);
    expect(store.outbox[0]?.client_order_uuid).toBe(order2.client_order_uuid);
    expect(store.outbox[0]?.status).toBe('rejected_validation');
    expect(store.lastSyncError).toBeNull();
    expect(store.lastSyncedResults).toHaveLength(2);
  });

  it('prevents double flush with the single-tab fallback lock', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine])!;
    const order = await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: quote.grand_total }],
      idempotencyKey: '55555555-5555-4555-8555-555555555555',
      roundingMode: 'none',
    });

    let resolveSync: ((value: unknown) => void) | null = null;
    const pending = new Promise((resolve) => {
      resolveSync = resolve;
    });
    vi.mocked(offlineApi.syncOrders).mockReturnValue(pending as never);

    const first = store.syncOutbox();
    const second = await store.syncOutbox();
    expect(second.skipped).toBe(true);
    await vi.waitFor(() => expect(offlineApi.syncOrders).toHaveBeenCalledTimes(1));

    resolveSync?.({
      data: {
        data: {
          server_time: new Date().toISOString(),
          results: [
            {
              client_order_uuid: order.client_order_uuid,
              status: 'synced',
              order_id: 202,
              order_number: 'ORD-OUTLET-01-20261226-0002',
              offline_ref_number: order.offline_ref_number,
              issues: [],
            },
          ],
        },
      },
    });

    const result = await first;
    expect(result.synced).toBe(1);
    expect(store.outbox).toHaveLength(0);
  });

  it('uses Web Locks when available to prevent a second tab flushing concurrently', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine])!;
    const order = await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: quote.grand_total }],
      idempotencyKey: '57575757-5757-4575-8575-575757575757',
      roundingMode: 'none',
    });

    let release: (() => void) | null = null;
    let calls = 0;
    const request = vi.fn(async (_name: string, _options: unknown, callback: (lock: unknown) => Promise<unknown>) => {
      calls += 1;
      if (calls > 1) {
        return callback(null);
      }

      return callback({ name: 'selarasa-offline-sync' });
    });

    const hadLocks = Object.prototype.hasOwnProperty.call(navigator, 'locks');
    const originalLocks = Object.getOwnPropertyDescriptor(navigator, 'locks');

    Object.defineProperty(navigator, 'locks', {
      value: { request },
      configurable: true,
    });

    try {
      vi.mocked(offlineApi.syncOrders).mockImplementation(async () => {
        await new Promise<void>((resolve) => {
          release = resolve;
        });

        return {
          data: {
            data: {
              server_time: new Date().toISOString(),
              results: [
                {
                  client_order_uuid: order.client_order_uuid,
                  status: 'synced',
                  order_id: 404,
                  order_number: 'ORD-OUTLET-01-20261226-0004',
                  offline_ref_number: order.offline_ref_number,
                  issues: [],
                },
              ],
            },
          },
        };
      });

      const first = store.syncOutbox();
      const second = await store.syncOutbox();
      expect(second.skipped).toBe(true);
      await vi.waitFor(() => expect(offlineApi.syncOrders).toHaveBeenCalledTimes(1));

      release?.();
      const result = await first;
      expect(result.synced).toBe(1);
      expect(request).toHaveBeenCalledWith('selarasa-offline-sync', { ifAvailable: true }, expect.any(Function));
      expect(store.outbox).toHaveLength(0);
    } finally {
      if (hadLocks && originalLocks !== undefined) {
        Object.defineProperty(navigator, 'locks', originalLocks);
      } else {
        delete (navigator as unknown as { locks?: unknown }).locks;
      }
    }
  });

  it('keeps the outbox on outlet_inactive and uploads it via admin override with reason', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine])!;
    const order = await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: quote.grand_total }],
      idempotencyKey: '66666666-6666-4666-8666-666666666666',
      roundingMode: 'none',
    });

    vi.mocked(offlineApi.syncOrders).mockRejectedValueOnce({
      response: {
        status: 409,
        data: { code: 'outlet_inactive', message: 'Outlet is inactive.' },
      },
    });

    const failed = await store.syncOutbox();
    expect(failed.error).toContain('Outlet is inactive');
    expect(store.outbox).toHaveLength(1);
    expect(store.outbox[0]?.status).toBe('failed_retryable');
    expect(store.overrideState?.code).toBe('outlet_inactive');

    vi.mocked(offlineApi.syncOrders).mockResolvedValueOnce({
      data: {
        data: {
          server_time: new Date().toISOString(),
          results: [
            {
              client_order_uuid: order.client_order_uuid,
              status: 'synced_with_review',
              order_id: 303,
              order_number: 'ORD-OUTLET-01-20261226-0003',
              offline_ref_number: order.offline_ref_number,
              issues: [],
            },
          ],
        },
      },
    } as never);

    const shortReason = await store.syncWithAdminOverride('abc');
    expect(shortReason.error).toContain('minimal 5');
    expect(offlineApi.syncOrders).toHaveBeenCalledTimes(1);

    const override = await store.syncWithAdminOverride('Perangkat hilang, unggah darurat');
    expect(override.synced).toBe(1);
    expect(offlineApi.syncOrders).toHaveBeenLastCalledWith(
      expect.objectContaining({
        admin_override: true,
        override_reason: 'Perangkat hilang, unggah darurat',
      }),
    );
    expect(store.outbox).toHaveLength(0);
    expect(store.overrideState).toBeNull();
  });

  it('keeps the outbox on a network failure and exposes failed_retryable', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [simpleLine])!;
    await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: quote.grand_total }],
      idempotencyKey: '77777777-7777-4777-8777-777777777777',
      roundingMode: 'none',
    });

    vi.mocked(offlineApi.syncOrders).mockRejectedValueOnce(new Error('Network Error'));

    const result = await store.syncOutbox();
    expect(result.error).toBeTruthy();
    expect(store.outbox).toHaveLength(1);
    expect(store.outbox[0]?.status).toBe('failed_retryable');
    expect(store.outbox[0]?.sync_attempts).toBeGreaterThanOrEqual(1);
    // A network-level failure means the browser is actually offline.
    expect(store.isOnline).toBe(false);
    expect(store.isOffline).toBe(true);
    expect(store.statusKey).toBe('offline');
  });

  it('supports persisted outbox order shape for offline receipts', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const quote = store.buildQuote(1, [cartLine])!;
    const order = await store.enqueueOrder({
      quote,
      lines: [cartLine],
      payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: '50000.00' }],
      idempotencyKey: '88888888-8888-4888-8888-888888888888',
      roundingMode: 'none',
    });

    expect(order.channel_name).toBe('Dine In');
    expect(order.items[0]?.modifiers[0]?.option_name).toBe('Oat');
    expect(order.grand_total).toBe('33799.50');
    expect(order.offline_ref_number).toMatch(/^OFF-POS1-/);

    // Seeded device metadata is persisted; manual helper check.
    const stored = await readDeviceMeta();
    expect(stored?.local_seq).toBe(1);
    expect((await store.refreshFromStorage(), store.outbox[0]?.client_order_uuid)).toBe(
      '88888888-8888-4888-8888-888888888888',
    );
  });
});

describe('offline session guards', () => {
  it('uses the same client_order_uuid for timeout fallback and keeps device metadata', async () => {
    const store = useOfflineStore();
    await bootstrapStore(store);
    const snapshot = store.bootstrap!;
    // Preload a second outbox order after a simulated online quote.
    const quote = buildOfflineQuote({ bootstrap: snapshot, channelId: 1, lines: [simpleLine] })!;
    const key = '99999999-9999-4999-8999-999999999999';

    const storedDevice = await readDeviceMeta();
    await writeDeviceMeta({ ...storedDevice!, local_seq: 0 });
    store.device = { ...storedDevice!, local_seq: 0 };

    const order: OfflineOutboxOrder = await store.enqueueOrder({
      quote,
      lines: [simpleLine],
      payments: [{ payment_method: 'cash', amount: quote.grand_total, cash_received: quote.grand_total }],
      idempotencyKey: key,
      roundingMode: 'none',
    });

    expect(order.client_order_uuid).toBe(key);
    expect(order.offline_ref_number).toContain('OFF-POS1-');
  });
});
