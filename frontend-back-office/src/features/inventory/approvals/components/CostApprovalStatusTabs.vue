<script setup lang="ts">
import {
  MOVEMENT_REQUEST_STATUS_OPTIONS,
  type MovementRequestStatus,
} from '../types/approval';

defineProps<{
  status: MovementRequestStatus | '';
  pendingCount: number;
}>();

defineEmits<{
  (e: 'update:status', value: MovementRequestStatus | ''): void;
}>();
</script>

<template>
  <div
    role="group"
    aria-label="Filter status pengajuan"
    class="inline-flex flex-wrap items-center gap-1 p-1 rounded-2xl bg-white/40 border border-white/60"
  >
    <button
      v-for="option in MOVEMENT_REQUEST_STATUS_OPTIONS"
      :key="option.value || 'all'"
      type="button"
      :aria-pressed="status === option.value"
      class="px-3.5 py-2 rounded-xl text-xs font-bold transition-colors inline-flex items-center gap-1.5 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
      :class="
        status === option.value
          ? 'bg-primary text-white shadow-sm'
          : 'text-text-secondary hover:bg-white/60 hover:text-text-primary'
      "
      @click="$emit('update:status', option.value)"
    >
      {{ option.label }}
      <span
        v-if="option.value === 'pending' && pendingCount > 0"
        class="px-1.5 py-0.5 rounded-full text-[10px] font-bold leading-none"
        :class="
          status === 'pending'
            ? 'bg-white/90 text-text-primary'
            : 'bg-warning/20 text-text-primary'
        "
        :aria-label="`${pendingCount} pengajuan menunggu`"
      >
        {{ pendingCount > 99 ? '99+' : pendingCount }}
      </span>
    </button>
  </div>
</template>
