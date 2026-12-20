<script setup lang="ts">
withDefaults(
  defineProps<{
    canManageSettings?: boolean;
    isRefreshing?: boolean;
  }>(),
  { canManageSettings: false, isRefreshing: false },
);

defineEmits<{
  (e: 'open-settings'): void;
  (e: 'refresh'): void;
}>();
</script>

<template>
  <div class="flex items-start justify-between flex-wrap gap-4">
    <div>
      <h1 class="text-2xl font-extrabold tracking-tight flex items-center gap-2">
        <svg
          class="w-6 h-6 text-primary"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"
          />
        </svg>
        Persetujuan Biaya
      </h1>
      <p class="text-text-secondary text-sm mt-1">
        Tinjau pembelian dengan harga di luar ambang batas sebelum masuk ke ledger.
      </p>
    </div>

    <div class="flex items-center gap-2">
      <button
        type="button"
        :disabled="isRefreshing"
        class="px-4 py-2.5 rounded-xl border border-white/60 bg-white/40 text-text-primary text-sm font-bold hover:bg-white/60 transition inline-flex items-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed"
        @click="$emit('refresh')"
      >
        <svg
          class="w-4 h-4"
          :class="isRefreshing ? 'animate-spin' : ''"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"
          />
        </svg>
        Muat Ulang
      </button>

      <button
        v-if="canManageSettings"
        type="button"
        class="px-4 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition inline-flex items-center gap-2"
        @click="$emit('open-settings')"
      >
        <svg
          class="w-4 h-4"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"
          />
          <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
        </svg>
        Pengaturan Ambang
      </button>
    </div>
  </div>
</template>
