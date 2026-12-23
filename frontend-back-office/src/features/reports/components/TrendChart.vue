<script setup lang="ts">
import { computed } from 'vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import type { ReportTrendPoint } from '@shared/types/report';

/**
 * Dependency-free SVG bar chart: heights use Number() only for geometry,
 * every displayed amount comes from the bcmath string.
 */
const props = defineProps<{ points: ReportTrendPoint[] }>();

const bars = computed(() => {
  const maximum = Math.max(1, ...props.points.map((point) => Number(toMinorUnits(point.grand_total))));
  const width = 100 / Math.max(props.points.length, 1);

  return props.points.map((point, index) => {
    const value = Number(toMinorUnits(point.grand_total));

    return {
      key: point.bucket,
      label: point.label,
      x: index * width + width * 0.15,
      width: width * 0.7,
      height: Math.max(value > 0 ? 1 : 0, (value / maximum) * 38),
      amount: formatRupiah(toMinorUnits(point.grand_total)),
      orderCount: point.order_count,
    };
  });
});

const labels = computed(() => {
  const step = Math.max(1, Math.ceil(props.points.length / 8));

  return props.points.filter((_, index) => index % step === 0);
});
</script>

<template>
  <div class="w-full" data-testid="trend-chart">
    <svg viewBox="0 0 100 40" preserveAspectRatio="none" class="h-40 w-full" role="img" aria-label="Tren penjualan">
      <rect
        v-for="bar in bars"
        :key="bar.key"
        :x="bar.x"
        :y="40 - bar.height"
        :width="bar.width"
        :height="bar.height"
        class="fill-primary/70 hover:fill-primary"
      >
        <title>{{ bar.label }} · {{ bar.amount }} · {{ bar.orderCount }} order</title>
      </rect>
    </svg>

    <div class="mt-1 flex justify-between text-[9px] text-text-secondary">
      <span v-for="point in labels" :key="point.bucket">{{ point.label }}</span>
    </div>
  </div>
</template>
