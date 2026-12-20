<script setup lang="ts">
import { computed } from 'vue';
import { STOCK_MODE_LABELS } from '../utils/recipeLabels';
import StatusBadge from './StatusBadge.vue';
import type { RecipeDetail } from '../types/recipe';

const props = defineProps<{
  detail: RecipeDetail;
  /** Admin / manager: the page also renders the cost panel. */
  canManage: boolean;
}>();

const emit = defineEmits<{
  (e: 'open-history'): void;
}>();

const stockModeLabel = computed(() => STOCK_MODE_LABELS[props.detail.stock_mode]);

const versionLabel = computed(() =>
  props.detail.recipe_version > 0 ? `Resep v${props.detail.recipe_version}` : 'Belum ada versi resep',
);
</script>

<template>
  <header class="flex flex-col gap-3">
    <div class="flex items-start justify-between flex-wrap gap-4">
      <div class="min-w-0">
        <h1 class="text-2xl font-extrabold tracking-tight break-words">
          {{ detail.product_name }}
        </h1>
        <p class="text-sm text-text-secondary mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
          <span class="font-semibold text-text-primary">{{ detail.variant_name }}</span>
          <span aria-hidden="true">·</span>
          <span class="font-mono text-xs">{{ detail.variant_sku }}</span>
          <span v-if="detail.outlet_code" aria-hidden="true">·</span>
          <span v-if="detail.outlet_code" class="text-xs">Outlet {{ detail.outlet_code }}</span>
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <StatusBadge :label="stockModeLabel" tone="neutral" />
        <StatusBadge :label="versionLabel" :tone="detail.recipe_version > 0 ? 'info' : 'neutral'" />
        <button
          type="button"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-custom-border bg-white/50 text-[11px] font-bold hover:bg-white transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          @click="emit('open-history')"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
          Riwayat Revisi
        </button>
      </div>
    </div>

    <p class="text-xs text-text-secondary max-w-prose">
      <template v-if="canManage">
        Susun komposisi bahan, pantau HPP dan margin, lalu simpan sebagai versi baru. Setiap
        penyimpanan tercatat di riwayat revisi.
      </template>
      <template v-else>
        Komposisi resep varian ini bersifat baca saja. HPP, harga, dan margin hanya tersedia
        untuk admin dan manager.
      </template>
    </p>
  </header>
</template>
