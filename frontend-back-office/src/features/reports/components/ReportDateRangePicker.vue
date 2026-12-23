<script setup lang="ts">
import { ref, watch } from 'vue';
import type { ReportFilters, ReportPreset } from '@shared/types/report';

const props = defineProps<{
  filters: ReportFilters;
  isLoading: boolean;
}>();

const emit = defineEmits<{
  (e: 'change', filters: ReportFilters): void;
}>();

const presets: Array<{ value: ReportPreset; label: string }> = [
  { value: 'today', label: 'Hari Ini' },
  { value: '7d', label: '7 Hari' },
  { value: '30d', label: '30 Hari' },
  { value: 'this_month', label: 'Bulan Ini' },
  { value: 'custom', label: 'Custom' },
];

const preset = ref<ReportPreset>(props.filters.preset ?? 'today');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');

watch(
  () => props.filters,
  (next) => {
    preset.value = next.preset ?? 'today';
    dateFrom.value = next.date_from ?? '';
    dateTo.value = next.date_to ?? '';
  },
  { deep: true },
);

const selectPreset = (value: ReportPreset): void => {
  preset.value = value;

  if (value !== 'custom') {
    emit('change', { preset: value });
  }
};

const applyCustom = (): void => {
  if (dateFrom.value === '' || dateTo.value === '') return;

  emit('change', {
    preset: 'custom',
    date_from: dateFrom.value,
    date_to: dateTo.value,
  });
};
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <button
      v-for="option in presets"
      :key="option.value"
      type="button"
      class="rounded-xl border px-3 py-1.5 text-[11px] font-semibold transition"
      :class="preset === option.value
        ? 'border-primary bg-primary/10 text-primary'
        : 'border-custom-border text-text-secondary hover:bg-white/60'"
      :disabled="isLoading"
      @click="selectPreset(option.value)"
    >
      {{ option.label }}
    </button>

    <template v-if="preset === 'custom'">
      <input v-model="dateFrom" type="date" class="rounded-xl border border-custom-border bg-surface px-2 py-1.5 text-[11px]" />
      <span class="text-[11px] text-text-secondary">s.d.</span>
      <input v-model="dateTo" type="date" class="rounded-xl border border-custom-border bg-surface px-2 py-1.5 text-[11px]" />
      <button
        type="button"
        class="rounded-xl bg-primary px-3 py-1.5 text-[11px] font-bold text-surface disabled:opacity-40"
        :disabled="dateFrom === '' || dateTo === ''"
        @click="applyCustom"
      >
        Terapkan
      </button>
    </template>
  </div>
</template>
