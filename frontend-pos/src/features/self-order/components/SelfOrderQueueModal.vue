<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useSelfOrderQueueStore } from '../stores/selfOrderQueueStore';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { formatCurrency, formatTime } from '../utils/format';

const props = defineProps<{
  open: boolean;
}>();

const emit = defineEmits<{
  close: [];
}>();

const store = useSelfOrderQueueStore();
const offlineStore = (() => {
  try {
    return useOfflineStore();
  } catch {
    return null;
  }
})();

const rejectId = ref<number | null>(null);
const rejectReason = ref<string>('');
const localError = ref<string | null>(null);
const successMessage = ref<string | null>(null);
let pollTimer: ReturnType<typeof setInterval> | null = null;
let successTimer: ReturnType<typeof setTimeout> | null = null;

const isOffline = computed<boolean>(() => {
  if (offlineStore !== null) return !offlineStore.isOnline;
  return typeof navigator !== 'undefined' && navigator.onLine === false;
});

const busy = computed<boolean>(() => store.actingId !== null || store.isLoading);

const showError = computed<string | null>(() => localError.value ?? store.errorMessage);

const clearTimers = (): void => {
  if (pollTimer !== null) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
  if (successTimer !== null) {
    clearTimeout(successTimer);
    successTimer = null;
  }
};

const announceSuccess = (message: string): void => {
  successMessage.value = message;
  if (successTimer !== null) clearTimeout(successTimer);
  successTimer = setTimeout(() => {
    successMessage.value = null;
  }, 3000);
};

const close = (): void => {
  rejectId.value = null;
  rejectReason.value = '';
  localError.value = null;
  emit('close');
};

const refresh = async (): Promise<void> => {
  if (isOffline.value) return;
  await store.fetchQueue();
};

const confirmRequest = async (id: number, requestCode: string): Promise<void> => {
  if (busy.value) return;
  if (isOffline.value) {
    localError.value = 'Butuh koneksi untuk mengonfirmasi pesanan.';
    return;
  }
  localError.value = null;
  const ok = await store.confirm(id);
  if (ok) {
    announceSuccess(`Pesanan ${requestCode} dikonfirmasi dan dikirim ke dapur.`);
  }
};

const startReject = (id: number): void => {
  localError.value = null;
  rejectId.value = rejectId.value === id ? null : id;
  rejectReason.value = '';
};

const submitReject = async (id: number, requestCode: string): Promise<void> => {
  if (busy.value) return;
  const reason = rejectReason.value.trim();
  if (reason.length < 5) {
    localError.value = 'Alasan penolakan minimal 5 karakter.';
    return;
  }
  if (isOffline.value) {
    localError.value = 'Butuh koneksi untuk menolak pesanan.';
    return;
  }
  localError.value = null;
  const ok = await store.reject(id, reason);
  if (ok) {
    rejectId.value = null;
    rejectReason.value = '';
    announceSuccess(`Pesanan ${requestCode} ditolak.`);
  }
};

const isDocumentHidden = (): boolean =>
  typeof document !== 'undefined' && document.hidden;

const clearPollTimer = (): void => {
  if (pollTimer !== null) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
};

const canPoll = (): boolean =>
  props.open &&
  !isOffline.value &&
  store.enabled &&
  !isDocumentHidden() &&
  store.actingId === null;

const startPolling = (): void => {
  clearTimers();
  if (!props.open || isOffline.value || !store.enabled) return;
  pollTimer = setInterval(() => {
    if (canPoll()) {
      void store.fetchQueue();
    }
  }, 8000);
};

const handleVisibilityChange = (): void => {
  if (isDocumentHidden()) {
    clearPollTimer();
    return;
  }
  if (props.open && !isOffline.value && store.enabled) {
    void refresh();
    startPolling();
  }
};

onMounted(() => {
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', handleVisibilityChange);
  }
});

watch(
  () => props.open,
  (open) => {
    localError.value = null;
    successMessage.value = null;
    rejectId.value = null;
    rejectReason.value = '';
    clearTimers();
    if (open) {
      void refresh();
      startPolling();
    }
  },
  { immediate: true },
);

watch(isOffline, (offline) => {
  if (props.open && !offline && store.enabled) {
    void refresh();
    startPolling();
  } else if (offline) {
    clearTimers();
  }
});

watch(
  () => store.enabled,
  (enabled) => {
    if (!enabled) {
      clearPollTimer();
    } else if (props.open && !isOffline.value && !isDocumentHidden()) {
      startPolling();
    }
  },
);

onBeforeUnmount(() => {
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', handleVisibilityChange);
  }
  clearTimers();
});
</script>

<template>
  <div
    v-if="open"
    class="fixed inset-0 z-50 flex items-end justify-center bg-black/45 p-0 sm:items-center sm:p-4"
    role="dialog"
    aria-modal="true"
    aria-label="Antrean Self Order"
    data-testid="self-order-queue-modal"
    @click.self="close"
  >
    <div class="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-t-3xl bg-surface shadow-2xl sm:rounded-3xl">
      <header class="flex items-start justify-between gap-3 border-b border-custom-border px-5 py-4">
        <div>
          <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">Self Order</p>
          <h2 class="text-lg font-black text-text-primary">Antrean Pesanan Meja</h2>
          <p class="mt-0.5 text-xs text-text-secondary">
            {{ store.pendingCount }} pesanan menunggu konfirmasi
          </p>
        </div>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-2 text-xs font-bold text-text-secondary hover:bg-background disabled:opacity-50"
            :disabled="busy || isOffline"
            data-testid="self-order-queue-refresh"
            @click="refresh"
          >
            Muat Ulang
          </button>
          <button
            type="button"
            class="flex h-9 w-9 items-center justify-center rounded-full border border-custom-border text-text-secondary hover:bg-background"
            aria-label="Tutup antrean Self Order"
            @click="close"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
              <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" />
            </svg>
          </button>
        </div>
      </header>

      <div class="flex-1 space-y-3 overflow-y-auto px-5 py-4">
        <div
          v-if="isOffline"
          role="status"
          class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
        >
          Perangkat sedang offline. Antrean Self Order hanya bisa dikonfirmasi saat online.
        </div>

        <div
          v-if="showError"
          role="alert"
          class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
          data-testid="self-order-queue-error"
        >
          {{ showError }}
        </div>

        <div
          v-if="successMessage"
          role="status"
          class="rounded-2xl border border-success/30 bg-success/10 p-3 text-xs font-semibold text-success"
          data-testid="self-order-queue-success"
        >
          {{ successMessage }}
        </div>

        <div
          v-if="!store.enabled && !store.isLoading"
          class="rounded-2xl border border-custom-border bg-background p-6 text-center text-sm text-text-secondary"
        >
          Self Order sedang nonaktif untuk outlet ini. Aktifkan di Back Office → Self Order QR.
        </div>

        <div
          v-else-if="store.items.length === 0 && !store.isLoading"
          class="rounded-2xl border border-dashed border-custom-border bg-background p-6 text-center text-sm text-text-secondary"
          data-testid="self-order-queue-empty"
        >
          Belum ada pesanan Self Order yang menunggu konfirmasi.
        </div>

        <article
          v-for="item in store.items"
          :key="item.id"
          class="rounded-3xl border border-custom-border bg-background p-4"
          :data-testid="`self-order-queue-item-${item.id}`"
        >
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <p class="text-base font-black text-text-primary">
                {{ item.table_label ?? `Meja #${item.table_id}` }}
              </p>
              <p class="text-xs font-semibold text-text-secondary">
                {{ item.request_code }}
                <span v-if="item.guest_name"> · {{ item.guest_name }}</span>
              </p>
            </div>
            <span class="rounded-full border border-primary/30 bg-primary/10 px-2.5 py-1 text-[10px] font-bold uppercase text-primary">
              Menunggu · {{ formatTime(item.expires_at) }}
            </span>
          </div>

          <ul class="mt-3 space-y-2">
            <li
              v-for="(line, index) in item.items"
              :key="`${item.id}-${index}`"
              class="rounded-2xl bg-surface p-3"
            >
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <p class="text-sm font-bold text-text-primary">{{ line.qty }}× {{ line.name }}</p>
                  <p class="text-[11px] text-text-secondary">{{ line.variant_name }}</p>
                  <p v-if="line.modifiers.length > 0" class="mt-0.5 text-[11px] text-text-secondary">
                    {{ line.modifiers.join(', ') }}
                  </p>
                  <p v-if="line.item_note" class="mt-0.5 text-[11px] italic text-text-secondary">
                    Catatan: {{ line.item_note }}
                  </p>
                </div>
                <span class="shrink-0 text-sm font-bold tabular-nums text-text-primary">
                  {{ formatCurrency(line.line_total) }}
                </span>
              </div>
            </li>
          </ul>

          <p v-if="item.order_note" class="mt-2 text-xs italic text-text-secondary">
            Catatan meja: {{ item.order_note }}
          </p>

          <div class="mt-3 flex items-center justify-between gap-2 border-t border-custom-border pt-3">
            <div>
              <p class="text-[10px] font-bold uppercase tracking-wide text-text-secondary">Estimasi Total</p>
              <p class="text-base font-black tabular-nums text-primary">
                {{ formatCurrency(item.estimated_total) }}
              </p>
            </div>
            <div class="flex items-center gap-2">
              <button
                type="button"
                class="rounded-xl border border-error/30 bg-error/5 px-3 py-2 text-xs font-bold text-error disabled:opacity-50"
                :disabled="busy || isOffline"
                :data-testid="`self-order-reject-${item.id}`"
                @click="startReject(item.id)"
              >
                Tolak
              </button>
              <button
                type="button"
                class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-white shadow-sm disabled:opacity-50"
                :disabled="busy || isOffline"
                :data-testid="`self-order-confirm-${item.id}`"
                @click="confirmRequest(item.id, item.request_code)"
              >
                {{ store.actingId === item.id ? 'Memproses...' : 'Konfirmasi' }}
              </button>
            </div>
          </div>

          <form
            v-if="rejectId === item.id"
            class="mt-3 space-y-2 rounded-2xl border border-error/20 bg-error/5 p-3"
            @submit.prevent="submitReject(item.id, item.request_code)"
          >
            <label :for="`self-order-reject-reason-${item.id}`" class="block text-xs font-bold text-error">
              Alasan penolakan
            </label>
            <textarea
              :id="`self-order-reject-reason-${item.id}`"
              v-model="rejectReason"
              rows="2"
              maxlength="255"
              placeholder="Contoh: stok habis / menu sedang tidak tersedia"
              class="w-full rounded-xl border border-error/30 bg-surface px-3 py-2 text-sm outline-none focus:border-error"
              data-testid="self-order-reject-reason"
            ></textarea>
            <div class="flex justify-end gap-2">
              <button
                type="button"
                class="rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs font-bold text-text-secondary"
                @click="rejectId = null"
              >
                Batal
              </button>
              <button
                type="submit"
                class="rounded-xl bg-error px-4 py-2 text-xs font-bold text-white disabled:opacity-50"
                :disabled="busy || isOffline || rejectReason.trim().length < 5"
                data-testid="self-order-reject-submit"
              >
                {{ store.actingId === item.id ? 'Menolak...' : 'Kirim Penolakan' }}
              </button>
            </div>
          </form>
        </article>
      </div>
    </div>
  </div>
</template>
