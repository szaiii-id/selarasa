// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '@/shared/api/axios';
import { paymentIntentApi } from '@/features/payment/api/paymentIntentApi';
import type { CreateDirectPaymentIntentPayload } from '@shared/types/payment';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}));

describe('paymentIntentApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('creates an intent with the Idempotency-Key header', async () => {
    const payload: CreateDirectPaymentIntentPayload = {
      source_type: 'direct_checkout',
      sales_channel_id: 1,
      expected_grand_total: '25000.00',
      items: [{ variant_id: 10, quantity: 1, selected_option_ids: [5] }],
    };

    await paymentIntentApi.create(payload, 'key-1');

    expect(api.post).toHaveBeenCalledWith('/pos/payment-intents', payload, {
      headers: { 'Idempotency-Key': 'key-1' },
    });
  });

  it('calls show, refresh and cancel endpoints scoped by uuid', async () => {
    await paymentIntentApi.show('uuid-1');
    await paymentIntentApi.refresh('uuid-1');
    await paymentIntentApi.cancel('uuid-1');

    expect(api.get).toHaveBeenCalledWith('/pos/payment-intents/uuid-1');
    expect(api.post).toHaveBeenCalledWith('/pos/payment-intents/uuid-1/refresh');
    expect(api.post).toHaveBeenCalledWith('/pos/payment-intents/uuid-1/cancel');
  });
});
