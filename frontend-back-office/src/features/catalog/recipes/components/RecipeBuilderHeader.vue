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
