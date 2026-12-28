// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useKdsUiStore, KDS_UI_STORAGE_KEYS } from '../kdsUiStore';
import { unlockKdsAudio } from '@/features/kds/utils/kdsAudio';

vi.mock('@/features/kds/utils/kdsAudio', () => ({
  unlockKdsAudio: vi.fn().mockResolvedValue(true),
}));

const setViewport = (width: number): void => {
  Object.defineProperty(window, 'innerWidth', { value: width, configurable: true, writable: true });
};

const setStorage = (values: Record<string, string> = {}): void => {
  Object.defineProperty(window, 'localStorage', {
    value: {
      getItem: vi.fn((key: string) => values[key] ?? null),
      setItem: vi.fn(),
      removeItem: vi.fn(),
    },
    configurable: true,
  });
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
  vi.mocked(unlockKdsAudio).mockResolvedValue(true);
  setViewport(1440);
  setStorage();
  Object.defineProperty(document, 'hidden', { value: false, configurable: true });
});

describe('kdsUiStore', () => {
  it('defaults to graphite, standar density, sound on, wake lock on, sidebar open on desktop', () => {
    const store = useKdsUiStore();

    expect(store.theme).toBe('graphite');
    expect(store.density).toBe('standar');
    expect(store.soundEnabled).toBe(true);
    expect(store.wakeLockEnabled).toBe(true);
    expect(store.sidebarOpen).toBe(true);
    expect(store.isDesktop).toBe(true);
    expect(store.isNarrow).toBe(false);
  });

  it('clamps stored sidebar_open to collapsed below 1440px', () => {
    setViewport(1280);
    setStorage({ [KDS_UI_STORAGE_KEYS.sidebarOpen]: 'true' });

    const store = useKdsUiStore();

    expect(store.isDesktop).toBe(false);
    expect(store.sidebarOpen).toBe(false);
    expect(window.localStorage.setItem).toHaveBeenCalledWith(
      KDS_UI_STORAGE_KEYS.sidebarOpen,
      'false',
    );
  });

  it('restores and persists theme, density, sidebar, sound and wake lock preferences under selarasa_kds_*', () => {
    setStorage({
      [KDS_UI_STORAGE_KEYS.theme]: 'light',
      [KDS_UI_STORAGE_KEYS.density]: 'besar',
      [KDS_UI_STORAGE_KEYS.sidebarOpen]: 'false',
      [KDS_UI_STORAGE_KEYS.soundEnabled]: 'false',
      [KDS_UI_STORAGE_KEYS.wakeLockEnabled]: 'false',
    });
    const store = useKdsUiStore();

    expect(store.theme).toBe('light');
    expect(store.density).toBe('besar');
    expect(store.sidebarOpen).toBe(false);
    expect(store.soundEnabled).toBe(false);
    expect(store.wakeLockEnabled).toBe(false);

    store.toggleTheme();
    store.setDensity('ringkas');
    store.toggleSidebar();
    store.toggleSound();
    store.setSoundEnabled(false);

    expect(window.localStorage.setItem).toHaveBeenCalledWith(KDS_UI_STORAGE_KEYS.theme, 'graphite');
    expect(window.localStorage.setItem).toHaveBeenCalledWith(KDS_UI_STORAGE_KEYS.density, 'ringkas');
    expect(window.localStorage.setItem).toHaveBeenCalledWith(
      KDS_UI_STORAGE_KEYS.sidebarOpen,
      'true',
    );
    expect(window.localStorage.setItem).toHaveBeenCalledWith(
      KDS_UI_STORAGE_KEYS.soundEnabled,
      'false',
    );
  });

  it('requires both station sound and user sound preference', () => {
    const store = useKdsUiStore();
    expect(store.shouldPlaySound(true)).toBe(true);
    expect(store.shouldPlaySound(undefined)).toBe(true);
    expect(store.shouldPlaySound(false)).toBe(false);
    store.setSoundEnabled(false);
    expect(store.shouldPlaySound(true)).toBe(false);
  });

  it('unlocks audio on user gesture', async () => {
    const store = useKdsUiStore();
    await store.unlockAudio();
    expect(unlockKdsAudio).toHaveBeenCalledTimes(1);
    expect(store.audioUnlocked).toBe(true);

    vi.mocked(unlockKdsAudio).mockClear();
    store.onUserGesture();
    await Promise.resolve();
    expect(unlockKdsAudio).not.toHaveBeenCalled();
  });

  it('unlocks audio from the first user gesture after a reload with saved sound enabled', async () => {
    setStorage({ [KDS_UI_STORAGE_KEYS.soundEnabled]: 'true' });
    const store = useKdsUiStore();

    expect(store.soundEnabled).toBe(true);
    store.onUserGesture();
    await Promise.resolve();

    expect(unlockKdsAudio).toHaveBeenCalledTimes(1);
  });

  it('releases wake lock and never auto-reacquires while Layar Normal is active', async () => {
    const sentinel = {
      released: false,
      release: vi.fn(async () => {
        sentinel.released = true;
      }),
      addEventListener: vi.fn(),
    };
    const request = vi.fn(async () => {
      sentinel.released = false;
      return sentinel;
    });
    Object.defineProperty(navigator, 'wakeLock', {
      value: { request },
      configurable: true,
    });

    const store = useKdsUiStore();
    await store.requestWakeLock();
    expect(request).toHaveBeenCalledTimes(1);
    expect(store.wakeLockActive).toBe(true);

    await store.setWakeLockEnabled(false);
    expect(sentinel.release).toHaveBeenCalledTimes(1);
    expect(store.wakeLockActive).toBe(false);

    await store.onVisibilityChange();
    expect(request).toHaveBeenCalledTimes(1);

    await store.setWakeLockEnabled(true);
    expect(request).toHaveBeenCalledTimes(2);
  });
});
