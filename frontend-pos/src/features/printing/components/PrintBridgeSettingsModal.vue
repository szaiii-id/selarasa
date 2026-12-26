<script setup lang="ts">
import { reactive, ref, watch } from 'vue';
import { usePrintSettingsStore } from '../stores/printSettingsStore';
import { usePrintingStore } from '../stores/printingStore';
import { usePrintService } from '../services/printService';

const props = defineProps<{
  isOpen: boolean;
}>();
const emit = defineEmits<{ (e: 'close'): void }>();

const settings = usePrintSettingsStore();
const printingStore = usePrintingStore();
const service = usePrintService();
const isTesting = ref(false);

const form = reactive({
  enabled: true,
  bridgeUrl: '',
  bridgeToken: '',
  browserFallback: true,
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;
    form.enabled = settings.enabled;
    form.bridgeUrl = settings.bridgeUrl;
    form.bridgeToken = settings.bridgeToken;
    form.browserFallback = settings.browserFallback;
  },
  { immediate: true },
);

const testConnection = async (): Promise<void> => {
  isTesting.value = true;
  settings.save({ ...form });
  try {
    await service.checkBridge();
  } finally {
    isTesting.value = false;
  }
};

const save = (): void => {
  settings.save({ ...form });
  emit('close');
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[210] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <form
        data-testid="print-bridge-settings-modal"
        class="w-full max-w-md space-y-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-2xl"
        @submit.prevent="save"
      >
        <div class="flex items-center justify-between">
          <h2 class="text-base font-bold text-text-primary">Pengaturan Printer Lokal</h2>
          <button type="button" class="text-xs font-semibold text-text-secondary" @click="emit('close')">
            Tutup
          </button>
        </div>

        <label class="flex items-center justify-between gap-3 rounded-2xl border border-custom-border p-3 text-xs font-semibold">
          <span>Gunakan print bridge lokal</span>
          <input v-model="form.enabled" data-testid="bridge-enabled-checkbox" type="checkbox" />
        </label>

        <label class="block text-xs font-semibold">
          URL Bridge
          <input
            v-model="form.bridgeUrl"
            data-testid="bridge-url-input"
            class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
            placeholder="http://127.0.0.1:9199"
          />
        </label>

        <label class="block text-xs font-semibold">
          Token Bridge
          <input
            v-model="form.bridgeToken"
            data-testid="bridge-token-input"
            type="password"
            autocomplete="off"
            class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
            placeholder="Token dari --token"
          />
        </label>

        <label class="flex items-center justify-between gap-3 rounded-2xl border border-custom-border p-3 text-xs font-semibold">
          <span>Izinkan fallback cetak browser bila bridge gagal</span>
          <input v-model="form.browserFallback" data-testid="bridge-fallback-checkbox" type="checkbox" />
        </label>

        <div class="flex items-center justify-between rounded-2xl bg-background p-3 text-xs">
          <span class="text-text-secondary">Status bridge</span>
          <span
            data-testid="bridge-settings-status"
            class="font-bold"
            :class="{
              'text-success': printingStore.bridgeStatus === 'online',
              'text-error': printingStore.bridgeStatus === 'offline',
              'text-text-secondary': printingStore.bridgeStatus === 'unknown',
            }"
          >
            {{ printingStore.bridgeStatus === 'online' ? 'Online' : printingStore.bridgeStatus === 'offline' ? 'Offline' : 'Belum dicek' }}
          </span>
        </div>

        <div class="flex flex-wrap justify-end gap-2">
          <button
            type="button"
            data-testid="bridge-test-btn"
            class="rounded-xl border border-custom-border px-3 py-2 text-xs font-semibold disabled:opacity-50"
            :disabled="isTesting"
            @click="testConnection"
          >
            {{ isTesting ? 'Mengecek...' : 'Tes Koneksi' }}
          </button>
          <button
            type="submit"
            data-testid="bridge-save-btn"
            class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-white"
          >
            Simpan
          </button>
        </div>
      </form>
    </div>
  </Teleport>
</template>
