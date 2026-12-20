<script setup lang="ts">
import { formatQtyDisplay } from '../utils/qty';
import { formatPercentDisplay } from '../utils/percent';
import type { RecipeDetailItem } from '../types/recipe';

defineProps<{
  items: RecipeDetailItem[];
}>();
</script>

<template>
  <section
    aria-labelledby="recipe-readonly-heading"
    class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm overflow-hidden"
  >
    <div class="px-5 sm:px-6 py-4 border-b border-white/60">
      <h2 id="recipe-readonly-heading" class="text-sm font-bold">Komposisi Bahan</h2>
      <p class="text-[10px] text-text-secondary mt-0.5">
        {{ items.length }} baris · baca saja
      </p>
    </div>

    <div class="p-4 sm:p-5">
      <div
        v-if="items.length === 0"
        class="rounded-2xl border border-dashed border-custom-border/80 bg-white/30 px-6 py-10 text-center"
      >
        <p class="text-sm font-bold">Belum ada bahan</p>
        <p class="text-xs text-text-secondary mt-1">
          Resep varian ini belum disusun.
        </p>
      </div>

      <ol v-else class="space-y-2">
        <li
          v-for="(item, index) in items"
          :key="`${item.raw_material_id}-${index}`"
          class="rounded-2xl border border-white/70 bg-white/50 p-3 sm:p-4"
        >
          <div class="flex items-start gap-3">
            <span
              class="mt-0.5 inline-flex w-6 h-6 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary text-[10px] font-extrabold tabular-nums"
              aria-hidden="true"
            >
              {{ index + 1 }}
            </span>

            <div class="min-w-0 flex-1">
              <p class="text-xs font-bold break-words">{{ item.raw_material_name }}</p>
              <p class="text-[10px] text-text-secondary font-mono">{{ item.raw_material_sku }}</p>

              <p class="mt-1.5 text-xs font-semibold tabular-nums">
                {{ formatQtyDisplay(item.net_qty) }} {{ item.input_unit_code }}
                <span class="font-normal text-text-secondary">
                  · netto {{ formatQtyDisplay(item.net_qty_base) }} {{ item.base_unit_code }}
                </span>
              </p>

              <dl class="mt-2 grid grid-cols-2 sm:grid-cols-4 gap-x-4 gap-y-1 text-[10px]">
                <div>
                  <dt class="font-bold uppercase tracking-wider text-text-secondary">Yield</dt>
                  <dd class="font-semibold tabular-nums">{{ formatPercentDisplay(item.yield_percent) }}</dd>
                </div>
                <div>
                  <dt class="font-bold uppercase tracking-wider text-text-secondary">Bruto</dt>
                  <dd class="font-semibold tabular-nums">
                    {{ formatQtyDisplay(item.gross_qty_base) }} {{ item.base_unit_code }}
                  </dd>
                </div>
                <div class="col-span-2">
                  <dt class="font-bold uppercase tracking-wider text-text-secondary">Konversi</dt>
                  <dd class="font-medium text-text-secondary break-words">{{ item.conversion_path }}</dd>
                </div>
              </dl>
            </div>
          </div>
        </li>
      </ol>
    </div>
  </section>
</template>
