<script setup lang="ts">
import { computed, ref } from 'vue';
import { useOfflineStore } from '../stores/offlineStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';

let offline: ReturnType<typeof useOfflineStore> | null = null;
try {
  offline = useOfflineStore();
} catch {
  offline = null;
}

let authStore: ReturnType<typeof useAuthStore> | null = null;
try {
  authStore = useAuthStore();
} catch {
  authStore = null;
}

const overrideUsername = ref('');
const overridePassword = ref('');
const overrideReason = ref('');
const overrideSubmitting = ref(false);
const overrideError = ref<string | null>(null);

const pillText = computed(() => {
  if (offline === null) return '';
  if (offline.isSyncing) return 'Sinkronisasi…';
  if (!offline.isOnline) {
    return offline.outbox.length > 0 ? `Offline · ${offline.outbox.length} antre` : 'Offline';
  }
  if (offline.lastSyncError !== null) return 'Gagal Sync';
  if (offline.syncableCount > 0) return `Online · ${offline.syncableCount} antre`;
  return 'Online';
});

const pillClass = computed(() => {
  if (offline === null) return '';
  if (offline.isSyncing) return 'border-info/40 bg-info/10 text-info';
  if (offline.statusKey === 'error') return 'border-error/40 bg-error/10 text-error';
  if (offline.statusKey === 'offline') return 'border-warning/40 bg-warning/10 text-warning';
  return 'border-success/40 bg-success/10 text-success';
});

const isAdmin = computed(() => authStore?.user?.role === 'admin');

const togglePanel = (): void => {
  if (offline === null) return;
  offline.panelOpen = !offline.panelOpen;
};

const syncNow = async (): Promise<void> => {
  if (offline === null) return;
  await offline.syncOutbox();
};

const submitOverride = async (): Promise<void> => {
  if (offline === null) return;
  overrideError.value = null;

  if (overrideReason.value.trim().length < 5) {
    overrideError.value = 'Alasan override wajib diisi minimal 5 karakter.';
    return;
  }

  overrideSubmitting.value = true;

  try {
    if (!isAdmin.value && authStore !== null) {
      const username = overrideUsername.value.trim();
      if (username === '' || overridePassword.value === '') {
        overrideError.value = 'Masukkan username dan password admin.';
        return;
      }

      const loggedIn = await authStore.login({
        username,
        password: overridePassword.value,
      });

      if (!loggedIn) {
        overrideError.value = authStore.errorMessage ?? 'Login admin gagal.';
        return;
      }
    }

    const result = await offline.syncWithAdminOverride(overrideReason.value);
    if (result.error !== undefined && result.error !== '') {
      overrideError.value = result.error;
      return;
    }

    overridePassword.value = '';
    overrideReason.value = '';
  } finally {
    overrideSubmitting.value = false;
  }
};

const routeLabel = (channel: string): string => channel.replace('_', ' ');
</script>

<template>
  <div v-if="offline" class="relative">
    <button
      type="button"
      data-testid="offline-status-pill"
      class="flex items-center gap-1.5 rounded-2xl border px-3 py-2 text-[11px] font-bold shadow-sm transition hover:brightness-95"
      :class="pillClass"
      @click="togglePanel"
    >
      <span
        class="h-2 w-2 rounded-full"
        :class="{
          'bg-success': offline.statusKey === 'online',
          'bg-warning animate-pulse': offline.statusKey === 'offline',
          'bg-info animate-pulse': offline.statusKey === 'syncing',
          'bg-error': offline.statusKey === 'error',
        }"
      ></span>
      <span>{{ pillText }}</span>
    </button>

    <div
      v-if="offline.panelOpen"
      data-testid="offline-queue-panel"
      class="absolute right-0 top-full z-50 mt-2 w-80 max-w-[90vw] space-y-3 rounded-2xl border border-custom-border bg-surface p-4 text-xs shadow-2xl"
    >
      <header class="flex items-start justify-between gap-2">
        <div>
          <h3 class="text-sm font-bold">Panel Antrean Offline</h3>
          <p class="text-[10px] text-text-secondary">
            {{ offline.device?.device_code ?? 'Perangkat belum terdaftar' }}
            <template v-if="offline.catalogVersion"> · katalog {{ offline.catalogVersion.slice(0, 8) }}</template>
          </p>
        </div>
        <button
          type="button"
          class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
          @click="offline.panelOpen = false"
        >
          Tutup
        </button>
      </header>

      <div class="grid grid-cols-2 gap-2 text-[10px] text-text-secondary">
        <div class="rounded-xl border border-custom-border/70 p-2">
          <p class="font-semibold text-text-primary">Storage persisten</p>
          <p>{{ offline.storagePersisted ? 'Ya' : 'Best-effort' }}</p>
        </div>
        <div class="rounded-xl border border-custom-border/70 p-2">
          <p class="font-semibold text-text-primary">Bootstrap</p>
          <p>
            {{ offline.catalogCache ? new Date(offline.catalogCache.cached_at).toLocaleTimeString('id-ID') : 'Belum ada' }}
          </p>
        </div>
      </div>

      <div
        v-if="offline.lastSyncError"
        data-testid="offline-sync-error"
        class="rounded-xl border border-error/30 bg-error/5 p-2 text-[10px] font-semibold text-error"
      >
        {{ offline.lastSyncError }}
      </div>

      <div
        v-if="offline.overrideState"
        data-testid="offline-override-banner"
        class="space-y-2 rounded-xl border border-warning/40 bg-warning/10 p-3 text-[11px] text-warning"
      >
        <p class="font-bold">Butuh Admin Override</p>
        <p>{{ offline.overrideState.message }}</p>
        <template v-if="!isAdmin">
          <label class="block">
            <span class="text-[10px] font-semibold">Username admin</span>
            <input
              v-model="overrideUsername"
              data-testid="offline-admin-username"
              autocomplete="off"
              class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1.5 text-xs text-text-primary"
            />
          </label>
          <label class="block">
            <span class="text-[10px] font-semibold">Password admin</span>
            <input
              v-model="overridePassword"
              data-testid="offline-admin-password"
              type="password"
              autocomplete="off"
              class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1.5 text-xs text-text-primary"
            />
          </label>
        </template>
        <label class="block">
          <span class="text-[10px] font-semibold">Alasan override (wajib)</span>
          <input
            v-model="overrideReason"
            data-testid="offline-override-reason"
            maxlength="255"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-2 py-1.5 text-xs text-text-primary"
            placeholder="mis. Perangkat hilang, unggah darurat"
          />
        </label>
        <p v-if="overrideError" class="text-[10px] font-semibold text-error">{{ overrideError }}</p>
        <button
          type="button"
          data-testid="offline-override-submit"
          class="w-full rounded-xl bg-warning px-3 py-2 text-[11px] font-bold text-surface disabled:opacity-40"
          :disabled="overrideSubmitting || offline.isSyncing"
          @click="submitOverride"
        >
          {{ overrideSubmitting ? 'Mengunggah...' : isAdmin ? 'Unggah dengan Override' : 'Masuk Admin & Unggah' }}
        </button>
      </div>

      <div class="max-h-56 space-y-2 overflow-y-auto">
        <p v-if="offline.outbox.length === 0" class="rounded-xl border border-dashed border-custom-border p-3 text-center text-[11px] text-text-secondary">
          Antrean offline kosong.
        </p>
        <div
          v-for="order in offline.outbox"
          :key="order.client_order_uuid"
          data-testid="offline-queue-item"
          class="rounded-xl border border-custom-border p-2.5"
        >
          <div class="flex items-center justify-between gap-2">
            <span class="font-mono text-[10px] font-bold">{{ order.offline_ref_number }}</span>
            <span
              class="rounded-full px-2 py-0.5 text-[9px] font-bold uppercase"
              :class="order.status === 'rejected_validation' ? 'bg-error/10 text-error' : 'bg-warning/10 text-warning'"
            >
              {{ order.status === 'pending' ? 'Menunggu' : order.status === 'failed_retryable' ? 'Gagal · Coba Lagi' : 'Ditolak' }}
            </span>
          </div>
          <div class="mt-1 flex items-center justify-between text-[10px] text-text-secondary">
            <span>{{ routeLabel(order.channel_name) }} · {{ order.payments.map((p) => p.payment_method).join(', ') }}</span>
            <span class="font-bold tabular-nums text-text-primary">{{ formatRupiah(toMinorUnits(order.grand_total)) }}</span>
          </div>
          <p v-if="order.last_error" class="mt-1 text-[10px] font-semibold text-error">{{ order.last_error }}</p>
        </div>
      </div>

      <button
        type="button"
        data-testid="offline-sync-now"
        class="w-full rounded-xl bg-primary px-3 py-2 text-[11px] font-bold text-surface disabled:opacity-40"
        :disabled="offline.isSyncing || !offline.isOnline || offline.syncableCount === 0"
        @click="syncNow"
      >
        {{ offline.isSyncing ? 'Sinkronisasi…' : 'Sinkronkan Sekarang' }}
      </button>

      <p v-if="!offline.isSessionValid" class="text-[10px] font-semibold text-warning">
        Sesi offline sudah melewati batas 24 jam atau belum diverifikasi online.
      </p>
    </div>
  </div>
</template>
