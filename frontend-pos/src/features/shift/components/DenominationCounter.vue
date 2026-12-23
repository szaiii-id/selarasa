<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatRupiah, fromMinorUnits } from '@shared/utils/money';

/** Rupiah denominations supported by the drawer counter. */
const DENOMINATIONS = [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100];

const counts = ref<Record<number, number>>(
  Object.fromEntries(DENOMINATIONS.map((denomination) => [denomination, 0])),
);

const totalMinor = computed(() =>
  DENOMINATIONS.reduce(
    (sum: bigint, denomination: number) =>
      sum + BigInt(denomination) * BigInt(counts.value[denomination] ?? 0),
    0n,
  ),
);

const total = computed(() => fromMinorUnits(totalMinor.value));

const breakdown = computed(() =>
  Object.fromEntries(
    Object.entries(counts.value).filter(([, count]) => Number(count) > 0),
  ),
);

const reset = (): void => {
  counts.value = Object.fromEntries(DENOMINATIONS.map((denomination) => [denomination, 0]));
};

defineExpose({ totalMinor, total, breakdown, reset });
</script>

<template>
  <div class="rounded-2xl border border-custom-border p-4">
    <div class="grid grid-cols-2 gap-2 md:grid-cols-5">
      <label v-for="denomination in DENOMINATIONS" :key="denomination" class="flex items-center gap-2 text-xs">
        <span class="w-20 tabular-nums text-text-secondary">
          {{ formatRupiah(BigInt(denomination) * 100n) }}
        </span>
        <input
          v-model.number="counts[denomination]"
          type="number"
          min="0"
          class="w-16 rounded-lg border border-custom-border bg-surface px-2 py-1 tabular-nums"
        />
      </label>
    </div>
    <p class="mt-3 text-sm font-bold tabular-nums">Total: {{ formatRupiah(totalMinor) }}</p>
  </div>
</template>
