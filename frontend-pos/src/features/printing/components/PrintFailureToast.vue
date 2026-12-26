<script setup lang="ts">
import { usePrintingStore } from '../stores/printingStore';
import { usePrintService } from '../services/printService';

const store = usePrintingStore();
const service = usePrintService();

const retry = (index: number): void => {
  const failure = store.failures[index];
  if (!failure?.job) return;
  void service.retryJob(failure.job);
};

const fallback = (index: number): void => {
  const failure = store.failures[index];
  if (!failure?.job) return;
  void service.fallbackJob(failure.job);
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="store.failures.length > 0"
      data-testid="print-failure-toasts"
      class="fixed bottom-4 right-4 z-[180] flex w-full max-w-sm flex-col gap-2"
    >
      <div
        v-for="(failure, index) in store.failures"
        :key="failure.id"
        role="alert"
        data-testid="print-failure-toast"
        class="rounded-2xl border border-error/30 bg-surface p-4 shadow-2xl"
      >
        <div class="flex items-start justify-between gap-2">
          <div>
            <p class="text-xs font-bold text-error">{{ failure.title }}</p>
            <p class="mt-1 text-[11px] text-text-secondary">{{ failure.message }}</p>
          </div>
          <button
            type="button"
            aria-label="Tutup notifikasi cetak"
            class="text-xs text-text-secondary"
            @click="store.removeFailure(failure.id)"
          >
            ✕
          </button>
        </div>
        <div v-if="failure.job" class="mt-3 flex flex-wrap gap-2">
          <button
            type="button"
            data-testid="print-failure-retry"
            class="rounded-lg bg-primary px-3 py-1.5 text-[10px] font-bold text-white"
            @click="retry(index)"
          >
            Coba Lagi
          </button>
          <button
            v-if="failure.job.preview"
            type="button"
            data-testid="print-failure-browser"
            class="rounded-lg border border-custom-border px-3 py-1.5 text-[10px] font-semibold"
            @click="fallback(index)"
          >
            Cetak via Browser
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
