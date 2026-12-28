import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { usePublicSelfOrderStore } from '../publicSelfOrderStore';
import { publicSelfOrderApi } from '@/features/self-order/api/publicSelfOrderApi';
import type {
  SelfOrderMenu,
  SelfOrderRequest,
  SelfOrderSubmitData,
} from '@/features/self-order/types/selfOrder';

vi.mock('@/features/self-order/api/publicSelfOrderApi', () => ({
  publicSelfOrderApi: {
    getMenu: vi.fn(),
    quote: vi.fn(),
    submit: vi.fn(),
    getRequest: vi.fn(),
    cancelRequest: vi.fn(),
  },
}));

const menu: SelfOrderMenu = {
  outlet: { display_name: 'Outlet Utama' },
  table_label: 'Meja A01',
  is_accepting_orders: true,
  unavailable_reason: null,
  categories: [{ slug: 'makanan', name: 'Makanan' }],
  products: [],
  pricing: {
    tax_percent: '0.00',
    service_charge_percent: '0.00',
    tax_inclusive: false,
    service_charge_taxable: false,
  },
};

const request: SelfOrderRequest = {
  request_code: 'SO-20261228-000001',
  status: 'pending_confirmation',
  table_label: 'Meja A01',
  guest_name: 'Budi',
  order_note: null,
  subtotal: '25000.00',
  service_charge_amount: '0.00',
  tax_amount: '0.00',
  estimated_total: '25000.00',
  expires_at: '2026-12-28T12:00:00+00:00',
  open_bill_round_no: null,
  reject_reason: null,
  items: [],
};

const submitData: SelfOrderSubmitData = {
  request,
  tracking_token: 'tracking-token',
  replayed: false,
};

const sessionValues = new Map<string, string>();
const sessionShim = {
  getItem: (key: string) => sessionValues.get(key) ?? null,
  setItem: (key: string, value: string) => {
    sessionValues.set(key, value);
  },
  removeItem: (key: string) => {
    sessionValues.delete(key);
  },
  clear: () => {
    sessionValues.clear();
  },
};
const localValues = new Map<string, string>();
const localShim = {
  getItem: (key: string) => localValues.get(key) ?? null,
  setItem: (key: string, value: string) => {
    localValues.set(key, value);
  },
  removeItem: (key: string) => {
    localValues.delete(key);
  },
  clear: () => {
    localValues.clear();
  },
};

describe('publicSelfOrderStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    sessionValues.clear();
    localValues.clear();
    Object.defineProperty(window, 'sessionStorage', { value: sessionShim, configurable: true });
    Object.defineProperty(window, 'localStorage', { value: localShim, configurable: true });
    vi.clearAllMocks();
  });

  it('loads the menu and maps invalid/disabled errors to Indonesian copy', async () => {
    vi.mocked(publicSelfOrderApi.getMenu).mockResolvedValue({ data: { data: menu } } as never);

    const store = usePublicSelfOrderStore();
    await expect(store.loadMenu('qr-token')).resolves.toBe(true);

    expect(publicSelfOrderApi.getMenu).toHaveBeenCalledWith('qr-token');
    expect(store.menu?.table_label).toBe('Meja A01');

    vi.mocked(publicSelfOrderApi.getMenu).mockRejectedValueOnce({
      response: { status: 404, data: { code: 'table_qr_not_found', message: 'raw' } },
    });
    await expect(store.loadMenu('old-token')).resolves.toBe(false);
    expect(store.loadErrorCode).toBe('table_qr_not_found');
    expect(store.loadError).toBe('QR meja tidak valid atau sudah tidak berlaku.');
  });

  it('loads a server quote and maps quote failures', async () => {
    vi.mocked(publicSelfOrderApi.quote).mockResolvedValue({
      data: {
        data: {
          pricing: {
            subtotal: '25000.00',
            service_charge_amount: '0.00',
            tax_amount: '0.00',
            estimated_total: '25000.00',
          },
          items: [],
        },
      },
    } as never);

    const store = usePublicSelfOrderStore();
    await expect(
      store.loadQuote('qr-token', {
        guest_name: null,
        order_note: null,
        items: [{ product_ref: 'p', variant_ref: 'v', qty: 1, modifiers: [], item_note: null }],
      }),
    ).resolves.toBe(true);
    expect(store.quote?.estimated_total).toBe('25000.00');

    vi.mocked(publicSelfOrderApi.quote).mockRejectedValueOnce({
      response: { status: 422, data: { code: 'item_unavailable', message: 'raw' } },
    });
    await expect(
      store.loadQuote('qr-token', { guest_name: null, order_note: null, items: [] }),
    ).resolves.toBe(false);
    expect(store.quote).toBeNull();
    expect(store.quoteError).toBe('Ada item yang sedang tidak tersedia. Silakan perbarui pesanan.');
  });

  it('submits with an idempotency key, persists the tracking token only in sessionStorage and supports status/cancel', async () => {
    vi.mocked(publicSelfOrderApi.submit).mockResolvedValue({ data: { data: submitData } } as never);

    const store = usePublicSelfOrderStore();
    await expect(
      store.submit(
        'qr-token',
        {
          guest_name: 'Budi',
          order_note: null,
          expected_total: '25000.00',
          items: [{ product_ref: 'p', variant_ref: 'v', qty: 1, modifiers: [], item_note: null }],
        },
        'key-1',
      ),
    ).resolves.toBe(true);

    expect(publicSelfOrderApi.submit).toHaveBeenCalledWith(
      'qr-token',
      expect.objectContaining({ expected_total: '25000.00' }),
      'key-1',
    );
    expect(store.request?.request_code).toBe('SO-20261228-000001');
    expect(store.trackingToken).toBe('tracking-token');
    expect(window.sessionStorage.getItem('selarasa.self-order.tracking.qr-token')).toBe('tracking-token');
    expect(window.localStorage.getItem('selarasa.self-order.tracking.qr-token')).toBeNull();

    vi.mocked(publicSelfOrderApi.getRequest).mockResolvedValue({
      data: { data: { ...request, status: 'confirmed', open_bill_round_no: 1 } },
    } as never);
    await expect(store.refreshRequest('qr-token')).resolves.toBe(true);
    expect(publicSelfOrderApi.getRequest).toHaveBeenCalledWith('qr-token', 'tracking-token');
    expect(store.request?.status).toBe('confirmed');

    vi.mocked(publicSelfOrderApi.cancelRequest).mockResolvedValue({
      data: { data: { ...request, status: 'cancelled' } },
    } as never);
    await expect(store.cancelRequest('qr-token')).resolves.toBe(true);
    expect(publicSelfOrderApi.cancelRequest).toHaveBeenCalledWith('qr-token', 'tracking-token');
    expect(store.request?.status).toBe('cancelled');
  });

  it('maps price_changed with the latest server total and keeps the request absent', async () => {
    vi.mocked(publicSelfOrderApi.submit).mockRejectedValueOnce({
      response: {
        status: 409,
        data: {
          code: 'price_changed',
          message: 'raw',
          pricing: { estimated_total: '30000.00' },
        },
      },
    });

    const store = usePublicSelfOrderStore();
    await expect(
      store.submit(
        'qr-token',
        { guest_name: null, order_note: null, expected_total: '25000.00', items: [] },
        'key-1',
      ),
    ).resolves.toBe(false);
    expect(store.errorCode).toBe('price_changed');
    expect(store.errorMessage).toContain('30.000');
    expect(store.request).toBeNull();
  });

  it('forgets a tracking token when the server reports it missing', async () => {
    window.sessionStorage.setItem('selarasa.self-order.tracking.qr-token', 'stale');
    vi.mocked(publicSelfOrderApi.getRequest).mockRejectedValueOnce({
      response: { status: 404, data: { code: 'self_order_request_not_found' } },
    });

    const store = usePublicSelfOrderStore();
    await expect(store.refreshRequest('qr-token')).resolves.toBe(false);
    expect(store.request).toBeNull();
    expect(window.sessionStorage.getItem('selarasa.self-order.tracking.qr-token')).toBeNull();
  });

  it('keeps tracking in memory when sessionStorage is blocked by the browser', async () => {
    Object.defineProperty(window, 'sessionStorage', {
      get: () => {
        throw new Error('storage blocked');
      },
      configurable: true,
    });
    vi.mocked(publicSelfOrderApi.submit).mockResolvedValue({ data: { data: submitData } } as never);

    const store = usePublicSelfOrderStore();
    await expect(
      store.submit(
        'qr-token',
        { guest_name: null, order_note: null, expected_total: '25000.00', items: [] },
        'key-1',
      ),
    ).resolves.toBe(true);

    expect(store.trackingToken).toBe('tracking-token');
    expect(window.localStorage.getItem('selarasa.self-order.tracking.qr-token')).toBeNull();
  });
});
