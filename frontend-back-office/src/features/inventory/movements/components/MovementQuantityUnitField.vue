<script setup lang="ts">
import { computed, useId } from 'vue';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import { formatNumberID } from '@/features/inventory/shared/utils/inventoryNumber';

const props = defineProps<{
  quantity: string;
  unitId: number | '';
  units: MaterialUnitOption[];
  baseUnit: MaterialUnitOption | null;
  unitsLoading: boolean;
  unitsError: string | null;
  isAdjustment: boolean;
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'update:quantity', value: string): void;
  (e: 'update:unitId', value: number | ''): void;
}>();

const quantityId = useId();
const hintId = useId();
const unitSelectId = useId();

const selectedUnit = computed<MaterialUnitOption | null>(
  () =>
    props.units.find((unit) => unit.id === props.unitId) ??
    props.baseUnit ??
    null,
);

const isValidQuantityInput = (value: string) => /^-?\d*[.,]?\d*$/.test(value);

const onQuantityInput = (event: Event) => {
  const target = event.target as HTMLInputElement;
  const raw = target.value;

  // Tolak token non-numerik: kembalikan nilai DOM sebelumnya.
  if (raw !== '' && !isValidQuantityInput(raw)) {
    target.value = props.quantity;
    return;
  }

  if (!props.isAdjustment && raw.startsWith('-')) {
    target.value = props.quantity;
    return;
  }

  emit('update:quantity', raw);
};

const onUnitChange = (event: Event) => {
  const raw = (event.target as HTMLSelectElement).value;
  emit('update:unitId', raw === '' ? '' : Number(raw));
};

const conversionHint = computed<string>(() => {
  if (props.unitsError) return props.unitsError;
  if (props.unitsLoading) return 'Memuat satuan bahan...';
  if (props.units.length === 0) return 'Pilih bahan dulu untuk memuat satuan.';
  if (!props.baseUnit) {
    return 'Bahan belum punya satuan dasar; jumlah dicatat dalam satuan lama bahan.';
  }

  const unit = selectedUnit.value;
  if (!unit) return 'Pilih satuan input.';
  if (unit.is_base_unit) return `${unit.code} adalah satuan dasar bahan.`;
  if (unit.factor_to_base === null) return `Tidak ada jalur konversi ${unit.code} ke satuan dasar.`;

  const baseCode = props.baseUnit?.code ?? 'satuan dasar';
  return `1 ${unit.code} = ${formatNumberID(unit.factor_to_base)} ${baseCode}`;
});

const quantityError = computed(
  () => props.errors.input_qty?.[0] ?? props.errors.quantity?.[0],
);
const unitError = computed(() => props.errors.input_unit_id?.[0]);
</script>

<template>
  <div class="grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_140px] gap-3">
    <!-- Jumlah -->
    <div>
      <label :for="quantityId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
        Jumlah <span class="text-error" aria-hidden="true">*</span>
        <span v-if="isAdjustment" class="ml-1 text-[9px] text-warning font-normal normal-case tracking-normal">
          (delta bertanda)
        </span>
      </label>
      <div class="relative">
        <input
          :id="quantityId"
          :value="quantity"
          @input="onQuantityInput"
          type="text"
          inputmode="decimal"
          placeholder="0"
          :aria-invalid="!!quantityError"
          :aria-describedby="hintId"
          class="w-full px-4 py-3 pr-16 rounded-xl bg-gray-50 border text-sm font-mono font-bold outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
          :class="quantityError ? 'border-error' : 'border-gray-200'"
        />
        <span class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-bold text-text-secondary">
          {{ selectedUnit?.code ?? '—' }}
        </span>
      </div>
      <p v-if="quantityError" class="mt-1.5 text-[10px] text-error font-medium">
        {{ quantityError }}
      </p>
    </div>

    <!-- Satuan input -->
    <div>
      <label :for="unitSelectId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
        Satuan
      </label>
      <div class="relative">
        <select
          :id="unitSelectId"
          :value="unitId"
          @change="onUnitChange"
          :disabled="unitsLoading || units.length === 0 || !baseUnit"
          class="w-full pl-4 pr-9 py-3 rounded-xl bg-gray-50 border text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer disabled:cursor-not-allowed disabled:opacity-60"
          :class="unitError ? 'border-error' : 'border-gray-200'"
        >
          <option value="" disabled>Pilih</option>
          <option v-for="unit in units" :key="unit.id" :value="unit.id">
            {{ unit.code }}{{ unit.is_base_unit ? ' (dasar)' : '' }}
          </option>
        </select>
        <svg
          class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-text-disabled pointer-events-none"
          fill="none"
          stroke="currentColor"
          stroke-width="2.5"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
        </svg>
      </div>
      <p v-if="unitError" class="mt-1.5 text-[10px] text-error font-medium">
        {{ unitError }}
      </p>
    </div>

    <p
      :id="hintId"
      class="sm:col-span-2 text-[10px]"
      :class="unitsError ? 'text-error font-medium' : 'text-text-secondary'"
    >
      {{ conversionHint }}
    </p>
  </div>
</template>
