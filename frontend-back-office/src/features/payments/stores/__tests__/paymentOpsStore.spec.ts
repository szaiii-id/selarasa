import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { usePaymentOpsStore } from '../paymentOpsStore';
import { paymentApi } from '@/features/payments/api/paymentApi';

vi.mock('@/features/payments/api/paymentApi', () => ({
  paymentApi: {
    getMdrRates: vi.fn(),
    createMdrRate: vi.fn(),
    updateMdrRate: vi.fn(),
    closeMdrRate: vi.fn(),
    getSettlements: vi.fn(),
    importSettlement: vi.fn(),
    getIntents: vi.fn(),
    getIntent: vi.fn(),
    retrySettle: vi.fn(),
    resolveUnsettled: vi.fn(),
    createRefund: vi.fn(),
    resolveManualRefund: vi.fn(),
  },
}));

const rate = {
  id: 1,
  outlet_id: 1,
  provider: 'midtrans' as const,
  payment_method: 'qris' as const,
  min_amount: '0.00',
  max_amount: '100000.00',
  percent_rate: '0.0000',
  fixed_fee: '0.00',
  fee_bearer: 'merchant' as const,
  effective_from: '2026-12-01T00:00:00+00:00',
  effective_to: null,
  created_by_user_id: 'u-1',
  notes: null,
  created_at: null,
  updated_at: null,
};

const batch = {
  id: 9,
  outlet_id: 1,
  provider: 'sandbox' as const,
  settlement_date: '2026-12-25',
  source_filename: 'payout.csv',
  file_sha256: 'a'.repeat(64),
  provider_gross_total: '25000.00',
  provider_mdr_total: '175.00',
  provider_net_total: '24825.00',
  matched_count: 1,
  mismatch_count: 0,
  uploaded_by_user_id: 'u-1',
  created_at: null,
  lines: [],
};

describe('paymentOpsStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('loads MDR rates and settlements with metadata', async () => {
    vi.mocked(paymentApi.getMdrRates).mockResolvedValue({
      data: {
        data: [rate],
        meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
      },
    } as never);
    vi.mocked(paymentApi.getSettlements).mockResolvedValue({
      data: {
        data: [batch],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as never);

    const store = usePaymentOpsStore();
    await expect(store.loadMdrRates({ provider: 'midtrans' })).resolves.toBe(true);
    expect(paymentApi.getMdrRates).toHaveBeenCalledWith({ provider: 'midtrans' });
    expect(store.mdrRates).toHaveLength(1);
    expect(store.mdrMeta.total).toBe(1);

    await expect(store.loadSettlements({ provider: 'sandbox' })).resolves.toBe(true);
    expect(store.settlements[0].id).toBe(9);
    expect(store.settlementMeta.total).toBe(1);
  });

  it('creates and closes rates and imports settlement files', async () => {
    vi.mocked(paymentApi.createMdrRate).mockResolvedValue({ data: { data: rate } } as never);
    vi.mocked(paymentApi.closeMdrRate).mockResolvedValue({ data: { data: rate } } as never);
    vi.mocked(paymentApi.importSettlement).mockResolvedValue({ data: { data: batch } } as never);

    const store = usePaymentOpsStore();
    await expect(
      store.createMdrRate({
        provider: 'midtrans',
        min_amount: '0.00',
        max_amount: null,
        percent_rate: '0.7000',
        fixed_fee: '0.00',
        effective_from: '2026-12-25T00:00:00.000Z',
      }),
    ).resolves.toBe(true);
    expect(paymentApi.createMdrRate).toHaveBeenCalledWith(
      expect.objectContaining({ provider: 'midtrans', percent_rate: '0.7000' }),
    );

    await expect(store.closeMdrRate(1, '2026-12-31T00:00:00.000Z')).resolves.toBe(true);
    expect(paymentApi.closeMdrRate).toHaveBeenCalledWith(1, {
      effective_to: '2026-12-31T00:00:00.000Z',
    });

    const file = new File(['merchant_order_id,gross_amount\n'], 'payout.csv', {
      type: 'text/csv',
    });
    await expect(
      store.importSettlement({ provider: 'sandbox', settlement_date: '2026-12-25', file }),
    ).resolves.toBe(true);
    expect(paymentApi.importSettlement).toHaveBeenCalledWith({
      provider: 'sandbox',
      settlement_date: '2026-12-25',
      file,
    });
  });

  it('maps validation, inactive outlet and generic errors', async () => {
    const store = usePaymentOpsStore();

    vi.mocked(paymentApi.createMdrRate).mockRejectedValueOnce({
      response: {
        status: 422,
        data: {
          code: 'mdr_rate_overlap',
          message: 'The MDR rate overlaps.',
          errors: { min_amount: ['Overlaps existing tier.'] },
        },
      },
    });
    await expect(
      store.createMdrRate({
        provider: 'midtrans',
        min_amount: '0.00',
        percent_rate: '0.7000',
        fixed_fee: '0.00',
        effective_from: '2026-12-25T00:00:00.000Z',
      }),
    ).resolves.toBe(false);
    expect(store.validationErrors.min_amount).toEqual(['Overlaps existing tier.']);
    expect(store.errorMessage).toBe('The MDR rate overlaps.');

    vi.mocked(paymentApi.importSettlement).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });
    const file = new File(['x'], 'x.csv');
    await expect(
      store.importSettlement({ provider: 'midtrans', settlement_date: '2026-12-25', file }),
    ).resolves.toBe(false);
    expect(store.errorMessage).toContain('Outlet nonaktif');

    vi.mocked(paymentApi.getSettlements).mockRejectedValueOnce(new Error('Network down'));
    await expect(store.loadSettlements()).resolves.toBe(false);
    expect(store.errorMessage).toBe('Network down');
  });

  it('loads intents, retries settle, creates refunds and resolves manual or unsettled rows', async () => {
    const intent = {
      uuid: 'i-1',
      outlet_id: 1,
      source_type: 'direct_checkout',
      status: 'captured',
      provider: 'sandbox',
      payment_method: 'qris',
      merchant_order_id: 'SR-1',
      external_payment_id: 'EXT-1',
      amount: '25000.00',
      captured_amount: '25000.00',
      estimated_mdr_amount: null,
      actual_mdr_amount: null,
      open_bill_id: null,
      settled_order_id: null,
      settled_after_shift_close: false,
      unsettled_reason: null,
      unsettled_detail: null,
      unsettled_resolved_at: null,
      unsettled_resolved_by_user_id: null,
      unsettled_resolution_note: null,
      failure_reason: null,
      refund_status: 'none',
      refund_succeeded_total: '0.00',
      refund_outstanding_total: '0.00',
      expires_at: null,
      provider_expires_at: null,
      captured_at: null,
      settled_at: null,
      created_by_user_id: 'u-1',
      created_at: null,
      updated_at: null,
      refunds: [],
    };
    const refund = {
      uuid: 'rf-1',
      outlet_id: 1,
      payment_intent_id: 1,
      order_id: 5,
      provider: 'sandbox',
      refund_type: 'partial',
      amount: '12000.00',
      reason: 'Spilled',
      status: 'manual_refund_required',
      resolution_mode: null,
      refund_key: 'RF-1',
      provider_refund_id: null,
      requested_by_user_id: 'u-1',
      approved_by_user_id: null,
      manual_reference: null,
      manual_settled_at: null,
      manual_settled_by_user_id: null,
      manual_note: null,
      failure_code: null,
      failure_message: null,
      sync_attempts: 0,
      last_synced_at: null,
      succeeded_at: null,
      created_at: null,
      updated_at: null,
    };

    vi.mocked(paymentApi.getIntents).mockResolvedValue({
      data: { data: [intent], meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 } },
    } as never);
    vi.mocked(paymentApi.getIntent).mockResolvedValue({ data: { data: intent } } as never);
    vi.mocked(paymentApi.retrySettle).mockResolvedValue({
      data: { data: { ...intent, status: 'settled' } },
    } as never);
    vi.mocked(paymentApi.resolveUnsettled).mockResolvedValue({
      data: { data: { ...intent, status: 'captured_unsettled', unsettled_resolved_at: '2026-12-25T04:10:00+00:00' } },
    } as never);
    vi.mocked(paymentApi.createRefund).mockResolvedValue({ data: { data: refund } } as never);
    vi.mocked(paymentApi.resolveManualRefund).mockResolvedValue({
      data: { data: { ...refund, status: 'succeeded', resolution_mode: 'manual' } },
    } as never);

    const store = usePaymentOpsStore();

    await expect(store.loadIntents({ unsettled: 1 })).resolves.toBe(true);
    expect(store.intents).toHaveLength(1);
    expect(store.intentMeta.total).toBe(1);

    await expect(store.loadIntent('i-1')).resolves.toBe(true);
    expect(store.selectedIntent?.uuid).toBe('i-1');

    await expect(store.retrySettle('i-1')).resolves.toBe(true);
    expect(store.selectedIntent?.status).toBe('settled');

    await expect(
      store.resolveUnsettled('i-1', 'Manual note'),
    ).resolves.toBe(true);
    expect(paymentApi.resolveUnsettled).toHaveBeenCalledWith('i-1', 'Manual note');

    const created = await store.createRefund('i-1', {
      refund_type: 'partial',
      amount: '12000.00',
      reason: 'Spilled',
    });
    expect(created?.uuid).toBe('rf-1');

    await expect(
      store.resolveManualRefund('rf-1', {
        manual_reference: 'MTR-1',
        manual_settled_at: '2026-12-25T10:00:00.000Z',
      }),
    ).resolves.toBe(true);
    expect(paymentApi.resolveManualRefund).toHaveBeenCalledWith('rf-1', {
      manual_reference: 'MTR-1',
      manual_settled_at: '2026-12-25T10:00:00.000Z',
    });
  });
});
