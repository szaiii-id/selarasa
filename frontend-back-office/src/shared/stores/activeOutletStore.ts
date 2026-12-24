import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import type { OutletSummary } from '@shared/types/outlet';

const STORAGE_KEY = 'selarasa.activeOutletId';

export const useActiveOutletStore = defineStore('activeOutlet', () => {
  const outlets = ref<OutletSummary[]>([]);
  const activeOutletId = ref<number | null>(null);

  const activeOutlet = computed(() => outlets.value.find((o) => o.id === activeOutletId.value) ?? null);
  const accessibleOutlets = computed(() => outlets.value);

  const setOutlets = (list: OutletSummary[]): void => {
    outlets.value = list;

    if (activeOutletId.value === null || ! list.some((o) => o.id === activeOutletId.value)) {
      const primary = list.find((o) => o.is_primary);
      activeOutletId.value = primary?.id ?? list[0]?.id ?? null;
    }
  };

  const setActiveOutlet = (id: number): void => {
    if (outlets.value.some((o) => o.id === id)) {
      activeOutletId.value = id;

      if (typeof window !== 'undefined') {
        window.localStorage.setItem(STORAGE_KEY, String(id));
      }
    }
  };

  const restore = (): void => {
    if (typeof window === 'undefined') return;

    const storage = window.localStorage;
    if (!storage) return;

    const stored = storage.getItem(STORAGE_KEY);

    if (stored !== null) {
      const id = Number(stored);

      if (! Number.isNaN(id)) {
        activeOutletId.value = id;
      }
    }
  };

  const clear = (): void => {
    activeOutletId.value = null;
    outlets.value = [];

    if (typeof window !== 'undefined' && window.localStorage) {
      window.localStorage.removeItem(STORAGE_KEY);
    }
  };

  restore();

  return {
    outlets,
    activeOutletId,
    activeOutlet,
    accessibleOutlets,
    setOutlets,
    setActiveOutlet,
    restore,
    clear,
  };
});