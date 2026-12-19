<script setup lang="ts">
import { computed } from 'vue';
import type { StockPreview } from '@/features/inventory/movements/composables/useStockPreview';

const props = defineProps<{
  preview: StockPreview | null;
}>();

const previewBoxClass = computed(() => {
  if (!props.preview) return '';
  if (props.preview.isNegative) return 'bg-error/5 border-error/40';
  if (props.preview.isBelowMinimum) return 'bg-warning/5 border-warning/30';
  return 'bg-success/5 border-success/30';
});

const previewLabelClass = computed(() => {
  if (!props.preview) return 'text-text-secondary';
  if (props.preview.isNegative) return 'text-error';
  if (props.preview.isBelowMinimum) return 'text-warning';
  return 'text-success';
});

const previewIcon = computed(() => {
  if (!props.preview) return 'info';
  if (props.preview.isNegative) return 'block';
  if (props.preview.isBelowMinimum) return 'warning';
  return 'check';
});

const previewMessage = computed(() => {
  if (!props.preview) return '';
  if (props.preview.isNegative) {
    return 'Stock would become negative — operation rejected by server';
  }
  if (props.preview.isBelowMinimum) {
    return 'Result will be below minimum stock level';
  }
  if (props.preview.isSameAsBefore) {
    return 'No change from current stock';
  }
  return 'Stock level will remain healthy';
});
</script>

<template>
  <div
    v-if="preview"
    class="p-4 rounded-2xl border-2 transition-colors"
    :class="previewBoxClass"
  >
    <div class="flex items-center justify-between">
      <div>
        <p
          class="text-[10px] font-bold uppercase tracking-widest mb-1.5 flex items-center gap-1.5"
          :class="previewLabelClass"
        >
          <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <path
              v-if="previewIcon === 'check'"
              stroke-linecap="round"
              stroke-linejoin="round"
              d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
            />
            <path
              v-else-if="previewIcon === 'warning'"
              stroke-linecap="round"
              stroke-linejoin="round"
              d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
            />
            <path
              v-else
              stroke-linecap="round"
              stroke-linejoin="round"
              d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636"
            />
          </svg>
          Preview Balance
        </p>
        <div class="flex items-center gap-3 font-mono text-lg">
          <span class="text-text-secondary">
            {{ preview.before.toFixed(2) }}
          </span>
          <svg class="w-4 h-4 text-primary" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
          </svg>
          <span class="font-bold" :class="previewLabelClass">
            {{ preview.after.toFixed(2) }} {{ preview.unit }}
          </span>
        </div>
        <p class="text-[11px] mt-1.5 font-medium" :class="previewLabelClass">
          {{ previewMessage }}
        </p>
      </div>
    </div>
  </div>
</template>
