// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { computed } from 'vue';
import CloseShift from '@/features/shift/components/CloseShift.vue';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { paymentIntentApi } from '@/features/payment/api/paymentIntentApi';
import type { PendingShiftPaymentIntent } from '@shared/types/payment';

vi.mock('@/features/shift/stores/shiftStore', () => ({
  useShiftStore: vi.fn(),
}));

vi.mock('@/features/payment/api/paymentIntentApi', () => ({
  paymentIntentApi: {
    refresh: vi.fn(),
    cancel: vi.fn(),
  },
}));

vi.mock('@/shared/components/common/AlertBanner.vue', () => ({
  default: {
    props: ['message', 'type'],
    template: '<div class="alert-banner">{{ message }}</div>',
  },
}));

vi.mock('@/features/shift/composables/useCurrencyInput', () => ({
  useCurrencyInput: vi.fn(() => computed({
    get: () => '',
    set: () => undefined,
  })),
}));

type MockShiftStore = {
  errorMessage: string | null;
  errorCode: string | null;
  validationErrors: Record<string, string[]>;
  isLoading: boolean;
  lastZReport: unknown;
  currentShift: { version: number; open_bills_count: number } | null;
  pendingPaymentIntents: PendingShiftPaymentIntent[];
  clearErrors: ReturnType<typeof vi.fn>;
  closeShift: ReturnType<typeof vi.fn>;
  submitClosingNote: ReturnType<typeof vi.fn>;
};

let shiftStore: MockShiftStore;

beforeEach(() => {
  vi.clearAllMocks();
  shiftStore = {
    errorMessage: 'The shift still has pending payment intents.',
    errorCode: 'pending_payment_intents',
    validationErrors: {},
    isLoading: false,
    lastZReport: null,
    currentShift: { version: 0, open_bills_count: 0 },
    pendingPaymentIntents: [
      {
        uuid: '11111111-1111-4111-8111-111111111111',
        status: 'pending',
        amount: '25000.00',
        captured_amount: null,
        merchant_order_id: 'SR-OUTLET-01-ABC',
        expires_at: new Date().toISOString(),
      },
    ],
    clearErrors: vi.fn(),
    closeShift: vi.fn(),
    submitClosingNote: vi.fn(),
  };

  vi.mocked(useShiftStore).mockReturnValue(shiftStore as unknown as ReturnType<typeof useShiftStore>);
});

const mountCloseShift = () => mount(CloseShift, {
  props: { isOpen: true },
  global: { stubs: { Teleport: true } },
});

describe('CloseShift pending payment intents', () => {
  it('lists pending intents and checks status from the provider', async () => {
    vi.mocked(paymentIntentApi.refresh).mockResolvedValue({
      data: {
        data: {
          uuid: '11111111-1111-4111-8111-111111111111',
          status: 'expired',
          amount: '25000.00',
          captured_amount: null,
          merchant_order_id: 'SR-OUTLET-01-ABC',
          expires_at: new Date().toISOString(),
        },
      },
    } as never);

    const wrapper = mountCloseShift();
    await flushPromises();

    expect(wrapper.find('[data-testid="pending-payment-intents"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="pending-payment-intent"]').text()).toContain('Rp 25.000');

    await wrapper.find('[data-testid="pending-intent-check"]').trigger('click');
    await flushPromises();

    expect(paymentIntentApi.refresh).toHaveBeenCalledWith('11111111-1111-4111-8111-111111111111');
    expect(shiftStore.pendingPaymentIntents).toHaveLength(0);
    expect(wrapper.find('[data-testid="pending-intent-message"]').text()).toContain('expired');
  });

  it('cancels a pending intent from the close-shift guard', async () => {
    vi.mocked(paymentIntentApi.cancel).mockResolvedValue({
      data: {
        data: {
          uuid: '11111111-1111-4111-8111-111111111111',
          status: 'cancelled',
          amount: '25000.00',
          captured_amount: null,
          merchant_order_id: 'SR-OUTLET-01-ABC',
          expires_at: new Date().toISOString(),
        },
      },
    } as never);

    const wrapper = mountCloseShift();
    await flushPromises();

    await wrapper.find('[data-testid="pending-intent-cancel"]').trigger('click');
    await flushPromises();

    expect(paymentIntentApi.cancel).toHaveBeenCalledWith('11111111-1111-4111-8111-111111111111');
    expect(shiftStore.pendingPaymentIntents).toHaveLength(0);
    expect(wrapper.find('[data-testid="pending-intent-message"]').text()).toContain('dibatalkan');
  });
});
