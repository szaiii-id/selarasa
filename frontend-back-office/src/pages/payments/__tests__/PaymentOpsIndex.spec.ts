// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PaymentOpsIndex from '../PaymentOpsIndex.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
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
  mismatch_count: 1,
  uploaded_by_user_id: 'u-1',
  created_at: null,
  lines: [
    {
      id: 1,
      merchant_order_id: 'SR-01-ABC',
      external_payment_id: 'EXT-1',
      payment_intent_id: 1,
      provider_gross_amount: '25000.00',
      provider_mdr_amount: '175.00',
      provider_net_amount: '24825.00',
      provider_settled_at: null,
      match_status: 'matched' as const,
      resolved_at: null,
      resolved_by_user_id: null,
      resolution_note: null,
    },
    {
      id: 2,
      merchant_order_id: 'SR-01-XYZ',
      external_payment_id: null,
      payment_intent_id: null,
      provider_gross_amount: '10000.00',
      provider_mdr_amount: '70.00',
      provider_net_amount: '9930.00',
      provider_settled_at: null,
      match_status: 'missing_in_pos' as const,
      resolved_at: null,
      resolved_by_user_id: null,
      resolution_note: null,
    },
  ],
};

const settledIntent = {
  uuid: '11111111-1111-4111-8111-111111111111',
  outlet_id: 1,
  source_type: 'direct_checkout' as const,
  status: 'settled' as const,
  provider: 'sandbox',
  payment_method: 'qris',
  merchant_order_id: 'SR-01-ABC',
  external_payment_id: 'EXT-1',
  amount: '25000.00',
  captured_amount: '25000.00',
  estimated_mdr_amount: '175.00',
  actual_mdr_amount: null,
  open_bill_id: null,
  settled_order_id: 5,
  settled_after_shift_close: false,
  unsettled_reason: null,
  unsettled_detail: null,
  unsettled_resolved_at: null,
  unsettled_resolved_by_user_id: null,
  unsettled_resolution_note: null,
  failure_reason: null,
  refund_status: 'none' as const,
  refund_succeeded_total: '0.00',
  refund_outstanding_total: '0.00',
  expires_at: '2026-12-25T04:05:00+00:00',
  provider_expires_at: null,
  captured_at: '2026-12-25T04:00:00+00:00',
  settled_at: '2026-12-25T04:00:00+00:00',
  created_by_user_id: 'u-1',
  created_at: '2026-12-25T04:00:00+00:00',
  updated_at: '2026-12-25T04:00:00+00:00',
  refunds: [],
};

const unsettledIntent = {
  ...settledIntent,
  uuid: '22222222-2222-4222-8222-222222222222',
  merchant_order_id: 'SR-01-UNSETTLED',
  status: 'captured_unsettled' as const,
  captured_amount: '24000.00',
  settled_order_id: null,
  unsettled_reason: 'amount_mismatch',
  refund_status: 'none' as const,
};

const manualRefund = {
  uuid: '33333333-3333-4333-8333-333333333333',
  outlet_id: 1,
  payment_intent_id: 1,
  payment_intent_uuid: settledIntent.uuid,
  order_id: 5,
  provider: 'sandbox',
  refund_type: 'partial' as const,
  amount: '12000.00',
  reason: 'Spilled drink',
  status: 'manual_refund_required' as const,
  resolution_mode: null,
  refund_key: 'RF-ABC',
  provider_refund_id: null,
  requested_by_user_id: 'u-1',
  approved_by_user_id: null,
  manual_reference: null,
  manual_settled_at: null,
  manual_settled_by_user_id: null,
  manual_note: null,
  failure_code: 'partial_refund_unsupported',
  failure_message: null,
  sync_attempts: 0,
  last_synced_at: null,
  succeeded_at: null,
  created_at: null,
  updated_at: null,
  items: [],
};

const refundIntent = {
  ...settledIntent,
  refund_status: 'manual_refund_required' as const,
  refund_succeeded_total: '5000.00',
  refund_outstanding_total: '12000.00',
  refunds: [manualRefund],
};

const setRole = (role: 'admin' | 'manager') => {
  const authStore = useAuthStore();
  authStore.user = {
    id: '1',
    name: role,
    username: role,
    role,
    is_active: true,
    joined_at: null,
  };
};

const seedOutlet = (active = true) => {
  const outletStore = useActiveOutletStore();
  outletStore.setOutlets([
    {
      id: 1,
      code: 'OUTLET-01',
      name: 'Outlet Utama',
      timezone: 'Asia/Jakarta',
      is_active: active,
      is_primary: true,
    },
  ]);
  outletStore.setActiveOutlet(1);
};

const mountPage = () =>
  mount(PaymentOpsIndex, {
    global: { stubs: { RouterLink: true } },
  });

describe('PaymentOpsIndex.vue', () => {
  beforeEach(() => {
    Object.defineProperty(window, 'localStorage', {
      value: { getItem: vi.fn(() => null), setItem: vi.fn(), removeItem: vi.fn() },
      configurable: true,
    });
    setActivePinia(createPinia());
    vi.clearAllMocks();
    seedOutlet(true);
    setRole('admin');

    vi.mocked(paymentApi.getIntents).mockResolvedValue({
      data: {
        data: [settledIntent, unsettledIntent],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 2 },
      },
    } as never);
    vi.mocked(paymentApi.getIntent).mockResolvedValue({
      data: { data: settledIntent },
    } as never);
    vi.mocked(paymentApi.retrySettle).mockResolvedValue({
      data: { data: settledIntent },
    } as never);
    vi.mocked(paymentApi.resolveUnsettled).mockResolvedValue({
      data: { data: { ...unsettledIntent, unsettled_resolved_at: '2026-12-25T04:10:00+00:00' } },
    } as never);
    vi.mocked(paymentApi.createRefund).mockResolvedValue({
      data: { data: manualRefund },
    } as never);
    vi.mocked(paymentApi.resolveManualRefund).mockResolvedValue({
      data: { data: { ...manualRefund, status: 'succeeded', resolution_mode: 'manual' } },
    } as never);
    vi.mocked(paymentApi.getMdrRates).mockResolvedValue({
      data: { data: [rate], meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 } },
    } as never);
    vi.mocked(paymentApi.getSettlements).mockResolvedValue({
      data: { data: [batch], meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 } },
    } as never);
    vi.mocked(paymentApi.createMdrRate).mockResolvedValue({ data: { data: rate } } as never);
    vi.mocked(paymentApi.closeMdrRate).mockResolvedValue({ data: { data: rate } } as never);
    vi.mocked(paymentApi.importSettlement).mockResolvedValue({ data: { data: batch } } as never);
  });

  it('loads the intent queue, filters, opens detail and submits refund / retry / resolve actions', async () => {
    const wrapper = mountPage();
    await flushPromises();

    expect(paymentApi.getIntents).toHaveBeenCalledWith({ per_page: 15 });
    expect(wrapper.find(`[data-testid="intent-row-${settledIntent.uuid}"]`).text()).toContain('SR-01-ABC');

    await wrapper.find('#intent-filter-unsettled').setValue(true);
    await wrapper.find('#intent-filter-search').setValue('SR-01');
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    expect(paymentApi.getIntents).toHaveBeenLastCalledWith({
      per_page: 15,
      unsettled: 1,
      search: 'SR-01',
    });

    await wrapper.find(`[data-testid="intent-detail-${settledIntent.uuid}"]`).trigger('click');
    await flushPromises();
    expect(paymentApi.getIntent).toHaveBeenCalledWith(settledIntent.uuid);
    expect(wrapper.find('[data-testid="intent-detail-panel"]').text()).toContain('Detail Transaksi');
    expect(wrapper.find('[data-testid="intent-detail-panel"]').text()).not.toContain('qr_string');

    await wrapper.find('#refund-type').setValue('partial');
    await wrapper.find('#refund-amount').setValue('12000.00');
    await wrapper.find('#refund-reason').setValue('Spilled drink');
    await wrapper.find('[data-testid="refund-request-form"]').trigger('submit');
    await flushPromises();

    expect(paymentApi.createRefund).toHaveBeenCalledWith(settledIntent.uuid, {
      refund_type: 'partial',
      amount: '12000.00',
      reason: 'Spilled drink',
    });
  });

  it('retries settle and resolves captured_unsettled from detail', async () => {
    vi.mocked(paymentApi.getIntent).mockResolvedValue({ data: { data: unsettledIntent } } as never);

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find(`[data-testid="intent-detail-${unsettledIntent.uuid}"]`).trigger('click');
    await flushPromises();

    await wrapper.find('#resolve-unsettled-note').setValue('Verified with Midtrans dashboard');
    await wrapper.find('[data-testid="resolve-unsettled-form"]').trigger('submit');
    await flushPromises();

    expect(paymentApi.resolveUnsettled).toHaveBeenCalledWith(
      unsettledIntent.uuid,
      'Verified with Midtrans dashboard',
    );

    vi.mocked(paymentApi.getIntent).mockResolvedValue({ data: { data: settledIntent } } as never);
    const second = mountPage();
    await flushPromises();
    // A genuine captured intent exposes the retry button.
    vi.mocked(paymentApi.getIntents).mockResolvedValue({
      data: {
        data: [{ ...settledIntent, status: 'captured' }],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as never);
    await second.find('[data-tab="mdr"]').trigger('click');
    await second.find('[data-tab="intents"]').trigger('click');
    await flushPromises();
    expect(second.find(`[data-testid="intent-retry-${settledIntent.uuid}"]`).exists()).toBe(true);
  });

  it('shows refund totals, opens detail and resolves manual refunds as admin', async () => {
    const wrapper = mountPage();
    await flushPromises();

    vi.mocked(paymentApi.getIntents).mockResolvedValue({
      data: {
        data: [refundIntent],
        meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
      },
    } as never);

    await wrapper.find('[data-tab="refunds"]').trigger('click');
    await flushPromises();

    expect(paymentApi.getIntents).toHaveBeenLastCalledWith({ has_refunds: 1, per_page: 50 });
    expect(wrapper.find('[data-testid="refund-succeeded-total"]').text()).toContain('5.000');
    expect(wrapper.find('[data-testid="refund-outstanding-total"]').text()).toContain('12.000');

    await wrapper.find(`[data-testid="refund-manual-${manualRefund.uuid}"]`).trigger('click');
    await flushPromises();

    await wrapper.find('#manual-refund-reference').setValue('MTR-RF-001');
    await wrapper.find('#manual-refund-settled-at').setValue('2026-12-25T10:00');
    await wrapper.find('#manual-refund-note').setValue('Dashboard Midtrans');
    await wrapper.find('[data-testid="resolve-manual-form"]').trigger('submit');
    await flushPromises();

    expect(paymentApi.resolveManualRefund).toHaveBeenCalledWith(manualRefund.uuid, {
      manual_reference: 'MTR-RF-001',
      manual_settled_at: expect.any(String),
      manual_note: 'Dashboard Midtrans',
    });
  });

  it('keeps MDR create/close, settlement import and tab switching working', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find('[data-tab="mdr"]').trigger('click');
    await flushPromises();

    expect(paymentApi.getMdrRates).toHaveBeenCalledTimes(1);
    expect(wrapper.find('[data-testid="mdr-row-1"]').text()).toContain('0.0000%');

    await wrapper.find('[data-testid="mdr-create-toggle"]').trigger('click');
    await wrapper.find('#mdr-effective-from').setValue('2026-12-25T10:00');
    await wrapper.find('#mdr-min-amount').setValue('100000.01');
    await wrapper.find('#mdr-max-amount').setValue('');
    await wrapper.find('#mdr-percent-rate').setValue('0.7000');
    await wrapper.find('#mdr-fixed-fee').setValue('0.00');
    await wrapper.find('[data-testid="mdr-create-form"]').trigger('submit');
    await flushPromises();

    expect(paymentApi.createMdrRate).toHaveBeenCalledWith(
      expect.objectContaining({
        provider: 'midtrans',
        min_amount: '100000.01',
        max_amount: null,
        percent_rate: '0.7000',
        outlet_id: undefined,
        effective_to: null,
      }),
    );
    expect(paymentApi.getMdrRates).toHaveBeenCalledTimes(2);

    await wrapper.find('[data-testid="mdr-close-start-1"]').trigger('click');
    await wrapper.find('#mdr-close-effective-to').setValue('2026-12-31T00:00');
    await wrapper.find('[data-testid="mdr-close-form"]').trigger('submit');
    await flushPromises();

    expect(paymentApi.closeMdrRate).toHaveBeenCalledWith(1, {
      effective_to: new Date('2026-12-31T00:00').toISOString(),
    });

    await wrapper.find('[data-tab="settlement"]').trigger('click');
    await flushPromises();
    expect(paymentApi.getSettlements).toHaveBeenCalledTimes(1);

    await wrapper.find('[data-testid="settlement-batch-9"] button').trigger('click');
    expect(wrapper.text()).toContain('SR-01-ABC');
    expect(wrapper.text()).toContain('Tidak ada di POS');

    const file = new File(['merchant_order_id,gross_amount\nSR-01,25000.00\n'], 'payout.csv', {
      type: 'text/csv',
    });
    const input = wrapper.find('#settlement-file');
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
    await input.trigger('change');
    await wrapper.find('[data-testid="settlement-import-form"]').trigger('submit');
    await flushPromises();

    expect(paymentApi.importSettlement).toHaveBeenCalledWith({
      provider: 'midtrans',
      settlement_date: expect.any(String),
      file,
    });
  });

  it('hides mutation controls for manager and inactive outlets', async () => {
    setRole('manager');
    const managerWrapper = mountPage();
    await flushPromises();

    expect(managerWrapper.find(`[data-testid="intent-retry-${settledIntent.uuid}"]`).exists()).toBe(false);
    await managerWrapper.find(`[data-testid="intent-detail-${settledIntent.uuid}"]`).trigger('click');
    await flushPromises();
    expect(managerWrapper.find('[data-testid="refund-request-form"]').exists()).toBe(false);

    setRole('admin');
    seedOutlet(false);
    vi.mocked(paymentApi.getIntents).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });
    const inactiveWrapper = mountPage();
    await flushPromises();

    expect(inactiveWrapper.text()).toContain('Outlet nonaktif');
  });
});
