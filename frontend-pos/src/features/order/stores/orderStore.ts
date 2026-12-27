import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { orderApi } from '@/features/order/api/orderApi';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { isApiError } from '@shared/utils/getErrorMessage';
import { toOrderError } from '@shared/utils/orderError';
import type { CashRoundingMode } from '@shared/utils/paymentRounding';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { OfflineOutboxOrder } from '@/features/offline/types';
import type {
  CancelPaymentSessionPayload,
  CheckoutPaymentLine,
  OrderCheckoutRequest,
  OrderError,
  OrderHistoryFilters,
  OrderPaymentLegPayload,
  OrderQuote,
  PosOrder,
  PosOrderSummary,
} from '@shared/types/order';

interface HistoryMeta {
  current_page: number;
  last_page: number;
  total: number;
}

/** Cart line snapshot sent to quote, kept to rebuild the checkout payload. */
export interface QuotedCartItem {
  variant_id: number;
  quantity: number;
  selected_option_ids: number[];
}

const isNetworkFailure = (error: unknown): boolean => {
  if (isApiError(error)) {
    const status = error.response?.status;
    const code = error.code ?? '';
    return status === undefined || code === 'ECONNABORTED' || code === 'ERR_NETWORK';
  }

  return true;
};

/**
 * POS order state: server quote for the payment drawer, checkout submission,
 * and the open shift's order history.
 *
 * When offline (or when a quote/checkout request dies on the network) the
 * store falls back to the cached bootstrap snapshot and queues a bounded
 * append-only outbox order in IndexedDB.
 */
export const useOrderStore = defineStore('order', () => {
  const offline = useOfflineStore();
  const quote = ref<OrderQuote | null>(null);
  const quotedItems = ref<QuotedCartItem[]>([]);
  const isQuoting = ref(false);
  const isSubmitting = ref(false);
  const error = ref<OrderError | null>(null);
  const lastOrder = ref<PosOrder | null>(null);
  const lastOfflineOrder = ref<OfflineOutboxOrder | null>(null);
  const lastNetworkFailure = ref(false);
  const lastOpenDrawer = ref(false);

  const history = ref<PosOrderSummary[]>([]);
  const historyMeta = ref<HistoryMeta | null>(null);
  const isHistoryLoading = ref(false);

  const partiallyPaidOrders = ref<PosOrder[]>([]);
  const isPartialLoading = ref(false);
  const isPaymentLegSubmitting = ref(false);

  const hasQuote = computed(() => quote.value !== null);
  const isOfflineQuote = computed(() => quote.value?.offline === true);

  const clearError = (): void => {
    error.value = null;
    lastNetworkFailure.value = false;
  };

  const resetCheckout = (): void => {
    quote.value = null;
    quotedItems.value = [];
    error.value = null;
    lastNetworkFailure.value = false;
  };

  const buildItems = (lines: CartLine[]): QuotedCartItem[] =>
    lines.map((line) => ({
      variant_id: line.variantId,
      quantity: line.qty,
      selected_option_ids: [...line.optionIds],
    }));

  const loadOfflineQuote = (channelId: number, lines: CartLine[]): boolean => {
    const offlineQuote = offline.buildQuote(channelId, lines);
    if (offlineQuote === null) {
      error.value = {
        code: 'unknown',
        status: null,
        message: 'Mode offline belum siap. Sinkronkan perangkat saat online terlebih dahulu.',
      };
      return false;
    }

    quote.value = offlineQuote;
    quotedItems.value = buildItems(lines);
    return true;
  };

  const loadQuote = async (channelId: number, lines: CartLine[]): Promise<boolean> => {
    if (lines.length === 0) return false;

    isQuoting.value = true;
    error.value = null;
    lastNetworkFailure.value = false;
    quote.value = null;
    quotedItems.value = [];

    if (offline.isOffline) {
      const loaded = loadOfflineQuote(channelId, lines);
      isQuoting.value = false;
      return loaded;
    }

    try {
      const response = await orderApi.quote({
        channel_id: channelId,
        items: buildItems(lines),
      });
      quote.value = response.data.data as OrderQuote;
      quotedItems.value = buildItems(lines);

      return true;
    } catch (caught: unknown) {
      if (isNetworkFailure(caught) && loadOfflineQuote(channelId, lines)) {
        return true;
      }

      error.value = toOrderError(caught);
      return false;
    } finally {
      isQuoting.value = false;
    }
  };

  const checkout = async (
    payments: CheckoutPaymentLine[],
    idempotencyKey: string,
    expectedRoundingMode: string | null = null,
  ): Promise<PosOrder | null> => {
    if (quote.value === null || quote.value.offline === true) return null;

    isSubmitting.value = true;
    error.value = null;
    lastNetworkFailure.value = false;

    const payload: OrderCheckoutRequest = {
      channel_id: quote.value.channel.id,
      expected_channel_config_hash: quote.value.channel_config_hash,
      expected_grand_total: quote.value.grand_total,
      items: quote.value.items.map((item, index) => {
        const requested = quotedItems.value[index];

        return {
          variant_id: item.variant_id,
          quantity: item.quantity,
          selected_option_ids: requested?.selected_option_ids ?? [],
          expected_unit_price: item.unit_price,
          expected_modifier_price_deltas: Object.fromEntries(
            item.modifiers.map((modifier) => [modifier.modifier_option_id, modifier.price_delta]),
          ),
        };
      }),
      payments,
      expected_rounding_mode: expectedRoundingMode,
    };

    try {
      const response = await orderApi.checkout(payload, idempotencyKey);
      lastOrder.value = response.data.data as PosOrder;
      lastOpenDrawer.value = Boolean((response.data as { open_drawer?: boolean }).open_drawer);

      return lastOrder.value;
    } catch (caught: unknown) {
      lastNetworkFailure.value = isNetworkFailure(caught);
      error.value = toOrderError(caught);

      return null;
    } finally {
      isSubmitting.value = false;
    }
  };

  /**
   * Queue a cash/EDC order in IndexedDB using the same client_order_uuid as
   * the online attempt, so a timeout fallback never duplicates a sale.
   */
  const checkoutOffline = async (
    payments: CheckoutPaymentLine[],
    idempotencyKey: string,
    expectedRoundingMode: string | null,
    lines: CartLine[],
  ): Promise<OfflineOutboxOrder | null> => {
    if (quote.value === null) return null;

    isSubmitting.value = true;
    error.value = null;

    try {
      const order = await offline.enqueueOrder({
        quote: quote.value,
        lines,
        payments,
        idempotencyKey,
        roundingMode: (expectedRoundingMode ?? 'none') as CashRoundingMode,
      });
      lastOfflineOrder.value = order;

      return order;
    } catch (caught: unknown) {
      error.value = {
        code: 'unknown',
        status: null,
        message: caught instanceof Error ? caught.message : 'Gagal menyimpan transaksi offline.',
      };
      return null;
    } finally {
      isSubmitting.value = false;
    }
  };

  const loadHistory = async (filters: OrderHistoryFilters = {}): Promise<boolean> => {
    isHistoryLoading.value = true;
    error.value = null;

    try {
      const response = await orderApi.history(filters);
      history.value = response.data.data as PosOrderSummary[];
      historyMeta.value = (response.data.meta as HistoryMeta | undefined) ?? null;

      return true;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return false;
    } finally {
      isHistoryLoading.value = false;
    }
  };

  const loadOrder = async (orderId: number): Promise<PosOrder | null> => {
    error.value = null;

    try {
      const response = await orderApi.show(orderId);

      return response.data.data as PosOrder;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    }
  };

  const clearHistory = (): void => {
    history.value = [];
    historyMeta.value = null;
  };

  const loadPartiallyPaid = async (): Promise<boolean> => {
    isPartialLoading.value = true;
    error.value = null;

    try {
      const response = await orderApi.partiallyPaid();
      partiallyPaidOrders.value = response.data.data;
      return true;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return false;
    } finally {
      isPartialLoading.value = false;
    }
  };

  const addPayment = async (
    orderId: number,
    payload: OrderPaymentLegPayload,
    idempotencyKey: string,
  ): Promise<{ order: PosOrder; openDrawer: boolean } | null> => {
    isPaymentLegSubmitting.value = true;
    error.value = null;

    try {
      const response = await orderApi.addPayment(orderId, payload, idempotencyKey);
      const updated = response.data.data.order;
      await loadPartiallyPaid();
      return { order: updated, openDrawer: Boolean(response.data.data.open_drawer) };
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    } finally {
      isPaymentLegSubmitting.value = false;
    }
  };

  const cancelPaymentSession = async (
    orderId: number,
    payload: CancelPaymentSessionPayload,
  ): Promise<PosOrder | null> => {
    isPaymentLegSubmitting.value = true;
    error.value = null;

    try {
      const response = await orderApi.cancelPaymentSession(orderId, payload);
      await loadPartiallyPaid();
      return response.data.data;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    } finally {
      isPaymentLegSubmitting.value = false;
    }
  };

  return {
    quote,
    quotedItems,
    isQuoting,
    isSubmitting,
    error,
    lastOrder,
    lastOfflineOrder,
    lastNetworkFailure,
    lastOpenDrawer,
    history,
    historyMeta,
    isHistoryLoading,
    partiallyPaidOrders,
    isPartialLoading,
    isPaymentLegSubmitting,
    hasQuote,
    isOfflineQuote,
    clearError,
    resetCheckout,
    loadQuote,
    checkout,
    checkoutOffline,
    loadHistory,
    loadOrder,
    clearHistory,
    loadPartiallyPaid,
    addPayment,
    cancelPaymentSession,
  };
});
