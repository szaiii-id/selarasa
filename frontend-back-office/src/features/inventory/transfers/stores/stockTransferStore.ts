import { defineStore } from 'pinia';
import { ref } from 'vue';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { stockTransferApi } from '../api/stockTransferApi';
import type {
  StockTransfer,
  StockTransferCreatePayload,
  StockTransferListFilters,
  StockTransferPaginationMeta,
  StockTransferReceivePayload,
} from '../types/transfer';

interface TransferErrorBody {
  code?: string;
  message?: string;
  errors?: Record<string, string[]>;
}

const TRANSFER_ERROR_MESSAGES: Record<string, string> = {
  transfer_target_needs_cost_baseline:
    'Outlet penerima masih memiliki stok tanpa baseline biaya. Lengkapi baseline biaya bahan di outlet tujuan/asal terlebih dahulu, lalu coba lagi.',
  transfer_unvalued_into_valued_stock:
    'Stok tanpa nilai tidak dapat dicampur ke saldo yang sudah bernilai di outlet penerima. Selesaikan valuasi stok atau gunakan transfer bernilai, lalu coba lagi.',
};

const emptyMeta = (): StockTransferPaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
});

export const useStockTransferStore = defineStore('stockTransfer', () => {
  const transfers = ref<StockTransfer[]>([]);
  const current = ref<StockTransfer | null>(null);
  const meta = ref<StockTransferPaginationMeta>(emptyMeta());
  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    if (isApiError(error)) {
      const data = (error.response?.data ?? {}) as TransferErrorBody;
      const code = typeof data.code === 'string' ? data.code : null;
      errorCode.value = code;
      validationErrors.value =
        data.errors && !Array.isArray(data.errors)
          ? (data.errors as Record<string, string[]>)
          : {};
      errorMessage.value =
        code !== null && TRANSFER_ERROR_MESSAGES[code] !== undefined
          ? TRANSFER_ERROR_MESSAGES[code]!
          : typeof data.message === 'string' && data.message !== ''
            ? data.message
            : getErrorMessage(error, fallback);
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const fetchList = async (params: StockTransferListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await stockTransferApi.list(params);
      transfers.value = response.data.data;
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat daftar transfer stok.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await stockTransferApi.show(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      current.value = null;
      handleError(error, 'Gagal memuat detail transfer stok.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const runMutation = async (
    action: () => Promise<{ data: { data: StockTransfer } }>,
    fallback: string,
  ): Promise<StockTransfer | null> => {
    isSaving.value = true;
    clearErrors();

    try {
      const response = await action();
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, fallback);
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const create = async (payload: StockTransferCreatePayload): Promise<StockTransfer | null> => {
    isSaving.value = true;
    clearErrors();

    try {
      const response = await stockTransferApi.create(payload);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membuat draft transfer stok.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const dispatch = (
    id: number,
    version: number,
    idempotencyKey: string,
  ): Promise<StockTransfer | null> =>
    runMutation(
      () => stockTransferApi.dispatch(id, version, idempotencyKey),
      'Gagal mengirim transfer stok.',
    );

  const receive = (
    id: number,
    payload: StockTransferReceivePayload,
    idempotencyKey: string,
  ): Promise<StockTransfer | null> =>
    runMutation(
      () => stockTransferApi.receive(id, payload, idempotencyKey),
      'Gagal menerima transfer stok.',
    );

  const cancel = (id: number, version: number, reason: string): Promise<StockTransfer | null> =>
    runMutation(
      () => stockTransferApi.cancel(id, version, reason),
      'Gagal membatalkan transfer stok.',
    );

  const resetCurrent = (): void => {
    current.value = null;
    clearErrors();
  };

  return {
    transfers,
    current,
    meta,
    isLoading,
    isSaving,
    errorMessage,
    errorCode,
    validationErrors,
    clearErrors,
    fetchList,
    fetchDetail,
    create,
    dispatch,
    receive,
    cancel,
    resetCurrent,
  };
});
