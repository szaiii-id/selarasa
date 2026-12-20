<script setup lang="ts">
import type { ConversionSummary } from '../types/unit';

defineProps<{
  summary: ConversionSummary | null;
  compact?: boolean;
}>();
</script>

<template>
  <div v-if="summary" class="space-y-1" :class="compact ? 'min-w-0' : 'min-w-[200px]'">
    <!-- Bentuk langsung: 1 KARTON = 12 KOTAK -->
    <p class="font-mono text-xs font-bold text-text-primary break-words">
      {{ summary.direct }}
    </p>

    <!-- Ekuivalen ke satuan dasar bahan -->
    <p
      v-if="summary.equivalent"
      class="text-[11px] text-info flex items-start gap-1 leading-snug"
    >
      <svg
        class="w-3 h-3 shrink-0 mt-0.5"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        viewBox="0 0 24 24"
        aria-hidden="true"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      <span>{{ summary.equivalent }}</span>
    </p>

    <!-- Peringatan arah terbalik / tidak konsisten -->
    <p
      v-if="summary.warning"
      role="status"
      class="text-[11px] font-semibold flex items-start gap-1 leading-snug"
      :class="summary.warning === 'reversed' ? 'text-error' : 'text-warning'"
    >
      <svg
        class="w-3 h-3 shrink-0 mt-0.5"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        viewBox="0 0 24 24"
        aria-hidden="true"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
      <span>{{ summary.warningText }}</span>
    </p>

    <!-- Konsisten dengan rantai -->
    <p
      v-else-if="summary.alternate"
      class="text-[11px] text-success flex items-start gap-1 leading-snug"
    >
      <svg
        class="w-3 h-3 shrink-0 mt-0.5"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        viewBox="0 0 24 24"
        aria-hidden="true"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
      </svg>
      <span>{{ summary.alternate }}</span>
    </p>
  </div>

  <span v-else class="text-xs text-disabled">—</span>
</template>
