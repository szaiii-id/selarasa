<script setup lang="ts">
defineProps<{
  currentPage: number;
  lastPage: number;
  total: number;
}>();

const emit = defineEmits<{
  (e: 'prev'): void;
  (e: 'next'): void;
}>();
</script>

<template>
  <div class="flex items-center justify-between gap-4 px-5 py-4 border-t border-white/60">
    <p class="text-xs text-text-secondary">
      Page <strong class="text-text-primary">{{ currentPage }}</strong> of
      <strong class="text-text-primary">{{ lastPage }}</strong>
      &middot; {{ total }} groups
    </p>

    <div class="flex gap-2">
      <button
        type="button"
        :disabled="currentPage <= 1"
        class="px-4 py-2 rounded-xl border border-custom-border text-xs font-semibold hover:bg-white/60 transition disabled:opacity-40 disabled:cursor-not-allowed"
        @click="emit('prev')"
      >
        Previous
      </button>
      <button
        type="button"
        :disabled="currentPage >= lastPage"
        class="px-4 py-2 rounded-xl border border-custom-border text-xs font-semibold hover:bg-white/60 transition disabled:opacity-40 disabled:cursor-not-allowed"
        @click="emit('next')"
      >
        Next
      </button>
    </div>
  </div>
</template>
