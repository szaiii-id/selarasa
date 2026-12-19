import { computed, ref } from 'vue';

export type NoticeType = 'error' | 'warning' | 'success';

export interface Notice {
  message: string;
  type: NoticeType;
}

/**
 * FIFO queue of in-app notices shown one at a time.
 * Replaces the blocking browser alert() sequence.
 */
export function useNoticeQueue() {
  const notices = ref<Notice[]>([]);
  const activeNotice = computed(() => notices.value[0] ?? null);

  const showNotice = (message: string, type: NoticeType = 'warning'): void => {
    notices.value.push({ message, type });
  };

  const dismissNotice = (): void => {
    notices.value.shift();
  };

  return { notices, activeNotice, showNotice, dismissNotice };
}
