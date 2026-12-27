import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { usePublicPayStore } from '../publicPayStore';
import { publicPayApi } from '@/features/public-pay/api/publicPayApi';
import type { PublicPaymentIntent, PublicPaymentLink } from '@shared/types/payment';

vi.mock('@/features/public-pay/api/publicPayApi', () => ({
  publicPayApi: {
    getLink: vi.fn(),
    initiateIntent: vi.fn(),
    getIntent: vi.fn(),
    refreshIntent: vi.fn(),
    cancelIntent: vi.fn(),
  },
}));

const link: PublicPaymentLink = {
  status: 'active',
  amount: '25000.00',
  customer_label: 'Budi',
  fulfillment_mode: 'preorder',
  expires_at: '2026-12-27T12:00:00+00:00',
  paid_at: null,
  allowed_channels: ['va', 'ewallet'],
  channels: [
    { method: 'va', providers: [{ code: 'bca', label: 'BCA' }] },
    { method: 'ewallet', providers: [{ code: 'gopay', label: 'GoPay' }] },
  ],
  outlet: { name: 'Outlet Demo' },
  order: { order_number: 'ORD-1', status: 'awaiting_remote_payment' },
  active_intent: null,
};

const pendingIntent: PublicPaymentIntent = {
  uuid: 'intent-1',
  status: 'pending',
  payment_method: 'va',
  channel_provider: 'bca',
  provider: 'sandbox',
  amount: '25000.00',
  captured_amount: null,
  expires_at: '2026-12-27T12:00:00+00:00',
  provider_expires_at: '2026-12-27T12:00:00+00:00',
  fraud_status: null,
  failure_reason: null,
  instruction_payload: { bank: 'bca', va_number: '1234567890' },
  masked_card: null,
  card_type: null,
  card_bank: null,
  approval_code: null,
  settled_order_id: null,
  created_at: null,
  updated_at: null,
};

describe('publicPayStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('loads the public link and hydrates an active intent', async () => {
    vi.mocked(publicPayApi.getLink).mockResolvedValue({
      data: { data: { ...link, active_intent: pendingIntent } },
    } as never);

    const store = usePublicPayStore();
    await expect(store.loadLink('token-1')).resolves.toBe(true);

    expect(publicPayApi.getLink).toHaveBeenCalledWith('token-1');
    expect(store.link?.amount).toBe('25000.00');
    expect(store.activeIntent?.uuid).toBe('intent-1');
  });

  it('initiates a channel with an idempotency key and refreshes to paid', async () => {
    vi.mocked(publicPayApi.getLink).mockResolvedValue({ data: { data: link } } as never);
    vi.mocked(publicPayApi.initiateIntent).mockResolvedValue({
      data: { data: pendingIntent },
    } as never);

    const store = usePublicPayStore();
    await store.loadLink('token-1');
    await expect(store.startChannel('token-1', 'va', 'bca', 'key-1')).resolves.toBe(true);

    expect(publicPayApi.initiateIntent).toHaveBeenCalledWith(
      'token-1',
      { channel: 'va', provider: 'bca' },
      'key-1',
    );
    expect(store.activeIntent?.status).toBe('pending');

    vi.mocked(publicPayApi.refreshIntent).mockResolvedValue({
      data: { data: { ...pendingIntent, status: 'settled' } },
    } as never);
    vi.mocked(publicPayApi.getLink).mockResolvedValue({
      data: { data: { ...link, status: 'paid', paid_at: '2026-12-27T11:00:00+00:00', active_intent: null } },
    } as never);

    await expect(store.refreshActiveIntent('token-1')).resolves.toBe(true);

    expect(publicPayApi.refreshIntent).toHaveBeenCalledWith('token-1', 'intent-1');
    expect(store.link?.status).toBe('paid');
    expect(store.activeIntent).toBeNull();
  });

  it('cancels an intent and maps stable backend error codes', async () => {
    vi.mocked(publicPayApi.getLink).mockResolvedValue({
      data: { data: { ...link, active_intent: pendingIntent } },
    } as never);
    vi.mocked(publicPayApi.cancelIntent).mockResolvedValue({
      data: { data: { ...pendingIntent, status: 'cancelled' } },
    } as never);

    const store = usePublicPayStore();
    await store.loadLink('token-1');
    await expect(store.cancelActiveIntent('token-1')).resolves.toBe(true);
    expect(store.activeIntent?.status).toBe('cancelled');

    vi.mocked(publicPayApi.getLink).mockRejectedValueOnce({
      response: { status: 409, data: { code: 'link_not_active', message: 'raw' } },
    });
    await expect(store.loadLink('token-1')).resolves.toBe(false);
    expect(store.errorCode).toBe('link_not_active');
    expect(store.errorMessage).toBe('Link pembayaran sudah tidak aktif.');
  });
});
