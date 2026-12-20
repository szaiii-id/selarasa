<script setup lang="ts">
import { computed } from 'vue';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';
import type { CostStatus, MarginStatus } from '../types/recipe';

const props = defineProps<{
  search: string;
  categoryId: string;
  stockMode: string;
  isActive: string;
  hasRecipe: string;
  costStatus: string;
  marginStatus: string;
  /** Whole category list; subcategories are offered too. */
  categoryOptions: ProductCategory[];
  /** False for inventory: financial filters are never rendered nor sent. */
  canViewFinancials: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:search', value: string): void;
  (e: 'update:categoryId', value: string): void;
  (e: 'update:stockMode', value: string): void;
  (e: 'update:isActive', value: string): void;
  (e: 'update:hasRecipe', value: string): void;
  (e: 'update:costStatus', value: string): void;
  (e: 'update:marginStatus', value: string): void;
}>();

type SelectKey =
  | 'categoryId'
  | 'stockMode'
  | 'isActive'
  | 'hasRecipe'
  | 'costStatus'
  | 'marginStatus';

interface SelectConfig {
  key: SelectKey;
  ariaLabel: string;
  allLabel: string;
  widthClass: string;
  options: { value: string; label: string }[];
}

const COST_STATUS_OPTIONS: { value: CostStatus; label: string }[] = [
  { value: 'complete', label: 'HPP lengkap' },
  { value: 'incomplete', label: 'HPP belum lengkap' },
  { value: 'missing_recipe', label: 'Belum ada resep' },
  { value: 'not_applicable', label: 'Tidak berlaku' },
];

const MARGIN_STATUS_OPTIONS: { value: MarginStatus; label: string }[] = [
  { value: 'healthy', label: 'Sehat' },
  { value: 'warning', label: 'Melebihi target' },
  { value: 'negative', label: 'Margin negatif' },
  { value: 'pricing_missing', label: 'Harga belum diatur' },
  { value: 'unpriced', label: 'Harga nol' },
  { value: 'incomplete', label: 'HPP belum lengkap' },
  { value: 'not_applicable', label: 'Tidak berlaku' },
];

const selects = computed<SelectConfig[]>(() => {
  const list: SelectConfig[] = [
    {
      key: 'categoryId',
      ariaLabel: 'Filter berdasarkan kategori',
      allLabel: 'Semua kategori',
      widthClass: 'min-w-[180px]',
      options: props.categoryOptions.map((category) => ({
        value: String(category.id),
        label: category.parent_id === null ? category.name : `↳ ${category.name}`,
      })),
    },
    {
      key: 'stockMode',
      ariaLabel: 'Filter berdasarkan mode stok',
      allLabel: 'Semua mode stok',
      widthClass: 'min-w-[160px]',
      options: [
        { value: 'recipe', label: 'Resep' },
        { value: 'direct', label: 'Langsung' },
        { value: 'none', label: 'Tanpa stok' },
      ],
    },
    {
      key: 'isActive',
      ariaLabel: 'Filter berdasarkan status varian',
      allLabel: 'Semua status',
      widthClass: 'min-w-[140px]',
      options: [
        { value: 'true', label: 'Aktif' },
        { value: 'false', label: 'Nonaktif' },
      ],
    },
    {
      key: 'hasRecipe',
      ariaLabel: 'Filter berdasarkan ketersediaan resep',
      allLabel: 'Semua resep',
      widthClass: 'min-w-[160px]',
      options: [
        { value: 'true', label: 'Punya resep' },
        { value: 'false', label: 'Belum punya resep' },
      ],
    },
  ];

  if (props.canViewFinancials) {
    list.push(
      {
        key: 'costStatus',
        ariaLabel: 'Filter berdasarkan status HPP',
        allLabel: 'Semua status HPP',
        widthClass: 'min-w-[180px]',
        options: COST_STATUS_OPTIONS,
      },
      {
        key: 'marginStatus',
        ariaLabel: 'Filter berdasarkan status margin',
        allLabel: 'Semua status margin',
        widthClass: 'min-w-[180px]',
        options: MARGIN_STATUS_OPTIONS,
      },
    );
  }

  return list;
});

const values = computed<Record<SelectKey, string>>(() => ({
  categoryId: props.categoryId,
  stockMode: props.stockMode,
  isActive: props.isActive,
  hasRecipe: props.hasRecipe,
  costStatus: props.costStatus,
  marginStatus: props.marginStatus,
}));

const emitUpdate: Record<SelectKey, (value: string) => void> = {
  categoryId: (value) => emit('update:categoryId', value),
  stockMode: (value) => emit('update:stockMode', value),
  isActive: (value) => emit('update:isActive', value),
  hasRecipe: (value) => emit('update:hasRecipe', value),
  costStatus: (value) => emit('update:costStatus', value),
  marginStatus: (value) => emit('update:marginStatus', value),
};

const onChange = (key: SelectKey, event: Event): void => {
  emitUpdate[key]((event.target as HTMLSelectElement).value);
};

const onSearchInput = (event: Event): void => {
  emit('update:search', (event.target as HTMLInputElement).value);
};
</script>

<template>
  <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl p-5 shadow-sm">
    <div class="flex flex-wrap gap-3">

      <!-- Search -->
      <div class="flex-1 min-w-[220px] relative">
        <svg
          class="absolute left-4 top-1/2 -translate-y-1/2 w-4 h-4 text-disabled pointer-events-none"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"
          />
        </svg>
        <input
          type="text"
          :value="search"
          @input="onSearchInput"
          aria-label="Cari produk, varian, atau SKU"
          placeholder="Cari produk, varian, atau SKU…"
          class="w-full pl-11 pr-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        />
      </div>

      <!-- Selects -->
      <div v-for="select in selects" :key="select.key" class="relative" :class="select.widthClass">
        <select
          :value="values[select.key]"
          @change="onChange(select.key, $event)"
          :aria-label="select.ariaLabel"
          class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        >
          <option value="">{{ select.allLabel }}</option>
          <option v-for="option in select.options" :key="option.value" :value="option.value">
            {{ option.label }}
          </option>
        </select>
        <svg
          class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-disabled pointer-events-none"
          fill="none"
          stroke="currentColor"
          stroke-width="2.5"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
        </svg>
      </div>

    </div>
  </div>
</template>
