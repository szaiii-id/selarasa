import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { posSelfOrderApi } from '../api/posSelfOrderApi';
import { extractSelfOrderError, staffSelfOrderErrorMessage } from '../utils/selfOrderError';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type { PosSelfOrderQueueItem } from '../types/selfOrder';

export const useSelfOrderQueueStore = defineStore('selfOrderQueue', () => {
  const enabled = ref(false);
  const items = ref<PosSelfOrderQueueItem[]>([]);
  const pendingCount = ref(0);
  const isLoading = ref(false);
  const actingId = ref<number | null>(null);
  const errorMessage = ref<string | null>(null);
  const lastLoadedAt = ref<number | null>(null);

  const hasPending = computed(() => pendingCount.value > 0);

  const fetchQueue = async (): Promise<void> => {
    if (isLoading.value) return;
    isLoading.value = true;

    try {
      const response = await posSelfOrderApi.getQueue();
      enabled.value = response.data.enabled;
      items.value = response.data.data;
      pendingCount.value = response.data.pending_count;
      lastLoadedAt.value = Date.now();
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      errorMessage.value = staffSelfOrderErrorMessage(info, 'Gagal memuat antrean Self Order.');
    } finally {
      isLoading.value = false;
    }
  };

  const confirm = async (id: number): Promise<boolean> => {
    actingId.value = id;
    errorMessage.value = null;

    try {
      await posSelfOrderApi.confirm(id, newIdempotencyKey());
      await fetchQueue();
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      errorMessage.value = staffSelfOrderErrorMessage(info, 'Gagal mengonfirmasi pesanan.');
      await fetchQueue();
      return false;
    } finally {
      actingId.value = null;
    }
  };

  const reject = async (id: number, reason: string): Promise<boolean> => {
    actingId.value = id;
    errorMessage.value = null;

    try {
      await posSelfOrderApi.reject(id, reason);
      await fetchQueue();
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      errorMessage.value = staffSelfOrderErrorMessage(info, 'Gagal menolak pesanan.');
      await fetchQueue();
      return false;
    } finally {
      actingId.value = null;
    }
  };

  const reset = (): void => {
    enabled.value = false;
    items.value = [];
    pendingCount.value = 0;
    errorMessage.value = null;
    lastLoadedAt.value = null;
  };

  return {
    enabled,
    items,
    pendingCount,
    isLoading,
    actingId,
    errorMessage,
    lastLoadedAt,
    hasPending,
    fetchQueue,
    confirm,
    reject,
    reset,
  };
});
