<script setup lang="ts">
import { useOfflineStore } from '../stores/offlineStore';

const offline = useOfflineStore();
</script>

<template>
  <Teleport to="body">
    <div
      v-if="offline.guardState"
      data-testid="offline-guard-modal"
      class="fixed inset-0 z-[300] flex items-center justify-center bg-black/50 p-4 backdrop-blur-sm"
    >
      <div
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="offline-guard-title"
        class="w-full max-w-md space-y-4 rounded-2xl bg-surface p-6 shadow-2xl"
      >
        <h2 id="offline-guard-title" class="text-base font-black">
          {{ offline.guardState.action }} diblokir
        </h2>
        <p class="text-xs text-text-secondary">
          Masih ada
          <strong data-testid="offline-guard-count">{{ offline.guardState.pendingCount }}</strong>
          transaksi offline yang belum tersinkronisasi. Sinkronkan terlebih dahulu agar tidak ada
          data penjualan atau uang yang hilang.
        </p>
        <div
          v-if="offline.lastSyncError"
          class="rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] font-semibold text-error"
        >
          {{ offline.lastSyncError }}
        </div>
        <div class="flex flex-col gap-2">
          <button
            type="button"
            data-testid="offline-guard-sync"
            class="w-full rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-40"
            :disabled="offline.isSyncing"
            @click="offline.syncNowFromGuard()"
          >
            {{ offline.isSyncing ? 'Sinkronisasi…' : 'Sinkronkan Sekarang' }}
          </button>
          <button
            type="button"
            data-testid="offline-guard-close"
            class="w-full rounded-xl border border-custom-border px-4 py-2.5 text-xs font-semibold"
            @click="offline.closeGuard()"
          >
            Tutup
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
