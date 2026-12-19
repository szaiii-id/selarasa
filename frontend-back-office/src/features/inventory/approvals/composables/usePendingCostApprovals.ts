import { onMounted, onUnmounted } from 'vue';
import { storeToRefs } from 'pinia';
import { useCostApprovalStore } from '../stores/costApprovalStore';

interface UsePendingCostApprovalsOptions {
  /** Interval polling dalam ms. Default 60 detik (sama dengan badge stok). */
  pollInterval?: number;
  /** Mulai polling saat komponen dipasang. Default true. */
  immediate?: boolean;
}

/**
 * Menjaga jumlah pengajuan biaya yang menunggu tetap segar untuk badge
 * sidebar. Memakai store bersama supaya halaman Persetujuan Biaya bisa
 * memicu refresh yang sama setelah approve/reject.
 */
export function usePendingCostApprovals(options: UsePendingCostApprovalsOptions = {}) {
  const { pollInterval = 60_000, immediate = true } = options;

  const store = useCostApprovalStore();
  const { pendingCount } = storeToRefs(store);

  let intervalId: ReturnType<typeof setInterval> | null = null;

  const refresh = (): Promise<void> => store.refreshPendingCount();

  const start = (): void => {
    if (intervalId) return;
    void refresh();
    intervalId = setInterval(() => {
      void refresh();
    }, pollInterval);
  };

  const stop = (): void => {
    if (!intervalId) return;
    clearInterval(intervalId);
    intervalId = null;
  };

  onMounted(() => {
    if (immediate) start();
  });

  onUnmounted(stop);

  return { pendingCount, refresh, start, stop };
}
