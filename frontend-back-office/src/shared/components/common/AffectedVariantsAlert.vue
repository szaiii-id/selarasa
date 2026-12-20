<script setup lang="ts">
import { computed, useId } from 'vue';
import type { AffectedVariant } from '@/shared/utils/affectedVariants';

/**
 * Shows the variants behind a 409 `affected_variants` conflict, shared by
 * materials, units/conversions and the product form (stock_mode).
 *
 * Every fact is written as text; colour only reinforces the group. The table
 * scrolls horizontally on narrow screens instead of overflowing the dialog.
 */
const props = withDefaults(
  defineProps<{
    variants: AffectedVariant[];
    title?: string;
    description?: string;
    tone?: 'warning' | 'error';
  }>(),
  {
    title: 'Varian terdampak',
    description:
      'Perubahan ini akan memutus resep pada varian berikut. Periksa atau sesuaikan resepnya terlebih dahulu.',
    tone: 'warning',
  },
);

const headingId = useId();

const toneClasses = computed(() =>
  props.tone === 'error'
    ? {
        panel: 'border-error/30 bg-error/5',
        icon: 'bg-error/10 text-error',
        count: 'bg-error/10 text-error border-error/20',
      }
    : {
        panel: 'border-warning/30 bg-warning/5',
        icon: 'bg-warning/10 text-warning',
        count: 'bg-warning/10 text-warning border-warning/20',
      },
);
</script>

<template>
  <section
    role="alert"
    :aria-labelledby="headingId"
    class="rounded-2xl border p-4 sm:p-5"
    :class="toneClasses.panel"
  >
    <div class="flex items-start gap-3">
      <span
        class="w-9 h-9 rounded-xl flex items-center justify-center shrink-0"
        :class="toneClasses.icon"
        aria-hidden="true"
      >
        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
          />
        </svg>
      </span>

      <div class="min-w-0 flex-1">
        <h3 :id="headingId" class="text-sm font-bold">{{ title }}</h3>
        <p class="mt-0.5 text-[11px] leading-relaxed text-text-secondary">{{ description }}</p>
      </div>

      <span
        class="shrink-0 inline-flex items-center rounded-full border px-2.5 py-1 text-[10px] font-bold tabular-nums"
        :class="toneClasses.count"
        :aria-label="`${variants.length} varian terdampak`"
      >
        {{ variants.length }}
      </span>
    </div>

    <div class="mt-3 overflow-x-auto rounded-xl border border-white/70 bg-white/50">
      <table v-if="variants.length > 0" class="w-full min-w-[420px] text-left text-xs">
        <caption class="sr-only">
          Produk dan varian yang masih memakai resep ini
        </caption>
        <thead>
          <tr class="border-b border-white/70 text-[10px] uppercase tracking-wider text-text-secondary">
            <th scope="col" class="px-3 py-2 font-bold">Produk</th>
            <th scope="col" class="px-3 py-2 font-bold">Varian</th>
            <th scope="col" class="px-3 py-2 font-bold">SKU</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="variant in variants"
            :key="variant.variant_id"
            class="border-b border-white/50 last:border-0"
          >
            <td class="px-3 py-2 font-semibold break-words">{{ variant.product_name }}</td>
            <td class="px-3 py-2 break-words">{{ variant.variant_name }}</td>
            <td class="px-3 py-2 font-mono text-[11px] text-text-secondary break-all">
              {{ variant.variant_sku }}
            </td>
          </tr>
        </tbody>
      </table>

      <p v-else class="px-3 py-4 text-xs text-text-secondary">
        Tidak ada detail varian pada respons server.
      </p>
    </div>
  </section>
</template>
