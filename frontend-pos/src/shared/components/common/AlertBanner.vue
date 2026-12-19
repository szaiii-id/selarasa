<script setup lang="ts">
withDefaults(
  defineProps<{
    message: string;
    type?: 'error' | 'warning' | 'success';
    dismissible?: boolean;
  }>(),
  {
    dismissible: false,
  },
);

defineEmits<{
  (e: 'dismiss'): void;
}>();
</script>

<template>
  <div 
    class="w-full max-w-xl mb-6 p-4 rounded-2xl flex items-center gap-3 animate-fade-in"
    :class="{
      'bg-error/10 border border-error/20 text-error': type === 'error' || !type,
      'bg-warning/10 border border-warning/20 text-warning': type === 'warning',
      'bg-green-50 border border-green-200 text-green-700': type === 'success'
    }"
    :role="type === 'success' ? 'status' : 'alert'"
  >
    <svg v-if="type === 'error' || !type" class="w-6 h-6 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
    </svg>
    
    <p class="text-sm font-semibold flex-1">{{ message }}</p>

    <button
      v-if="dismissible"
      type="button"
      aria-label="Dismiss message"
      class="shrink-0 p-1 rounded-lg hover:bg-black/5 transition-colors cursor-pointer"
      @click="$emit('dismiss')"
    >
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
      </svg>
    </button>
  </div>
</template>

<style scoped>
.animate-fade-in { animation: fadeIn 0.3s ease-out forwards; }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
</style>