import { defineStore } from 'pinia';
import { ref } from 'vue';
import { orderApi } from '@/features/orders/api/orderApi';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import { toOrderError } from '@shared/utils/orderError';
import type {
  BackOfficeOrderDetail,
  BackOfficeOrderFilters,
  BackOfficeOrderSummary,
  OrderError,
  OrderVoidRequest,
} from '@shared/types/order';

interface Pagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/**
 * Back Office order monitoring: paginated list, detail (financials + stock
 * trail) and void with idempotent replay.
 */
export const useOrderStore = defineStore('order', () => {
  const orders = ref<BackOfficeOrderSummary[]>([]);
  const pagination = ref<Pagination>({ current_page: 1, last_page: 1, per_page: 15, total: 0 });
  const isLoading = ref(false);
  const errorMessage = ref<string | null>(null);

  const detail = ref<BackOfficeOrderDetail | null>(null);
  const isDetailLoading = ref(false);
  const detailError = ref<string | null>(null);

  const isVoiding = ref(false);
  const voidError = ref<OrderError | null>(null);
  const voidReplayed = ref(false);

  const fetchOrders = async (params: BackOfficeOrderFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const response = await orderApi.index({ per_page: pagination.value.per_page, ...params });

      orders.value = response.data.data ?? [];
      pagination.value = {
        current_page: response.data.meta?.current_page ?? 1,
        last_page: response.data.meta?.last_page ?? 1,
        per_page: response.data.meta?.per_page ?? 15,
        total: response.data.meta?.total ?? 0,
      };

      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Failed to fetch orders.');

      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchOrder = async (orderId: number): Promise<boolean> => {
    isDetailLoading.value = true;
    detailError.value = null;
    voidError.value = null;
    voidReplayed.value = false;

    try {
      const response = await orderApi.show(orderId);
      detail.value = response.data.data as BackOfficeOrderDetail;

      return true;
    } catch (error: unknown) {
      detailError.value = getErrorMessage(error, 'Failed to fetch order detail.');

      return false;
    } finally {
      isDetailLoading.value = false;
    }
  };

  const voidOrder = async (
    orderId: number,
    payload: OrderVoidRequest,
    idempotencyKey: string,
  ): Promise<boolean> => {
    isVoiding.value = true;
    voidError.value = null;
    voidReplayed.value = false;

    try {
      const response = await orderApi.void(orderId, payload, idempotencyKey);

      detail.value = response.data.data as BackOfficeOrderDetail;
      voidReplayed.value = String(response.headers?.['idempotent-replay'] ?? '') === 'true';

      await fetchOrders({ page: pagination.value.current_page });

      return true;
    } catch (error: unknown) {
      voidError.value = toOrderError(error);

      return false;
    } finally {
      isVoiding.value = false;
    }
  };

  const clearDetail = (): void => {
    detail.value = null;
    detailError.value = null;
    voidError.value = null;
    voidReplayed.value = false;
  };

  return {
    orders,
    pagination,
    isLoading,
    errorMessage,
    detail,
    isDetailLoading,
    detailError,
    isVoiding,
    voidError,
    voidReplayed,
    fetchOrders,
    fetchOrder,
    voidOrder,
    clearDetail,
  };
});
