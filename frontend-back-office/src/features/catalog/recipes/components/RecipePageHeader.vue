<script setup lang="ts">
import { formatPercentDisplay } from '../utils/percent';

defineProps<{
  /** Null while the setting has not been read (or could not be). */
  targetFoodCost: string | null;
  /** Admin / manager: the target chip is actionable. */
  canManageSetting: boolean;
  /** Admin: the chip is an edit affordance, otherwise a read-only view. */
  canEditSetting: boolean;
}>();

defineEmits<{
  (e: 'open-settings'): void;
}>();
</script>

<template>
  <div class="flex items-start justify-between flex-wrap gap-4">
    <div>
      <h1 class="text-2xl font-extrabold tracking-tight flex items-center gap-2">
        <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
          />
        </svg>
        Resep &amp; HPP
      </h1>
      <p class="text-text-secondary text-sm mt-1">
        Pantau HPP, harga outlet, food cost, dan margin setiap varian menu.
      </p>
    </div>

    <button
      v-if="canManageSetting"
      type="button"
      aria-haspopup="dialog"
      @click="$emit('open-settings')"
      class="group inline-flex items-center gap-3 pl-3 pr-4 py-2 rounded-2xl bg-surface/40 backdrop-blur-xl border border-white/60 hover:border-primary/30 hover:bg-surface/70 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
      :aria-label="
        canEditSetting
          ? `Ubah target food cost, saat ini ${formatPercentDisplay(targetFoodCost)}`
          : `Lihat target food cost, saat ini ${formatPercentDisplay(targetFoodCost)}`
      "
    >
      <span class="w-9 h-9 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <circle cx="12" cy="12" r="9" />
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 7v5l3 2" />
        </svg>
      </span>
      <span class="text-left">
        <span class="block text-[9px] font-bold uppercase tracking-widest text-text-secondary">
          Target food cost
        </span>
        <span class="block text-sm font-extrabold tabular-nums leading-tight">
          {{ formatPercentDisplay(targetFoodCost) }}
        </span>
      </span>
      <svg
        class="w-3.5 h-3.5 text-text-secondary group-hover:text-primary transition-colors"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        viewBox="0 0 24 24"
        aria-hidden="true"
      >
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"
        />
      </svg>
    </button>
  </div>
</template>
