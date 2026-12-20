import { onScopeDispose, ref, toValue, watch, type MaybeRefOrGetter } from 'vue';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type { MovementPreview, StockMovementPayload } from '@/features/inventory/types/inventory';

export interface UseMovementPreviewOptions {
  /** Jeda debounce sebelum request dikirim. Default 300 ms. */
  debounceMs?: number;
}

/**
 * ==========================================
 * PRATINJAU MOVEMENT (server-side)
 * ==========================================
 * Menunda request 300 ms setelah input terakhir, membatalkan hasil
 * permintaan lama (race guard), dan membersihkan timer saat scope hilang.
 * Payload null = form belum lengkap: pratinjau dikosongkan tanpa request.
 */
export function useMovementPreview(
  payload: MaybeRefOrGetter<StockMovementPayload | null>,
  options: UseMovementPreviewOptions = {},
) {
  const debounceMs = options.debounceMs ?? 300;

  const preview = ref<MovementPreview | null>(null);
  const isLoading = ref(false);
  const error = ref<string | null>(null);

  let timer: ReturnType<typeof setTimeout> | null = null;
  let requestToken = 0;

  const clearTimer = (): void => {
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
  };

  const describeError = (caught: unknown): string => {
    if (isApiError(caught) && caught.response?.status === 422) {
      const errors = caught.response.data?.errors ?? {};
      const first = Object.values(errors)[0]?.[0];
      if (first) return first;
    }
    return getErrorMessage(caught, 'Gagal menghitung pratinjau.');
  };

  const run = async (body: StockMovementPayload, token: number): Promise<void> => {
    try {
      const response = await inventoryApi.previewMovement(body);
      if (token !== requestToken) return;
      preview.value = (response.data?.data ?? null) as MovementPreview | null;
      error.value = null;
    } catch (caught: unknown) {
      if (token !== requestToken) return;
      preview.value = null;
      error.value = describeError(caught);
    } finally {
      if (token === requestToken) isLoading.value = false;
    }
  };

  watch(
    () => {
      const value = toValue(payload);
      return value === null ? null : JSON.stringify(value);
    },
    () => {
      const body = toValue(payload);
      clearTimer();
      // Token baru membatalkan respons yang masih di jalan.
      const token = ++requestToken;
      error.value = null;

      if (body === null) {
        preview.value = null;
        isLoading.value = false;
        return;
      }

      isLoading.value = true;
      timer = setTimeout(() => {
        timer = null;
        void run(body, token);
      }, debounceMs);
    },
    { immediate: true },
  );

  onScopeDispose(() => {
    clearTimer();
    requestToken++;
  });

  return { preview, isLoading, error };
}
