import { onMounted, onUnmounted, readonly, ref, watch } from 'vue';
import { offlineSyncApi } from '../api/offlineSyncApi';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';

interface UseOfflineReviewCountOptions {
  pollInterval?: number;
  immediate?: boolean;
}

interface CachedReviewCount {
  count: number;
  cachedAt: number;
}

const CACHE_KEY_PREFIX = 'selarasa.offline-review-count.';

/**
 * Small polling composable for the sidebar badge: counts open needs_review
 * issues for the active outlet without touching the review table state.
 *
 * The latest count is cached per tab so a page refresh does not spend the
 * shared API rate-limit budget on duplicate badge reads.
 */
export function useOfflineReviewCount(options: UseOfflineReviewCountOptions = {}) {
  const { pollInterval = 60_000, immediate = true } = options;
  const activeOutletStore = useActiveOutletStore();

  const count = ref(0);
  const isRefreshing = ref(false);
  let timerId: ReturnType<typeof setTimeout> | null = null;
  let started = false;

  const cacheKey = (): string =>
    `${CACHE_KEY_PREFIX}${activeOutletStore.activeOutletId ?? 'all'}`;

  const readCache = (): CachedReviewCount | null => {
    if (typeof sessionStorage === 'undefined') return null;

    try {
      const raw = sessionStorage.getItem(cacheKey());
      if (raw === null) return null;
      const parsed = JSON.parse(raw) as Partial<CachedReviewCount>;
      if (typeof parsed.count !== 'number' || typeof parsed.cachedAt !== 'number') return null;

      return { count: parsed.count, cachedAt: parsed.cachedAt };
    } catch {
      return null;
    }
  };

  const writeCache = (value: number): void => {
    if (typeof sessionStorage === 'undefined') return;

    try {
      sessionStorage.setItem(
        cacheKey(),
        JSON.stringify({ count: value, cachedAt: Date.now() } satisfies CachedReviewCount),
      );
    } catch {
      // Storage may be unavailable in private mode.
    }
  };

  const clearCache = (): void => {
    if (typeof sessionStorage === 'undefined') return;

    try {
      sessionStorage.removeItem(cacheKey());
    } catch {
      // Storage may be unavailable in private mode.
    }
  };

  const refresh = async (force = false): Promise<void> => {
    if (isRefreshing.value) return;

    if (!force) {
      const cached = readCache();
      if (cached !== null && Date.now() - cached.cachedAt < pollInterval) {
        count.value = cached.count;
        return;
      }
    }

    isRefreshing.value = true;

    try {
      const response = await offlineSyncApi.listIssues({
        page: 1,
        per_page: 1,
        status: 'open',
        severity: 'needs_review',
      });
      count.value = Number(response.data.meta?.open_needs_review ?? 0);
      writeCache(count.value);
    } catch {
      // Badge is best-effort and must not break navigation.
    } finally {
      isRefreshing.value = false;
    }
  };

  const clearTimer = (): void => {
    if (timerId !== null) {
      clearTimeout(timerId);
      timerId = null;
    }
  };

  const schedule = (delay: number): void => {
    clearTimer();
    timerId = setTimeout(async () => {
      timerId = null;
      await refresh(true);
      if (started) schedule(pollInterval);
    }, Math.max(0, delay));
  };

  const startPolling = (): void => {
    if (started) return;
    started = true;

    const cached = readCache();
    if (cached !== null && Date.now() - cached.cachedAt < pollInterval) {
      count.value = cached.count;
      schedule(pollInterval - (Date.now() - cached.cachedAt));
      return;
    }

    void refresh(true).finally(() => {
      if (started) schedule(pollInterval);
    });
  };

  const stopPolling = (): void => {
    started = false;
    clearTimer();
  };

  watch(
    () => activeOutletStore.activeOutletId,
    () => {
      clearCache();
      if (started) void refresh(true);
    },
  );

  onMounted(() => {
    if (immediate) startPolling();
  });

  onUnmounted(() => {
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
