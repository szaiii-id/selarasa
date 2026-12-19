<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import type { MovementType } from '@/features/inventory/types/inventory';

const props = defineProps<{
  movementType: '' | MovementType;
  quantity: number | '';
  unit: string;
  errors: Record<string, string[]>;
  isOpen?: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:movementType', value: '' | MovementType): void;
  (e: 'update:quantity', value: number | ''): void;
}>();

const isAdjustment = computed(() => props.movementType === 'ADJUSTMENT');

const quantityHint = computed<string>(() => {
  switch (props.movementType) {
    case 'IN':
      return 'Enter a positive number — this will ADD to the current stock.';
    case 'OUT':
      return 'Enter a positive number — this will SUBTRACT from the current stock.';
    case 'ADJUSTMENT':
      return 'Enter a signed delta: positive to increase, negative to decrease (e.g., -3).';
    default:
      return 'Select a movement type first.';
  }
});

const movementTypes: { value: MovementType; label: string; color: string }[] = [
  { value: 'IN', label: 'IN', color: 'success' },
  { value: 'OUT', label: 'OUT', color: 'error' },
  { value: 'ADJUSTMENT', label: 'ADJUST', color: 'warning' },
];

const selectMovementType = (type: MovementType) => {
  emit('update:movementType', type);
};

const quantityInput = ref(props.quantity === '' ? '' : String(props.quantity));

const isPartialNumericInput = (value: string) => value === '-' || value === '.' || value === '-.';
const isValidQuantityInput = (value: string) => /^-?\d*\.?\d*$/.test(value);

watch(
  () => props.quantity,
  (value) => {
    const next = value === '' ? '' : String(value);

    // Keep a partial numeric token the user is mid-typing (e.g. "-") when the prop is empty.
    if (value === '' && isPartialNumericInput(quantityInput.value)) {
      return;
    }

    const currentNumeric = quantityInput.value === '' ? '' : Number(quantityInput.value);
    const nextNumeric = value === '' ? '' : Number(value);

    // Keep local raw text when it represents the same numeric value (e.g. "0." while prop is 0).
    if (currentNumeric === nextNumeric && (quantityInput.value !== '' || next === '')) {
      return;
    }

    quantityInput.value = next;
  }
);

watch(
  () => props.isOpen,
  (isOpen) => {
    if (isOpen) {
      quantityInput.value = props.quantity === '' ? '' : String(props.quantity);
    }
  }
);

const onQuantityInput = (event: Event) => {
  const target = event.target as HTMLInputElement;
  const raw = target.value;

  if (raw !== '' && !isValidQuantityInput(raw)) {
    // Reject invalid tokens: revert DOM value and keep previous state.
    target.value = quantityInput.value;
    return;
  }

  quantityInput.value = raw;

  if (raw === '' || isPartialNumericInput(raw)) {
    emit('update:quantity', '');
    return;
  }

  const numeric = Number(raw);
  emit('update:quantity', Number.isNaN(numeric) ? '' : numeric);
};
</script>

<template>
  <!-- Movement Type -->
  <div>
    <label class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
      Movement Type <span class="text-error">*</span>
    </label>
    <div class="grid grid-cols-3 gap-2 p-1.5 rounded-xl bg-gray-100">
      <button
        v-for="t in movementTypes"
        :key="t.value"
        type="button"
        @click="selectMovementType(t.value)"
        class="px-4 py-3 rounded-lg text-sm font-bold transition flex items-center justify-center gap-2"
        :class="
          movementType === t.value
            ? t.value === 'IN'
              ? 'bg-success text-white shadow'
              : t.value === 'OUT'
              ? 'bg-error text-white shadow'
              : 'bg-warning text-white shadow'
            : 'text-text-secondary hover:bg-white/60'
        "
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
          <path
            v-if="t.value === 'IN'"
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M19 14l-7 7m0 0l-7-7m7 7V3"
          />
          <path
            v-else-if="t.value === 'OUT'"
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M5 10l7-7m0 0l7 7m-7-7v18"
          />
          <path
            v-else
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"
          />
        </svg>
        {{ t.label }}
      </button>
    </div>
    <p v-if="errors.movement_type" class="mt-1.5 text-[10px] text-error font-medium">
      {{ errors.movement_type[0] }}
    </p>
  </div>

  <!-- Quantity -->
  <div>
    <label class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
      Quantity <span class="text-error">*</span>
      <span v-if="isAdjustment" class="ml-1 text-[9px] text-warning font-normal normal-case tracking-normal">
        (signed delta)
      </span>
    </label>
    <div class="relative">
      <input
        :value="quantityInput"
        @input="onQuantityInput"
        type="text"
        inputmode="decimal"
        placeholder="0.00"
        class="w-full px-4 py-3 pr-16 rounded-xl bg-gray-50 border text-sm font-mono font-bold outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        :class="errors.quantity ? 'border-error' : 'border-gray-200'"
      />
      <span class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-bold text-text-secondary">
        {{ unit || '—' }}
      </span>
    </div>
    <p v-if="errors.quantity" class="mt-1.5 text-[10px] text-error font-medium">
      {{ errors.quantity[0] }}
    </p>
    <p v-else class="mt-1.5 text-[10px]" :class="isAdjustment ? 'text-warning font-medium' : 'text-text-disabled'">
      {{ quantityHint }}
    </p>
  </div>
</template>
