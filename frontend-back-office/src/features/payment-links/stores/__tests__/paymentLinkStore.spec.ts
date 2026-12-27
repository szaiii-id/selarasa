import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { usePaymentLinkStore } from '../paymentLinkStore';
import { paymentLinkApi } from '@/features/payment-links/api/paymentLinkApi';
import type { PaymentLink } from '@shared/types/payment';

vi.mock('@/features/payment-links/api/paymentLinkApi', () => ({
  paymentLinkApi: {
    getChannels: vi.fn(),
    getLinks: vi.fn(),
    getLink: vi.fn(),
    createLink: vi.fn(),
    cancelLink: vi.fn(),
    reissueLink: vi.fn(),
    getFormProducts: vi.fn(),
    getFormSalesChannels: vi.fn(),
    retryStock: vi.fn(),
    releaseKds: vi.fn(),
  },
}));

const link: PaymentLink = {
  id: 7,
  outlet_id: 1,
  order_id: 21,
  status: 'active',
  amount: '25000.00',
  allowed_channels: ['va'],
  customer_label: 'Budi',
  fulfillment_mode: 'preorder',
  expires_at: '2026-12-28T12:00:00+00:00',
  paid_at: null,
  cancelled_at: null,
  cancel_reason: null,
  created_by: 'u-1',
  cancelled_by: null,
  can_reissue: false,
  can_cancel: true,
  created_at: '2026-12-27T12:00:00+00:00',
  updated_at: '2026-12-27T12:00:00+00:00',
};

describe('paymentLinkStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('loads channels, links and form options for the create form', async () => {
    vi.mocked(paymentLinkApi.getChannels).mockResolvedValue({
      data: {
        data: {
          va: { enabled: true, providers: [{ code: 'bca', label: 'BCA' }] },
          ewallet: { enabled: true, providers: [{ code: 'gopay', label: 'GoPay' }] },
          card_3ds: { enabled: false },
        },
        meta: { enabled_channels: ['va', 'ewallet'] },
      },
    } as never);
    vi.mocked(paymentLinkApi.getLinks).mockResolvedValue({
      data: { data: [link], meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 } },
    } as never);
    vi.mocked(paymentLinkApi.getFormProducts).mockResolvedValue({
      data: { data: [{ id: 1, name: 'Kopi', variants: [{ id: 10, name: 'Regular', sku: 'KOP-REG' }] }] },
    } as never);
    vi.mocked(paymentLinkApi.getFormSalesChannels).mockResolvedValue({
      data: { data: [{ id: 3, code: 'DIRECT', name: 'Direct', is_active: true, outlet_setting: { is_active: true } }] },
    } as never);

    const store = usePaymentLinkStore();
    await expect(store.loadChannels()).resolves.toBe(true);
    await expect(store.loadLinks({ status: 'active' })).resolves.toBe(true);
    await store.loadFormOptions();

    expect(store.enabledChannels).toEqual(['va', 'ewallet']);
    expect(store.links).toHaveLength(1);
    expect(store.formVariants[0]).toMatchObject({ id: 10, product_name: 'Kopi', sku: 'KOP-REG' });
    expect(store.formSalesChannels[0]?.id).toBe(3);
  });

  it('creates, cancels, reissues and retries remote orders with feedback', async () => {
    vi.mocked(paymentLinkApi.createLink).mockResolvedValue({ data: { data: { ...link, token: 'tok', public_url: 'https://pay/1' } } } as never);
    vi.mocked(paymentLinkApi.cancelLink).mockResolvedValue({ data: { data: { ...link, status: 'cancelled' } } } as never);
    vi.mocked(paymentLinkApi.reissueLink).mockResolvedValue({ data: { data: { ...link, id: 8, public_url: 'https://pay/2' } } } as never);
    vi.mocked(paymentLinkApi.getLink).mockResolvedValue({ data: { data: link } } as never);
    vi.mocked(paymentLinkApi.retryStock).mockResolvedValue({ data: { data: {} } } as never);

    const store = usePaymentLinkStore();
    const created = await store.createLink({
      sales_channel_id: 3,
      allowed_channels: ['va'],
      items: [{ variant_id: 10, quantity: 1 }],
    });

    expect(created?.public_url).toBe('https://pay/1');
    expect(store.latestIssuedLink?.id).toBe(7);

    await store.loadLink(7);
    const cancelled = await store.cancelLink(7, 'Customer batal');
    expect(cancelled?.status).toBe('cancelled');
    expect(paymentLinkApi.cancelLink).toHaveBeenCalledWith(7, 'Customer batal');

    const reissued = await store.reissueLink(7, { ttl_minutes: 60 });
    expect(reissued?.id).toBe(8);
    expect(paymentLinkApi.reissueLink).toHaveBeenCalledWith(7, { ttl_minutes: 60 });

    await expect(store.retryStock(21)).resolves.toBe(true);
    expect(paymentLinkApi.retryStock).toHaveBeenCalledWith(21);
  });

  it('maps validation errors and stable remote channel error codes', async () => {
    vi.mocked(paymentLinkApi.createLink).mockRejectedValueOnce({
      response: {
        status: 422,
        data: {
          code: 'channel_disabled',
          message: 'Channel disabled raw',
          errors: { allowed_channels: ['Channel VA nonaktif.'] },
        },
      },
    });

    const store = usePaymentLinkStore();
    const created = await store.createLink({
      sales_channel_id: 3,
      allowed_channels: ['va'],
      items: [{ variant_id: 10, quantity: 1 }],
    });

    expect(created).toBeNull();
    expect(store.errorCode).toBe('channel_disabled');
    expect(store.errorMessage).toBe('Channel pembayaran tersebut sedang dinonaktifkan.');
    expect(store.validationErrors.allowed_channels).toEqual(['Channel VA nonaktif.']);

    vi.mocked(paymentLinkApi.getLink).mockRejectedValueOnce({
      response: { status: 409, data: { code: 'payment_link_already_paid', message: 'raw' } },
    });
    await expect(store.loadLink(7)).resolves.toBeNull();
    expect(store.errorMessage).toBe('Link yang sudah lunas tidak dapat dibatalkan atau diterbitkan ulang.');
  });
});
