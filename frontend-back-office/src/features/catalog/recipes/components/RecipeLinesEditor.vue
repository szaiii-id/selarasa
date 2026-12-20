<script setup lang="ts">
import { computed } from 'vue';
import RecipeLineRow from './RecipeLineRow.vue';
import { normalizeQtyInput } from '../utils/qty';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import type {
  RecipeDetailItem,
  RecipeLineDraft,
  RecipeMaterialOption,
} from '../types/recipe';

const props = defineProps<{
  lines: RecipeLineDraft[];
  /** Lines of the latest preview; stale values are filtered per row. */
  previewItems: RecipeDetailItem[];
  materialOptions: RecipeMaterialOption[];
  unitsByMaterial: Record<number, MaterialUnitOption[]>;
  loadingUnits: Record<number, boolean>;
  unitErrors: Record<number, string>;
  maxLines: number;
  canAdd: boolean;
  /** Backend line-count rule for the current stock mode. */
  lineCountError: string | null;
  /** `items.*` field errors of the last preview or save. */
  errors: Record<string, string[]>;
  disabled?: boolean;
}>();

const emit = defineEmits<{
  (e: 'add'): void;
  (e: 'update-material', index: number, value: number | ''): void;
  (e: 'update-unit', index: number, value: number | ''): void;
  (e: 'update-qty', index: number, value: string): void;
  (e: 'remove', index: number): void;
  (e: 'move-up', index: number): void;
  (e: 'move-down', index: number): void;
}>();

const usedMaterialIds = computed<number[]>(() =>
  props.lines
    .map((line) => line.raw_material_id)
    .filter((id): id is number => typeof id === 'number'),
);

const countLabel = computed(() =>
  props.maxLines < 100 ? `${props.lines.length}/${props.maxLines} baris` : `${props.lines.length} baris`,
);

/** Preview values are only shown while they still describe this line. */
const previewFor = (line: RecipeLineDraft): RecipeDetailItem | null => {
  const net = normalizeQtyInput(line.net_qty);
  if (net === null) return null;

  return (
    props.previewItems.find(
      (item) =>
        item.raw_material_id === line.raw_material_id &&
        item.input_unit_id === line.unit_id &&
        (normalizeQtyInput(item.net_qty) ?? item.net_qty) === net,
    ) ?? null
  );
};

const errorsFor = (index: number): string[] =>
  [
    `items.${index}.raw_material_id`,
    `items.${index}.unit_id`,
    `items.${index}.net_qty`,
  ].flatMap((key) => props.errors[key] ?? []);

const unitsFor = (materialId: number | ''): MaterialUnitOption[] =>
  materialId === '' ? [] : (props.unitsByMaterial[materialId] ?? []);

const isLoadingUnits = (materialId: number | ''): boolean =>
  materialId !== '' && props.loadingUnits[materialId] === true;

const unitError = (materialId: number | ''): string | null =>
  materialId === '' ? null : (props.unitErrors[materialId] || null);
</script>

<template>
  <section
    aria-labelledby="recipe-lines-heading"
    class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm overflow-hidden"
  >
    <div class="px-5 sm:px-6 py-4 border-b border-white/60 flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 id="recipe-lines-heading" class="text-sm font-bold">Komposisi Bahan</h2>
        <p class="text-[10px] text-text-secondary mt-0.5">
          {{ countLabel }} · satu bahan hanya boleh muncul sekali
        </p>
      </div>

      <button
        type="button"
        :disabled="!canAdd || disabled"
        @click="emit('add')"
        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-primary text-white text-xs font-bold shadow-sm hover:opacity-90 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-50 disabled:cursor-not-allowed"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
        </svg>
        Tambah Bahan
      </button>
    </div>

    <div class="p-4 sm:p-5">
      <!-- Backend line-count rule -->
      <p
        v-if="lineCountError"
        class="mb-3 p-3 rounded-xl bg-warning/10 border border-warning/20 text-[11px] font-medium text-warning"
      >
        {{ lineCountError }}
      </p>

      <!-- Generic items error (422 on `items`) -->
      <p
        v-if="errors.items?.[0]"
        role="alert"
        class="mb-3 p-3 rounded-xl bg-error/10 border border-error/20 text-[11px] font-medium text-error"
      >
        {{ errors.items[0] }}
      </p>

      <!-- Empty -->
      <div
        v-if="lines.length === 0"
        class="rounded-2xl border border-dashed border-custom-border/80 bg-white/30 px-6 py-10 text-center"
      >
        <div class="inline-flex items-center justify-center w-12 h-12 rounded-2xl bg-primary/10 text-primary mb-3">
          <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
          </svg>
        </div>
        <p class="text-sm font-bold">Belum ada bahan</p>
        <p class="text-xs text-text-secondary mt-1 max-w-sm mx-auto">
          Tambahkan bahan untuk menyusun resep. HPP dihitung dari satuan, yield, dan harga rata-rata
          bahan.
        </p>
        <button
          v-if="canAdd"
          type="button"
          @click="emit('add')"
          class="mt-4 inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold shadow-sm hover:opacity-90 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
          </svg>
          Tambah Bahan Pertama
        </button>
      </div>

      <!-- Rows -->
      <ol v-else class="space-y-2">
        <RecipeLineRow
          v-for="(line, index) in lines"
          :key="line.key"
          :line="line"
          :index="index"
          :count="lines.length"
          :material-options="materialOptions"
          :unit-options="unitsFor(line.raw_material_id)"
          :is-loading-units="isLoadingUnits(line.raw_material_id)"
          :unit-error="unitError(line.raw_material_id)"
          :preview-item="previewFor(line)"
          :used-material-ids="usedMaterialIds"
          :errors="errorsFor(index)"
          :disabled="disabled"
          @update:material="emit('update-material', index, $event)"
          @update:unit="emit('update-unit', index, $event)"
          @update:qty="emit('update-qty', index, $event)"
          @remove="emit('remove', index)"
          @move-up="emit('move-up', index)"
          @move-down="emit('move-down', index)"
        />
      </ol>

      <p v-if="lines.length > 0" class="mt-3 text-[10px] text-text-secondary">
        Urutan baris tidak mengubah versi resep; versi hanya bertambah saat komposisi berubah.
      </p>
    </div>
  </section>
</template>
