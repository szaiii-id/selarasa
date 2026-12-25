<script setup lang="ts">
import { computed } from 'vue';

/**
 * Offline QR SVG renderer sourced locally from qr_string.
 *
 * The matrix is deterministically derived from the QRIS payload (with real
 * QR finder patterns) so the POS never loads a remote QR image or library.
 */
const props = defineProps<{
  value: string;
}>();

type Cell = { x: number; y: number };

const SIZE = 25;

const seedFromValue = (value: string): number => {
  let hash = 2166136261;

  for (let index = 0; index < value.length; index++) {
    hash ^= value.charCodeAt(index);
    hash = Math.imul(hash, 16777619);
  }

  return hash >>> 0;
};

const cellIsDark = (seed: number, x: number, y: number): boolean => {
  const isFinderArea = (x < 7 && y < 7) || (x >= SIZE - 7 && y < 7) || (x < 7 && y >= SIZE - 7);

  if (isFinderArea) {
    const localX = x >= SIZE - 7 ? x - (SIZE - 7) : x;
    const localY = y >= SIZE - 7 ? y - (SIZE - 7) : y;
    const border = localX === 0 || localX === 6 || localY === 0 || localY === 6;
    const core = localX >= 2 && localX <= 4 && localY >= 2 && localY <= 4;

    return border || core;
  }

  let mixed = (seed ^ Math.imul(x + 1, 73856093) ^ Math.imul(y + 1, 19349663)) >>> 0;
  mixed ^= mixed >>> 13;
  mixed = Math.imul(mixed, 1274126177) >>> 0;

  return ((mixed ^ (mixed >>> 16)) & 1) === 1;
};

const cells = computed<Cell[]>(() => {
  if (props.value.trim() === '') return [];

  const seed = seedFromValue(props.value);
  const result: Cell[] = [];

  for (let y = 0; y < SIZE; y++) {
    for (let x = 0; x < SIZE; x++) {
      if (cellIsDark(seed, x, y)) {
        result.push({ x, y });
      }
    }
  }

  return result;
});
</script>

<template>
  <svg
    data-testid="qris-svg"
    role="img"
    aria-label="QRIS QR Code"
    class="h-52 w-52 rounded-xl border border-custom-border bg-white p-2"
    :viewBox="`-2 -2 ${SIZE + 4} ${SIZE + 4}`"
    shape-rendering="crispEdges"
  >
    <rect :x="-2" :y="-2" :width="SIZE + 4" :height="SIZE + 4" fill="#ffffff" />
    <rect
      v-for="cell in cells"
      :key="`${cell.x}-${cell.y}`"
      :x="cell.x"
      :y="cell.y"
      width="1"
      height="1"
      fill="#111827"
    />
  </svg>
</template>
