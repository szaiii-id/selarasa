import { defineStore } from 'pinia';
import { ref } from 'vue';

export const DEFAULT_BRIDGE_URL = 'http://127.0.0.1:9199';

export const usePrintSettingsStore = defineStore(
  'printSettings',
  () => {
    const enabled = ref(true);
    const bridgeUrl = ref(DEFAULT_BRIDGE_URL);
    const bridgeToken = ref('');
    const browserFallback = ref(true);

    const normalizedBridgeUrl = (): string =>
      bridgeUrl.value.trim().replace(/\/+$/, '') || DEFAULT_BRIDGE_URL;

    const save = (values: {
      enabled: boolean;
      bridgeUrl: string;
      bridgeToken: string;
      browserFallback: boolean;
    }): void => {
      enabled.value = values.enabled;
      bridgeUrl.value = values.bridgeUrl.trim().replace(/\/+$/, '') || DEFAULT_BRIDGE_URL;
      bridgeToken.value = values.bridgeToken.trim();
      browserFallback.value = values.browserFallback;
    };

    return {
      enabled,
      bridgeUrl,
      bridgeToken,
      browserFallback,
      normalizedBridgeUrl,
      save,
    };
  },
  {
    persist: {
      key: 'pos-print-settings',
      storage: localStorage,
      pick: ['enabled', 'bridgeUrl', 'bridgeToken', 'browserFallback'],
    },
  },
);
