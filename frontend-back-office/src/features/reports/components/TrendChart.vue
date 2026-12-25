<script setup lang="ts">
import { computed } from 'vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';

export interface TrendChartPoint {
  bucket: string;
  label: string;
  grand_total?: string | null;
  net_waste_qty?: string | null;
  order_count?: number;
}

/**
 * Dependency-free SVG bar chart: heights use Number() only for geometry,
 * every displayed amount comes from the API decimal string. Supports the
 * financial trend and the inventory waste quantity trend.
 */
const props = withDefaults(
  defineProps<{
    points: TrendChartPoint[];
    metric?: 'grand_total' | 'net_waste_qty';
    ariaLabel?: string;
    valueSuffix?: string;
  }>(),
  { metric: 'grand_total', ariaLabel: 'Tren laporan', valueSuffix: '' },
);

const formatWasteQty = (value: string | null | undefined): string => {
  const parsed = Number(value ?? '0');
  const safe = Number.isFinite(parsed) ? parsed : 0;
  return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 }).format(safe);
};

const metricValue = (point: TrendChartPoint): string =>
  props.metric === 'net_waste_qty'
    ? (point.net_waste_qty ?? '0.0000')
    : (point.grand_total ?? '0.00');

const metricHeightValue = (point: TrendChartPoint): number => {
  if (props.metric === 'net_waste_qty') {
    const parsed = Number(point.net_waste_qty ?? '0');
    return Number.isFinite(parsed) ? parsed : 0;
  }

  try {
    return Number(toMinorUnits(point.grand_total ?? '0.00'));
  } catch {
    return 0;
  }
};

const bars = computed(() => {
  const maximum = Math.max(1, ...props.points.map((point) => metricHeightValue(point)));
  const width = 100 / Math.max(props.points.length, 1);

  return props.points.map((point, index) => {
    const value = metricHeightValue(point);
    const raw = metricValue(point);

    return {
      key: point.bucket,
      label: point.label,
      x: index * width + width * 0.15,
      width: width * 0.7,
      height: Math.max(value > 0 ? 1 : 0, (value / maximum) * 38),
      amount:
        props.metric === 'net_waste_qty'
          ? `${formatWasteQty(raw)}${props.valueSuffix ? ` ${props.valueSuffix}` : ''}`
          : formatRupiah(toMinorUnits(raw)),
      meta: point.order_count !== undefined ? `${point.order_count} order` : '',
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
    <svg
      viewBox="0 0 100 40"
      preserveAspectRatio="none"
      class="h-40 w-full"
      role="img"
      :aria-label="ariaLabel"
    >
      <rect
        v-for="bar in bars"
        :key="bar.key"
        :x="bar.x"
        :y="40 - bar.height"
        :width="bar.width"
        :height="bar.height"
        class="fill-primary/70 hover:fill-primary"
      >
        <title>{{ [bar.label, bar.amount, bar.meta].filter(Boolean).join(' · ') }}</title>
      </rect>
    </svg>

    <div class="mt-1 flex justify-between text-[9px] text-text-secondary">
      <span v-for="point in labels" :key="point.bucket">{{ point.label }}</span>
    </div>
  </div>
</template>
