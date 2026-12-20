<script setup lang="ts">
import { computed } from 'vue';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

const props = defineProps<{
  search: string;
  parentId: string;
  isActive: string;
  /** Full category list; only level-0 rows can actually be parents. */
  parentOptions: ProductCategory[];
}>();

const emit = defineEmits<{
  (e: 'update:search', value: string): void;
  (e: 'update:parentId', value: string): void;
  (e: 'update:isActive', value: string): void;
}>();

const rootOptions = computed(() =>
  props.parentOptions.filter((category) => category.parent_id === null),
);

const onSearchInput = (event: Event) => {
  emit('update:search', (event.target as HTMLInputElement).value);
};

const onParentChange = (event: Event) => {
  emit('update:parentId', (event.target as HTMLSelectElement).value);
};

const onStatusChange = (event: Event) => {
  emit('update:isActive', (event.target as HTMLSelectElement).value);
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
          aria-label="Search menu categories"
          placeholder="Search category name…"
          class="w-full pl-11 pr-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        />
      </div>

      <!-- Parent -->
      <div class="relative min-w-[180px]">
        <select
          :value="parentId"
          @change="onParentChange"
          aria-label="Filter by parent category"
          class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        >
          <option value="">All parents</option>
          <option v-for="opt in rootOptions" :key="opt.id" :value="String(opt.id)">
            {{ opt.name }}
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

      <!-- Status -->
      <div class="relative min-w-[150px]">
        <select
          :value="isActive"
          @change="onStatusChange"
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

    </div>
  </div>
</template>
