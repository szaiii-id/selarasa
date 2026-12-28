import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { unlockKdsAudio } from '../utils/kdsAudio';

export type KdsTheme = 'graphite' | 'light';
export type KdsDensity = 'ringkas' | 'standar' | 'besar';

export const KDS_UI_STORAGE_KEYS = {
  theme: 'selarasa_kds_theme',
  density: 'selarasa_kds_density',
  sidebarOpen: 'selarasa_kds_sidebar_open',
  soundEnabled: 'selarasa_kds_sound_enabled',
  wakeLockEnabled: 'selarasa_kds_wake_lock_enabled',
} as const;

interface WakeLockSentinelLike {
  released?: boolean;
  release(): Promise<void>;
  addEventListener?: (type: string, listener: () => void) => void;
}

interface WakeLockLike {
  request(type: 'screen'): Promise<WakeLockSentinelLike>;
}

const hasStorage = (): boolean =>
  typeof window !== 'undefined' && typeof window.localStorage !== 'undefined';

const readStoredString = (key: string): string | null => {
  try {
    return hasStorage() ? window.localStorage.getItem(key) : null;
  } catch {
    return null;
  }
};

const readStoredBool = (key: string, fallback: boolean): boolean => {
  const raw = readStoredString(key);
  if (raw === 'true') return true;
  if (raw === 'false') return false;

  return fallback;
};

const writeStoredString = (key: string, value: string): void => {
  try {
    if (hasStorage()) window.localStorage.setItem(key, value);
  } catch {
    // Storage may be blocked in kiosk/private mode.
  }
};

const readStoredTheme = (): KdsTheme => {
  const raw = readStoredString(KDS_UI_STORAGE_KEYS.theme);
  return raw === 'light' ? 'light' : 'graphite';
};

const readStoredDensity = (): KdsDensity => {
  const raw = readStoredString(KDS_UI_STORAGE_KEYS.density);
  if (raw === 'ringkas' || raw === 'besar') return raw;

  return 'standar';
};

const getViewportWidth = (): number =>
  typeof window !== 'undefined' && typeof window.innerWidth === 'number'
    ? window.innerWidth
    : 1440;

export const useKdsUiStore = defineStore('kdsUi', () => {
  const theme = ref<KdsTheme>(readStoredTheme());
  const density = ref<KdsDensity>(readStoredDensity());
  const soundEnabled = ref(readStoredBool(KDS_UI_STORAGE_KEYS.soundEnabled, true));
  const wakeLockEnabled = ref(readStoredBool(KDS_UI_STORAGE_KEYS.wakeLockEnabled, true));

  const viewportWidth = ref(getViewportWidth());
  const isDesktop = computed(() => viewportWidth.value >= 1440);
  const isNarrow = computed(() => viewportWidth.value < 1024);

  const storedSidebarOpen = readStoredBool(KDS_UI_STORAGE_KEYS.sidebarOpen, true);
  const sidebarOpen = ref(viewportWidth.value >= 1440 ? storedSidebarOpen : false);

  // Clamp a desktop preference when the tablet loads a compact viewport.
  if (viewportWidth.value < 1440 && storedSidebarOpen) {
    writeStoredString(KDS_UI_STORAGE_KEYS.sidebarOpen, 'false');
  }

  const audioUnlocked = ref(false);
  const wakeLockActive = ref(false);
  let wakeLockSentinel: WakeLockSentinelLike | null = null;

  const setTheme = (next: KdsTheme): void => {
    theme.value = next;
    writeStoredString(KDS_UI_STORAGE_KEYS.theme, next);
  };

  const toggleTheme = (): void => {
    setTheme(theme.value === 'graphite' ? 'light' : 'graphite');
  };

  const setDensity = (next: KdsDensity): void => {
    density.value = next;
    writeStoredString(KDS_UI_STORAGE_KEYS.density, next);
  };

  const setSidebarOpen = (open: boolean): void => {
    sidebarOpen.value = open;
    writeStoredString(KDS_UI_STORAGE_KEYS.sidebarOpen, String(open));
  };

  const toggleSidebar = (): void => {
    setSidebarOpen(!sidebarOpen.value);
  };

  const setSoundEnabled = (enabled: boolean): void => {
    soundEnabled.value = enabled;
    writeStoredString(KDS_UI_STORAGE_KEYS.soundEnabled, String(enabled));
  };

  const toggleSound = (): void => {
    setSoundEnabled(!soundEnabled.value);
  };

  const shouldPlaySound = (stationSoundEnabled?: boolean | null): boolean =>
    soundEnabled.value && (stationSoundEnabled ?? true);

  const updateViewportWidth = (width: number = getViewportWidth()): void => {
    viewportWidth.value = width;
  };

  const wakeLockSupported = computed(() => {
    if (typeof navigator === 'undefined') return false;
    const candidate = (navigator as unknown as { wakeLock?: WakeLockLike }).wakeLock;
    return typeof candidate?.request === 'function';
  });

  const unlockAudio = async (): Promise<boolean> => {
    const ok = await unlockKdsAudio();
    audioUnlocked.value = ok;
    return ok;
  };

  const onUserGesture = (): void => {
    if (!audioUnlocked.value) {
      void unlockAudio();
    }
  };

  const requestWakeLock = async (): Promise<void> => {
    if (!wakeLockEnabled.value) return;
    if (typeof navigator === 'undefined' || typeof document === 'undefined' || document.hidden) {
      return;
    }

    const wakeLock = (navigator as unknown as { wakeLock?: WakeLockLike }).wakeLock;
    if (typeof wakeLock?.request !== 'function') return;

    if (wakeLockSentinel !== null && !wakeLockSentinel.released) {
      wakeLockActive.value = true;
      return;
    }

    try {
      wakeLockSentinel = await wakeLock.request('screen');
      wakeLockActive.value = !wakeLockSentinel.released;
      if (typeof wakeLockSentinel.addEventListener === 'function') {
        wakeLockSentinel.addEventListener('release', () => {
          wakeLockActive.value = false;
        });
      }
    } catch {
      wakeLockActive.value = false;
    }
  };

  const releaseWakeLock = async (): Promise<void> => {
    try {
      if (wakeLockSentinel !== null && !wakeLockSentinel.released) {
        await wakeLockSentinel.release();
      }
    } catch {
      // Ignore release failures on unload.
    }
    wakeLockSentinel = null;
    wakeLockActive.value = false;
  };

  const setWakeLockEnabled = async (enabled: boolean): Promise<void> => {
    wakeLockEnabled.value = enabled;
    writeStoredString(KDS_UI_STORAGE_KEYS.wakeLockEnabled, String(enabled));

    if (!enabled) {
      await releaseWakeLock();
      return;
    }

    await requestWakeLock();
  };

  const onVisibilityChange = async (): Promise<void> => {
    if (typeof document === 'undefined') return;

    if (document.hidden) {
      await releaseWakeLock();
      return;
    }

    if (wakeLockEnabled.value) {
      await requestWakeLock();
    }
  };

  return {
    theme,
    density,
    sidebarOpen,
    soundEnabled,
    wakeLockEnabled,
    audioUnlocked,
    wakeLockActive,
    wakeLockSupported,
    viewportWidth,
    isDesktop,
    isNarrow,
    setTheme,
    toggleTheme,
    setDensity,
    setSidebarOpen,
    toggleSidebar,
    setSoundEnabled,
    toggleSound,
    shouldPlaySound,
    updateViewportWidth,
    unlockAudio,
    onUserGesture,
    requestWakeLock,
    releaseWakeLock,
    setWakeLockEnabled,
    onVisibilityChange,
  };
});
