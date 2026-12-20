<script setup lang="ts">
import { useCurrencyFormat } from '@/shared/composables/useCurrencyFormat';
import { formatPercentDisplay } from '../utils/percent';
import {
  COST_STATUS_LABELS,
  COST_STATUS_TONES,
  MARGIN_STATUS_LABELS,
  MARGIN_STATUS_TONES,
  STOCK_MODE_LABELS,
} from '../utils/recipeLabels';
import type { RecipeOverviewRow } from '../types/recipe';
import StatusBadge from './StatusBadge.vue';

const props = defineProps<{
  rows: RecipeOverviewRow[];
  isLoading: boolean;
  errorMessage: string | null;
  /** False for the inventory role: every cost, price and margin field is hidden. */
  canViewFinancials: boolean;
}>();

defineEmits<{
  (e: 'retry'): void;
}>();

const { formatCurrency } = useCurrencyFormat();

// ==========================================
// DISPLAY HELPERS
// ==========================================
const stockModeLabel = (row: RecipeOverviewRow): string =>
  STOCK_MODE_LABELS[row.stock_mode];

const costStatusLabel = (row: RecipeOverviewRow): string =>
  row.summary ? COST_STATUS_LABELS[row.summary.cost_status] : '';

const costStatusTone = (row: RecipeOverviewRow) =>
  row.summary ? COST_STATUS_TONES[row.summary.cost_status] : 'neutral';

const marginStatusLabel = (row: RecipeOverviewRow): string =>
  row.summary ? MARGIN_STATUS_LABELS[row.summary.margin_status] : '';

const marginStatusTone = (row: RecipeOverviewRow) =>
  row.summary ? MARGIN_STATUS_TONES[row.summary.margin_status] : 'neutral';

const recipeLabel = (row: RecipeOverviewRow): string => {
  if (!row.has_recipe) return 'Belum ada resep';
  return row.recipe_version > 0 ? `Resep v${row.recipe_version}` : 'Resep tersedia';
};

/** Decimal string for display, or an en dash when it cannot be evaluated. */
const money = (value: string | null | undefined): string => {
  if (value === null || value === undefined || value.trim() === '') return '–';
  const numeric = Number(value);
  return Number.isFinite(numeric) ? formatCurrency(numeric) : '–';
};

/** HPP is the complete total, or the known subtotal while costing is incomplete. */
const hppValue = (row: RecipeOverviewRow): string | null => {
  if (!row.summary) return null;
  return row.summary.total_hpp ?? row.summary.known_hpp_subtotal;
};

const hppIsPartial = (row: RecipeOverviewRow): boolean =>
  Boolean(row.summary) && row.summary?.total_hpp === null;

const actionLabel = (row: RecipeOverviewRow): string =>
  props.canViewFinancials
    ? `Atur resep ${row.product_name} ${row.variant_name}`
    : `Lihat resep ${row.product_name} ${row.variant_name}`;
</script>

<template>
  <!-- Loading (first page only) -->
  <div v-if="isLoading && rows.length === 0" class="p-12 text-center">
    <div
      class="inline-block w-8 h-8 rounded-full border-2 border-primary border-t-transparent animate-spin"
      aria-hidden="true"
    ></div>
    <p class="text-xs text-text-secondary mt-3">Memuat ringkasan resep…</p>
  </div>

  <!-- Error -->
  <div v-else-if="errorMessage" class="p-12 text-center" role="alert">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-error/10 text-error mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
        />
      </svg>
    </div>
    <p class="text-sm font-semibold text-error">{{ errorMessage }}</p>
    <button
      type="button"
      @click="$emit('retry')"
      class="mt-4 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold hover:opacity-90 transition"
    >
      Coba lagi
    </button>
  </div>

  <!-- Empty -->
  <div v-else-if="rows.length === 0" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-primary/10 text-primary mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
        />
      </svg>
    </div>
    <p class="text-sm font-bold">Tidak ada varian yang cocok</p>
    <p class="text-xs text-text-secondary mt-1">
      Coba ubah kata kunci atau hapus beberapa filter.
    </p>
  </div>

  <template v-else>
    <!-- ========================================== -->
    <!-- DESKTOP TABLE                              -->
    <!-- ========================================== -->
    <div class="hidden lg:block overflow-x-auto">
      <table class="w-full text-sm" :class="canViewFinancials ? 'min-w-[1040px]' : 'min-w-[720px]'">
        <caption class="sr-only">
          Daftar varian menu dengan status resep{{ canViewFinancials ? ', HPP, harga outlet, food cost dan status margin' : '' }}
        </caption>
        <thead>
          <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
            <th scope="col" class="text-left px-6 py-4 font-bold">Produk</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Varian</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Kategori</th>
            <th scope="col" class="text-left px-6 py-4 font-bold w-32">Stok</th>
            <th scope="col" class="text-left px-6 py-4 font-bold w-44">Resep</th>
            <template v-if="canViewFinancials">
              <th scope="col" class="text-right px-6 py-4 font-bold w-32">HPP</th>
              <th scope="col" class="text-right px-6 py-4 font-bold w-32">Harga outlet</th>
              <th scope="col" class="text-right px-6 py-4 font-bold w-28">Food cost</th>
              <th scope="col" class="text-left px-6 py-4 font-bold w-40">Margin</th>
            </template>
            <th v-else scope="col" class="text-left px-6 py-4 font-bold w-24">Bahan</th>
            <th scope="col" class="text-right px-6 py-4 font-bold w-36">Aksi</th>
          </tr>
        </thead>

        <tbody class="divide-y divide-white/60">
          <tr v-for="row in rows" :key="row.variant_id" class="hover:bg-white/40 transition align-top">
            <!-- Product -->
            <td class="px-6 py-4">
              <p class="font-bold">{{ row.product_name }}</p>
              <p class="text-[10px] text-text-secondary font-mono mt-0.5">{{ row.product_sku }}</p>
            </td>

            <!-- Variant -->
            <td class="px-6 py-4">
              <p class="text-xs font-semibold">{{ row.variant_name }}</p>
              <p class="text-[10px] text-text-secondary font-mono mt-0.5">{{ row.variant_sku }}</p>
            </td>

            <!-- Category -->
            <td class="px-6 py-4 text-xs text-text-secondary">
              {{ row.category_name ?? 'Tanpa kategori' }}
            </td>

            <!-- Stock mode -->
            <td class="px-6 py-4">
              <StatusBadge :label="stockModeLabel(row)" tone="neutral" />
            </td>

            <!-- Recipe status -->
            <td class="px-6 py-4">
              <div class="flex flex-col items-start gap-1">
                <StatusBadge
                  :label="recipeLabel(row)"
                  :tone="row.has_recipe ? 'success' : 'neutral'"
                />
                <StatusBadge v-if="!row.is_active" label="Varian nonaktif" tone="neutral" />
              </div>
            </td>

            <!-- Financial columns (admin / manager only) -->
            <template v-if="canViewFinancials">
              <td class="px-6 py-4 text-right text-xs font-semibold tabular-nums whitespace-nowrap">
                {{ money(hppValue(row)) }}
                <span v-if="hppIsPartial(row)" class="block text-[9px] font-medium text-warning">
                  sebagian
                </span>
              </td>

              <td class="px-6 py-4 text-right text-xs font-semibold tabular-nums whitespace-nowrap">
                {{ money(row.summary?.outlet_price) }}
              </td>

              <td class="px-6 py-4 text-right text-xs font-semibold tabular-nums whitespace-nowrap">
                {{ formatPercentDisplay(row.summary?.food_cost_percent) }}
                <span class="block text-[9px] font-medium text-text-secondary">
                  target {{ formatPercentDisplay(row.summary?.target_food_cost_percent) }}
                </span>
              </td>

              <td class="px-6 py-4">
                <div class="flex flex-col items-start gap-1">
                  <StatusBadge :label="marginStatusLabel(row)" :tone="marginStatusTone(row)" />
                  <span class="text-[10px] text-text-secondary tabular-nums">
                    {{ money(row.summary?.gross_margin) }}
                  </span>
                </div>
              </td>
            </template>

            <!-- Ingredient count (inventory) -->
            <td v-else class="px-6 py-4 text-xs text-text-secondary">
              {{ row.items.length }} bahan
            </td>

            <!-- Action -->
            <td class="px-6 py-4 text-right">
              <RouterLink
                :to="`/catalog/variants/${row.variant_id}/recipe`"
                :aria-label="actionLabel(row)"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"
                  />
                </svg>
                {{ canViewFinancials ? 'Atur Resep' : 'Lihat Resep' }}
              </RouterLink>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- ========================================== -->
    <!-- MOBILE CARDS                               -->
    <!-- ========================================== -->
    <ul class="lg:hidden divide-y divide-white/60">
      <li v-for="row in rows" :key="row.variant_id" class="p-4 space-y-3">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="font-bold truncate">{{ row.product_name }}</p>
            <p class="text-[10px] text-text-secondary font-mono">{{ row.product_sku }}</p>
          </div>
          <StatusBadge
            :label="row.is_active ? 'Aktif' : 'Nonaktif'"
            :tone="row.is_active ? 'success' : 'neutral'"
          />
        </div>

        <p class="text-xs">
          <span class="font-semibold">{{ row.variant_name }}</span>
          <span class="text-text-secondary"> · {{ row.variant_sku }}</span>
        </p>

        <div class="flex flex-wrap gap-1.5">
          <StatusBadge :label="stockModeLabel(row)" tone="neutral" />
          <StatusBadge :label="recipeLabel(row)" :tone="row.has_recipe ? 'success' : 'neutral'" />
          <StatusBadge :label="`${row.items.length} bahan`" tone="neutral" />
          <StatusBadge v-if="row.category_name" :label="row.category_name" tone="neutral" />
        </div>

        <dl v-if="canViewFinancials && row.summary" class="grid grid-cols-2 gap-2 text-xs">
          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] uppercase tracking-wider text-text-secondary font-bold">HPP</dt>
            <dd class="font-bold tabular-nums mt-0.5">{{ money(hppValue(row)) }}</dd>
          </div>
          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] uppercase tracking-wider text-text-secondary font-bold">Harga outlet</dt>
            <dd class="font-bold tabular-nums mt-0.5">{{ money(row.summary.outlet_price) }}</dd>
          </div>
          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] uppercase tracking-wider text-text-secondary font-bold">Food cost</dt>
            <dd class="font-bold tabular-nums mt-0.5">
              {{ formatPercentDisplay(row.summary.food_cost_percent) }}
            </dd>
            <dd class="text-[9px] text-text-secondary">
              target {{ formatPercentDisplay(row.summary.target_food_cost_percent) }}
            </dd>
          </div>
          <div class="rounded-xl bg-white/50 border border-white/60 p-2.5">
            <dt class="text-[9px] uppercase tracking-wider text-text-secondary font-bold">Margin</dt>
            <dd class="mt-1">
              <StatusBadge :label="marginStatusLabel(row)" :tone="marginStatusTone(row)" />
            </dd>
          </div>
        </dl>

        <p v-else-if="!canViewFinancials" class="text-[11px] text-text-secondary">
          Status HPP: <StatusBadge :label="costStatusLabel(row)" :tone="costStatusTone(row)" />
        </p>

        <RouterLink
          :to="`/catalog/variants/${row.variant_id}/recipe`"
          :aria-label="actionLabel(row)"
          class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-primary bg-primary/10 hover:bg-primary/15 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        >
          {{ canViewFinancials ? 'Atur Resep' : 'Lihat Resep' }}
        </RouterLink>
      </li>
    </ul>
  </template>
</template>
