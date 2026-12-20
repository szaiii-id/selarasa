import { defineStore } from 'pinia';
import { ref } from 'vue';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import { createIdempotencyKey } from '@/features/inventory/movements/utils/idempotencyKey';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  StockMovement,
  StockMovementPayload,
  StockMovementFilters,
} from '@/features/inventory/types/inventory';

/**
 * Pagination metadata shape (dipakai internal).
 */
interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/**
 * Hasil satu submit movement: 201 berarti tercatat, 202 berarti menunggu
 * persetujuan admin/manager (stok belum berubah).
 */
export interface MovementCreateOutcome {
  status: number;
  pendingRequestId: number | null;
}

export const useStockMovementStore = defineStore('stockMovement', () => {
  // ==========================================
  // STATE
  // ==========================================
  const movements = ref<StockMovement[]>([]);
  const isLoading = ref<boolean>(false);

  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  // Hasil submit terakhir, dibaca halaman untuk membedakan 201 dan 202.
  const lastCreateOutcome = ref<MovementCreateOutcome | null>(null);

  // Reversal berjalan terpisah agar modal koreksi punya loading/error sendiri.
  const isReversing = ref<boolean>(false);
  const reverseErrors = ref<Record<string, string[]>>({});
  const reverseErrorMessage = ref<string | null>(null);

  const pagination = ref<PaginationMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    validationErrors.value = {};
  };

  const clearReverseErrors = (): void => {
    reverseErrors.value = {};
    reverseErrorMessage.value = null;
  };

  // ==========================================
  // ACTIONS
  // ==========================================

  const fetchMovements = async (
    filters: StockMovementFilters = {}
  ): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await inventoryApi.getMovements(filters);
      movements.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Failed to fetch stock movements.');
    } finally {
      isLoading.value = false;
    }
  };

  /**
   * Records a new stock movement.
   *
   * `idempotencyKey` stays stable across retries of one submission so the
   * backend can replay instead of writing twice. Callers that do not manage
   * retries get a fresh key.
   * Note: Update and Delete actions are omitted strictly by design (Audit Trail).
   */
  const createMovement = async (
    payload: StockMovementPayload,
    idempotencyKey: string = createIdempotencyKey()
  ): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();
    lastCreateOutcome.value = null;

    try {
      const response = await inventoryApi.createMovement(payload, idempotencyKey);
      const status = response?.status ?? 201;

      lastCreateOutcome.value = {
        status,
        pendingRequestId:
          status === 202
            ? Number(
                (response.data as { data?: { id?: number } } | undefined)?.data?.id ?? 0
              ) || null
            : null,
      };

      return true;
    } catch (error: unknown) {
      if (isApiError(error) && error.response?.status === 422) {
        validationErrors.value = (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      } else {
        errorMessage.value = getErrorMessage(error, 'Failed to record stock movement.');
      }
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  /**
   * Membuat baris REVERSAL untuk satu movement.
   *
   * `idempotencyKey` dibuat sekali per sesi modal oleh pemanggil, sehingga
   * retry setelah timeout memakai kunci yang sama dan backend hanya
   * memutar ulang respons aslinya, bukan membalik dua kali.
   */
  const reverseMovement = async (
    id: number,
    reason: string,
    idempotencyKey: string
  ): Promise<{ movement: StockMovement; wacRecalculated: boolean } | null> => {
    isReversing.value = true;
    clearReverseErrors();

    try {
      const response = await inventoryApi.reverseMovement(id, reason, idempotencyKey);
      return {
        movement: response.data.data,
        wacRecalculated: Boolean(response.data.meta?.wac_recalculated),
      };
    } catch (error: unknown) {
      if (isApiError(error) && error.response?.status === 422) {
        reverseErrors.value =
          (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      } else {
        reverseErrorMessage.value = getErrorMessage(
          error,
          'Gagal membuat koreksi reversal.'
        );
      }
      return null;
    } finally {
      isReversing.value = false;
    }
  };

  return {
    // State
    movements,
    isLoading,
    errorMessage,
    validationErrors,
    lastCreateOutcome,
    pagination,
    isReversing,
    reverseErrors,
    reverseErrorMessage,
    // Actions
    clearErrors,
    clearReverseErrors,
    fetchMovements,
    createMovement,
    reverseMovement,
  };
});