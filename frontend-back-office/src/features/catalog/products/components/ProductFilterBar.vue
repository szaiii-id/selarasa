<script setup lang="ts">
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

defineProps<{
  search: string;
  categoryId: string;
  stockMode: string;
  isActive: string;
  isAvailable: string;
  /** Whole category list; subcategories are offered too (a product can sit in either). */
  categoryOptions: ProductCategory[];
}>();

const emit = defineEmits<{
  (e: 'update:search', value: string): void;
  (e: 'update:categoryId', value: string): void;
  (e: 'update:stockMode', value: string): void;
  (e: 'update:isActive', value: string): void;
  (e: 'update:isAvailable', value: string): void;
}>();

const onSearchInput = (event: Event) => {
  emit('update:search', (event.target as HTMLInputElement).value);
};

const onSelect = (
  event: Event,
  key: 'categoryId' | 'stockMode' | 'isActive' | 'isAvailable',
) => {
  const value = (event.target as HTMLSelectElement).value;

  // Typed emit: a dynamic key cannot satisfy the overload union.
  switch (key) {
    case 'categoryId':
      emit('update:categoryId', value);
      break;
    case 'stockMode':
      emit('update:stockMode', value);
      break;
    case 'isActive':
      emit('update:isActive', value);
      break;
    case 'isAvailable':
      emit('update:isAvailable', value);
      break;
  }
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
          aria-label="Search menu products"
          placeholder="Search product or SKU…"
          class="w-full pl-11 pr-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        />
      </div>

      <!-- Category -->
      <div class="relative min-w-[180px]">
        <select
          :value="categoryId"
          @change="onSelect($event, 'categoryId')"
          aria-label="Filter by category"
          class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        >
          <option value="">All categories</option>
          <option v-for="option in categoryOptions" :key="option.id" :value="String(option.id)">
            {{ option.parent_id === null ? option.name : `↳ ${option.name}` }}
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

      <!-- Stock mode -->
      <div class="relative min-w-[150px]">
        <select
          :value="stockMode"
          @change="onSelect($event, 'stockMode')"
          aria-label="Filter by stock mode"
          class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        >
          <option value="">All stock modes</option>
          <option value="recipe">Recipe</option>
          <option value="direct">Direct</option>
          <option value="none">None</option>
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

      <!-- Active -->
      <div class="relative min-w-[140px]">
        <select
          :value="isActive"
          @change="onSelect($event, 'isActive')"
          aria-label="Filter by status"
          class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        >
          <option value="">All status</option>
          <option value="true">Active</option>
          <option value="false">Inactive</option>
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

      <!-- Available -->
      <div class="relative min-w-[150px]">
        <select
          :value="isAvailable"
          @change="onSelect($event, 'isAvailable')"
          aria-label="Filter by availability"
          class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        >
          <option value="">All availability</option>
          <option value="true">Available</option>
          <option value="false">Sold out</option>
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
