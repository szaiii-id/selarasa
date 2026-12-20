<script setup lang="ts">
defineProps<{
  /** False for read-only roles (inventory): the Tambah button is hidden. */
  canWrite: boolean;
}>();

defineEmits<{
  (e: 'add'): void;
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
            d="M7 7h.01M7 3h5a2 2 0 012 2v14a2 2 0 01-2 2H7a2 2 0 01-2-2V5a2 2 0 012-2zm10 4l-3 3 3 3"
          />
        </svg>
        Menu Categories
      </h1>
      <p class="text-text-secondary text-sm mt-1">
        Group the menu into parent categories and subcategories
      </p>
    </div>

    <button
      v-if="canWrite"
      type="button"
      @click="$emit('add')"
      class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition flex items-center gap-2"
    >
      <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
      </svg>
      Add Category
    </button>
  </div>
</template>
