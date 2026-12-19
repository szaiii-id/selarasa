import { describe, expect, it } from 'vitest';
import { useNoticeQueue } from '@/features/cashier/composables/useNoticeQueue';

describe('useNoticeQueue', () => {
  it('shows notices in FIFO order and dismisses from the front', () => {
    const { activeNotice, showNotice, dismissNotice } = useNoticeQueue();

    expect(activeNotice.value).toBeNull();

    showNotice('first', 'error');
    showNotice('second');

    expect(activeNotice.value).toEqual({ message: 'first', type: 'error' });

    dismissNotice();
    expect(activeNotice.value).toEqual({ message: 'second', type: 'warning' });

    dismissNotice();
    expect(activeNotice.value).toBeNull();
  });
});
