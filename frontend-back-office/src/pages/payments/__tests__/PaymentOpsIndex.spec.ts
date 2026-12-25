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

  it('loads MDR rates on mount and lets admin create and close a rate', async () => {
    const wrapper = mountPage();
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
  });

  it('switches to settlement reconciliation, expands lines and imports a CSV', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find('[data-tab="settlement"]').trigger('click');
    await flushPromises();

    expect(paymentApi.getSettlements).toHaveBeenCalledTimes(1);
    expect(wrapper.find('[data-testid="settlement-batch-9"]').text()).toContain('1 selisih');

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
    expect(paymentApi.getSettlements).toHaveBeenCalledTimes(2);
  });

  it('hides mutation controls for manager and inactive outlets and shows errors', async () => {
    setRole('manager');
    const managerWrapper = mountPage();
    await flushPromises();

    expect(managerWrapper.find('[data-testid="mdr-create-toggle"]').exists()).toBe(false);
    expect(managerWrapper.find('[data-testid="mdr-close-start-1"]').exists()).toBe(false);

    setRole('admin');
    seedOutlet(false);
    vi.mocked(paymentApi.getMdrRates).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });
    const inactiveWrapper = mountPage();
    await flushPromises();

    expect(inactiveWrapper.find('[data-testid="mdr-create-toggle"]').exists()).toBe(false);
    expect(inactiveWrapper.text()).toContain('Outlet nonaktif');
  });
});
