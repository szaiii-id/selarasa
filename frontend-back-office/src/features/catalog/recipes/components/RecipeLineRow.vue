<script setup lang="ts">
import { computed, useId } from 'vue';
import { formatQtyDisplay, normalizeQtyInput } from '../utils/qty';
import { formatPercentDisplay } from '../utils/percent';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import type {
  RecipeDetailItem,
  RecipeLineDraft,
  RecipeMaterialOption,
} from '../types/recipe';

const props = defineProps<{
  line: RecipeLineDraft;
  /** Zero-based position; shown one-based. */
  index: number;
  count: number;
  materialOptions: RecipeMaterialOption[];
  unitOptions: MaterialUnitOption[];
  isLoadingUnits: boolean;
  unitError: string | null;
  /** Matching line of the last preview, if it still describes this draft. */
  previewItem: RecipeDetailItem | null;
  /** Materials already used by the other rows (one material per recipe). */
  usedMaterialIds: number[];
  /** Field errors mapped from the API (`items.{index}.*`). */
  errors: string[];
  disabled?: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:material', value: number | ''): void;
  (e: 'update:unit', value: number | ''): void;
  (e: 'update:qty', value: string): void;
  (e: 'remove'): void;
  (e: 'move-up'): void;
  (e: 'move-down'): void;
}>();

const uid = useId();
const materialId = `recipe-material-${uid}`;
const unitId = `recipe-unit-${uid}`;
const qtyId = `recipe-qty-${uid}`;

const rowLabel = computed(() => `baris ${props.index + 1}`);

/**
 * A material may only appear once per recipe (backend `distinct` rule), so the
 * other rows' picks are disabled instead of rejected after a round trip.
 */
const selectableMaterials = computed(() =>
  props.materialOptions.filter(
    (option) =>
      option.value === props.line.raw_material_id || !props.usedMaterialIds.includes(option.value),
  ),
);

const selectedUnitCode = computed(
  () => props.unitOptions.find((unit) => unit.id === props.line.unit_id)?.code ?? null,
);

const canMoveUp = computed(() => props.index > 0);
const canMoveDown = computed(() => props.index < props.count - 1);

/** Client-side mirror of the backend's net_qty rule, for instant feedback. */
const qtyError = computed<string | null>(() => {
  const value = props.line.net_qty.trim();
  if (value === '') return null;
  return normalizeQtyInput(value) === null
    ? 'Gunakan angka lebih dari 0 dengan maksimal 4 desimal.'
    : null;
});

const hasPreviewValues = computed(
  () =>
    props.line.raw_material_id !== '' &&
    props.line.unit_id !== '' &&
    normalizeQtyInput(props.line.net_qty) !== null,
);

const onMaterialChange = (event: Event): void => {
  const value = (event.target as HTMLSelectElement).value;
  emit('update:material', value === '' ? '' : Number(value));
};

const onUnitChange = (event: Event): void => {
  const value = (event.target as HTMLSelectElement).value;
  emit('update:unit', value === '' ? '' : Number(value));
};

const onQtyInput = (event: Event): void => {
  emit('update:qty', (event.target as HTMLInputElement).value);
};
</script>

<template>
  <li class="rounded-2xl border border-white/70 bg-white/50 p-3 sm:p-4">
    <div class="flex items-start gap-2 sm:gap-3">
      <span
        class="mt-2.5 hidden sm:inline-flex w-6 h-6 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary text-[10px] font-extrabold tabular-nums"
        aria-hidden="true"
      >
        {{ index + 1 }}
      </span>

      <div class="flex-1 min-w-0 grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_9rem_8rem] gap-2 sm:gap-3">
        <!-- Material -->
        <div class="min-w-0">
          <label :for="materialId" class="sr-only">Bahan {{ rowLabel }}</label>
          <select
            :id="materialId"
            :value="line.raw_material_id"
            :disabled="disabled"
            @change="onMaterialChange"
            class="w-full px-3 py-2 rounded-xl bg-white/70 border border-white/70 text-xs font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
          >
            <option value="">Pilih bahan…</option>
            <option v-for="option in selectableMaterials" :key="option.value" :value="option.value">
              {{ option.label }} · {{ option.sku }}
            </option>
          </select>
        </div>

        <!-- Unit -->
        <div class="min-w-0">
          <label :for="unitId" class="sr-only">Satuan {{ rowLabel }}</label>
          <select
            :id="unitId"
            :value="line.unit_id"
            :disabled="disabled || line.raw_material_id === '' || isLoadingUnits"
            :aria-busy="isLoadingUnits"
            @change="onUnitChange"
            class="w-full px-3 py-2 rounded-xl bg-white/70 border border-white/70 text-xs font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
          >
            <option value="">{{ isLoadingUnits ? 'Memuat satuan…' : 'Satuan…' }}</option>
            <option v-for="unit in unitOptions" :key="unit.id" :value="unit.id">
              {{ unit.code }}{{ unit.is_base_unit ? ' (dasar)' : '' }}
            </option>
          </select>
        </div>

        <!-- Net quantity -->
        <div class="min-w-0">
          <label :for="qtyId" class="sr-only">Jumlah bersih {{ rowLabel }}</label>
          <div class="relative">
            <input
              :id="qtyId"
              :value="line.net_qty"
              type="text"
              inputmode="decimal"
              autocomplete="off"
              placeholder="0"
              :disabled="disabled"
              :aria-invalid="qtyError !== null"
              :aria-describedby="qtyError ? `${qtyId}-error` : undefined"
              @input="onQtyInput"
              class="w-full px-3 py-2 pr-10 rounded-xl bg-white/70 border text-xs font-semibold tabular-nums outline-none focus-visible:ring-2 focus-visible:ring-primary/30 disabled:opacity-60 disabled:cursor-not-allowed"
              :class="qtyError ? 'border-error' : 'border-white/70'"
            />
            <span
              v-if="selectedUnitCode"
              class="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-text-secondary pointer-events-none"
            >
              {{ selectedUnitCode }}
            </span>
          </div>
        </div>
      </div>

      <!-- Row actions -->
      <div class="flex sm:flex-col gap-1 shrink-0">
        <button
          type="button"
          :disabled="disabled || !canMoveUp"
          :aria-label="`Naikkan bahan ${rowLabel}`"
          @click="emit('move-up')"
          class="w-10 h-10 sm:w-8 sm:h-8 rounded-lg inline-flex items-center justify-center text-text-secondary hover:bg-white/70 hover:text-primary transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-30 disabled:cursor-not-allowed"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7" />
          </svg>
        </button>
        <button
          type="button"
          :disabled="disabled || !canMoveDown"
          :aria-label="`Turunkan bahan ${rowLabel}`"
          @click="emit('move-down')"
          class="w-10 h-10 sm:w-8 sm:h-8 rounded-lg inline-flex items-center justify-center text-text-secondary hover:bg-white/70 hover:text-primary transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-30 disabled:cursor-not-allowed"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </button>
        <button
          type="button"
          :disabled="disabled"
          :aria-label="`Hapus bahan ${rowLabel}`"
          @click="emit('remove')"
          class="w-10 h-10 sm:w-8 sm:h-8 rounded-lg inline-flex items-center justify-center text-text-secondary hover:bg-error/10 hover:text-error transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-30 disabled:cursor-not-allowed"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
          </svg>
        </button>
      </div>
    </div>

    <!-- Preview values of this line -->
    <dl
      v-if="previewItem"
      class="mt-2.5 pt-2.5 border-t border-white/70 grid grid-cols-2 sm:grid-cols-4 gap-x-4 gap-y-1 text-[10px]"
    >
      <div>
        <dt class="font-bold uppercase tracking-wider text-text-secondary">Yield</dt>
        <dd class="font-semibold tabular-nums">{{ formatPercentDisplay(previewItem.yield_percent) }}</dd>
      </div>
      <div>
        <dt class="font-bold uppercase tracking-wider text-text-secondary">Netto</dt>
        <dd class="font-semibold tabular-nums">
          {{ formatQtyDisplay(previewItem.net_qty_base) }} {{ previewItem.base_unit_code }}
        </dd>
      </div>
      <div>
        <dt class="font-bold uppercase tracking-wider text-text-secondary">Bruto</dt>
        <dd class="font-semibold tabular-nums">
          {{ formatQtyDisplay(previewItem.gross_qty_base) }} {{ previewItem.base_unit_code }}
        </dd>
      </div>
      <div class="col-span-2 sm:col-span-1">
        <dt class="font-bold uppercase tracking-wider text-text-secondary">Konversi</dt>
        <dd class="font-medium text-text-secondary break-words">{{ previewItem.conversion_path }}</dd>
      </div>
    </dl>

    <p
      v-else-if="hasPreviewValues"
      class="mt-2.5 pt-2.5 border-t border-white/70 text-[10px] text-text-secondary"
    >
      Pratinjau baris ini belum tersedia.
    </p>

    <!-- Errors -->
    <p v-if="qtyError" :id="`${qtyId}-error`" class="mt-1.5 text-[10px] font-medium text-error">
      {{ qtyError }}
    </p>
    <p v-if="unitError" role="alert" class="mt-1.5 text-[10px] font-medium text-error">
      {{ unitError }}
    </p>
    <ul v-if="errors.length" role="alert" class="mt-1.5 space-y-0.5">
      <li v-for="error in errors" :key="error" class="text-[10px] font-medium text-error">
        {{ error }}
      </li>
    </ul>
  </li>
</template>
