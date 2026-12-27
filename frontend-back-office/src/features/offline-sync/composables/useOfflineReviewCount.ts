import { onMounted, onUnmounted, readonly, ref, watch } from 'vue';
import { offlineSyncApi } from '../api/offlineSyncApi';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';

interface UseOfflineReviewCountOptions {
  pollInterval?: number;
  immediate?: boolean;
}

/**
 * Small polling composable for the sidebar badge: counts open needs_review
 * issues for the active outlet without touching the review table state.
 */
export function useOfflineReviewCount(options: UseOfflineReviewCountOptions = {}) {
  const { pollInterval = 60_000, immediate = true } = options;
  const activeOutletStore = useActiveOutletStore();

  const count = ref(0);
  const isRefreshing = ref(false);
  let intervalId: ReturnType<typeof setInterval> | null = null;
  let started = false;

  const refresh = async (): Promise<void> => {
    if (isRefreshing.value) return;
    isRefreshing.value = true;

    try {
      const response = await offlineSyncApi.listIssues({
        page: 1,
        per_page: 1,
        status: 'open',
        severity: 'needs_review',
      });
      count.value = Number(response.data.meta?.open_needs_review ?? 0);
    } catch {
      // Badge is best-effort and must not break navigation.
    } finally {
      isRefreshing.value = false;
    }
  };

  const startPolling = (): void => {
    if (intervalId !== null) return;
    void refresh();
    intervalId = setInterval(() => {
      void refresh();
    }, pollInterval);
  };

  const stopPolling = (): void => {
    if (intervalId === null) return;
    clearInterval(intervalId);
    intervalId = null;
  };

  watch(
    () => activeOutletStore.activeOutletId,
    () => {
      if (started) void refresh();
    },
  );

  onMounted(() => {
    if (immediate) {
      started = true;
      startPolling();
    }
  });

  onUnmounted(() => {
    started = false;
    stopPolling();
  });

  return {
    count: readonly(count),
    isRefreshing: readonly(isRefreshing),
    refresh,
    startPolling,
    stopPolling,
  };
}
