<script setup lang="ts">
import type { ModifierSelectionType } from '../types/modifier';

defineProps<{
  search: string;
  selectionType: string;
  isActive: string;
}>();

const emit = defineEmits<{
  (e: 'update:search', value: string): void;
  (e: 'update:selectionType', value: string): void;
  (e: 'update:isActive', value: string): void;
}>();

const selectionTypes: { value: ModifierSelectionType | ''; label: string }[] = [
  { value: '', label: 'All types' },
  { value: 'single', label: 'Single choice' },
  { value: 'multiple', label: 'Multiple choice' },
];
</script>

<template>
  <div class="flex flex-wrap gap-3">
    <div class="relative flex-1 min-w-[200px]">
      <svg
        class="w-4 h-4 absolute left-3.5 top-1/2 -translate-y-1/2 text-text-secondary"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        viewBox="0 0 24 24"
        aria-hidden="true"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z" />
      </svg>
      <input
        :value="search"
        type="search"
        placeholder="Search modifier groups..."
        aria-label="Search modifier groups"
        class="w-full pl-10 pr-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        @input="emit('update:search', ($event.target as HTMLInputElement).value)"
      />
    </div>

    <select
      :value="selectionType"
      aria-label="Filter by selection type"
      class="px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      @change="emit('update:selectionType', ($event.target as HTMLSelectElement).value)"
    >
      <option v-for="type in selectionTypes" :key="type.value" :value="type.value">
        {{ type.label }}
      </option>
    </select>

    <select
      :value="isActive"
      aria-label="Filter by active state"
      class="px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      @change="emit('update:isActive', ($event.target as HTMLSelectElement).value)"
    >
      <option value="">All states</option>
      <option value="true">Active</option>
      <option value="false">Inactive</option>
    </select>
  </div>
</template>
