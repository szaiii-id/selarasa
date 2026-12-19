import { describe, it, expect, beforeEach, afterEach, vi, type MockInstance } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { usePendingCostApprovals } from '../usePendingCostApprovals';
import { useCostApprovalStore } from '../../stores/costApprovalStore';

// ============================================================
// MOCK LIFECYCLE VUE (composable dipanggil di luar komponen)
// ============================================================
const mountedCallbacks: Array<() => void> = [];
const unmountedCallbacks: Array<() => void> = [];

vi.mock('vue', async () => {
  const actual = await vi.importActual<typeof import('vue')>('vue');
  return {
    ...actual,
    onMounted: vi.fn((cb: () => void) => {
      mountedCallbacks.push(cb);
    }),
    onUnmounted: vi.fn((cb: () => void) => {
      unmountedCallbacks.push(cb);
    }),
  };
});

const flushMicrotasks = async () => {
  await Promise.resolve();
  await Promise.resolve();
};

describe('usePendingCostApprovals Composable', () => {
  let refreshSpy: MockInstance<() => Promise<void>>;

  beforeEach(() => {
    mountedCallbacks.length = 0;
    unmountedCallbacks.length = 0;
    vi.clearAllMocks();
    vi.useFakeTimers();
    setActivePinia(createPinia());

    refreshSpy = vi
      .spyOn(useCostApprovalStore(), 'refreshPendingCount')
      .mockResolvedValue();
  });

  afterEach(() => {
    unmountedCallbacks.forEach((cb) => cb());
    vi.useRealTimers();
  });

  const triggerMount = () => mountedCallbacks.forEach((cb) => cb());
  const triggerUnmount = () => unmountedCallbacks.forEach((cb) => cb());

  it('[Happy Path] start() langsung refresh dan mengulang tiap interval', async () => {
    const { start } = usePendingCostApprovals({ immediate: false, pollInterval: 1_000 });

    start();
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(1);

    vi.advanceTimersByTime(1_000);
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(2);
  });

  it('[Edge Case] start() dua kali tidak membuat interval ganda', async () => {
    const { start } = usePendingCostApprovals({ immediate: false, pollInterval: 1_000 });

    start();
    start();
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(1);

    vi.advanceTimersByTime(1_000);
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(2);
  });

  it('[Happy Path] stop() menghentikan polling', async () => {
    const { start, stop } = usePendingCostApprovals({ immediate: false, pollInterval: 1_000 });

    start();
    await flushMicrotasks();
    stop();

    vi.advanceTimersByTime(5_000);
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(1);
  });

  it('[Happy Path] onMounted memulai polling saat immediate true', async () => {
    usePendingCostApprovals({ immediate: true });

    triggerMount();
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(1);
  });

  it('[Edge Case] onMounted tidak memulai polling saat immediate false', async () => {
    usePendingCostApprovals({ immediate: false });

    triggerMount();
    await flushMicrotasks();
    expect(refreshSpy).not.toHaveBeenCalled();
  });

  it('[Happy Path] onUnmounted menghentikan polling', async () => {
    usePendingCostApprovals({ immediate: true, pollInterval: 1_000 });

    triggerMount();
    await flushMicrotasks();
    triggerUnmount();

    vi.advanceTimersByTime(5_000);
    await flushMicrotasks();
    expect(refreshSpy).toHaveBeenCalledTimes(1);
  });

  it('[Happy Path] refresh() meneruskan ke store', async () => {
    const { refresh } = usePendingCostApprovals({ immediate: false });

    await refresh();
    expect(refreshSpy).toHaveBeenCalledTimes(1);
  });
});
