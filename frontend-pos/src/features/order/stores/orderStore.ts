import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { orderApi } from '@/features/order/api/orderApi';
import { toOrderError } from '@shared/utils/orderError';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type {
  CheckoutPaymentLine,
  OrderCheckoutRequest,
  OrderError,
  OrderHistoryFilters,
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

/**
 * POS order state: server quote for the payment drawer, checkout submission,
 * and the open shift's order history.
 *
 * The quote is the single source of truth for totals: the cart's client-side
 * prices are only used to display the catalog, never to build the bill.
 */
export const useOrderStore = defineStore('order', () => {
  const quote = ref<OrderQuote | null>(null);
  const quotedItems = ref<QuotedCartItem[]>([]);
  const isQuoting = ref(false);
  const isSubmitting = ref(false);
  const error = ref<OrderError | null>(null);
  const lastOrder = ref<PosOrder | null>(null);

  const history = ref<PosOrderSummary[]>([]);
  const historyMeta = ref<HistoryMeta | null>(null);
  const isHistoryLoading = ref(false);

  const hasQuote = computed(() => quote.value !== null);

  const clearError = (): void => {
    error.value = null;
  };

  const resetCheckout = (): void => {
    quote.value = null;
    quotedItems.value = [];
    error.value = null;
  };

  const loadQuote = async (channelId: number, lines: CartLine[]): Promise<boolean> => {
    if (lines.length === 0) return false;

    isQuoting.value = true;
    error.value = null;
    quote.value = null;
    quotedItems.value = [];

    const items = lines.map((line) => ({
      variant_id: line.variantId,
      quantity: line.qty,
      selected_option_ids: [...line.optionIds],
    }));

    try {
      const response = await orderApi.quote({ channel_id: channelId, items });
      quote.value = response.data.data as OrderQuote;
      quotedItems.value = items;

      return true;
    } catch (caught: unknown) {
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
    if (quote.value === null) return null;

    isSubmitting.value = true;
    error.value = null;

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

      return lastOrder.value;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);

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

  return {
    quote,
    quotedItems,
    isQuoting,
    isSubmitting,
    error,
    lastOrder,
    history,
    historyMeta,
    isHistoryLoading,
    hasQuote,
    clearError,
    resetCheckout,
    loadQuote,
    checkout,
    loadHistory,
    loadOrder,
    clearHistory,
  };
});
