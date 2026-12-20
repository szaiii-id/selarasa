<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import type { CostInputMode } from '@/features/inventory/types/inventory';
import { formatCurrencyID, parseLocaleNumber } from '@/features/inventory/shared/utils/inventoryNumber';

const props = defineProps<{
  costInputMode: CostInputMode;
  grossTotalCost: string;
  unitCost: string;
  discountAmount: string;
  allocatedExtraCost: string;
  inputUnitCode: string;
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'update:costInputMode', value: CostInputMode): void;
  (e: 'update:grossTotalCost', value: string): void;
  (e: 'update:unitCost', value: string): void;
  (e: 'update:discountAmount', value: string): void;
  (e: 'update:allocatedExtraCost', value: string): void;
}>();

const grossId = useId();
const unitCostId = useId();
const discountId = useId();
const extraId = useId();
const extrasPanelId = useId();

const isExtrasOpen = ref(false);

watch(
  () => [props.discountAmount, props.allocatedExtraCost],
  ([discount, extra]) => {
    if (discount !== '' || extra !== '') isExtrasOpen.value = true;
  },
  { immediate: true },
);

const modeLabel = computed(() =>
  props.costInputMode === 'total' ? 'Total Nota' : 'Harga per Satuan',
);

const amountLabel = computed(() =>
  props.costInputMode === 'total'
    ? 'Total nota (Rp)'
    : `Harga per ${props.inputUnitCode || 'satuan'} (Rp)`,
);

const amountValue = computed(() =>
  props.costInputMode === 'total' ? props.grossTotalCost : props.unitCost,
);

const amountId = computed(() => (props.costInputMode === 'total' ? grossId : unitCostId));

const amountError = computed(() =>
  props.costInputMode === 'total'
    ? props.errors.gross_total_cost?.[0]
    : props.errors.unit_cost?.[0],
);

const amountHint = computed(() => {
  const parsed = parseLocaleNumber(amountValue.value, 'money');
  if (parsed === null) {
    return props.costInputMode === 'total'
      ? 'Masukkan jumlah yang tertera di nota.'
      : 'Masukkan harga satuan sesuai satuan input.';
  }

  const formatted = formatCurrencyID(parsed);
  if (props.costInputMode === 'per_unit') {
    return `= ${formatted} per ${props.inputUnitCode || 'satuan'}`;
  }
  return `= ${formatted}`;
});

const isNumericInput = (value: string) => /^\d*[.,]?\d*$/.test(value);

const onAmountInput = (event: Event) => {
  const target = event.target as HTMLInputElement;
  const raw = target.value;

  if (raw !== '' && !isNumericInput(raw)) {
    target.value = amountValue.value;
    return;
  }

  if (props.costInputMode === 'total') {
    emit('update:grossTotalCost', raw);
  } else {
    emit('update:unitCost', raw);
  }
};

const onDiscountInput = (event: Event) => {
  const raw = (event.target as HTMLInputElement).value;
  if (raw === '' || isNumericInput(raw)) emit('update:discountAmount', raw);
};

const onExtraInput = (event: Event) => {
  const raw = (event.target as HTMLInputElement).value;
  if (raw === '' || isNumericInput(raw)) emit('update:allocatedExtraCost', raw);
};

const setMode = (mode: CostInputMode) => {
  if (props.costInputMode === mode) return;
  emit('update:costInputMode', mode);
};
</script>

<template>
  <div class="p-4 rounded-2xl bg-success/5 border border-success/20 space-y-3">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <p class="text-[10px] font-bold uppercase tracking-widest text-success">
        Biaya Pembelian
      </p>
      <div
        class="inline-flex p-1 rounded-xl bg-white border border-success/20"
        role="group"
        aria-label="Cara memasukkan biaya"
      >
        <button
          type="button"
          :aria-pressed="costInputMode === 'total'"
          @click="setMode('total')"
          class="px-3 py-1.5 rounded-lg text-[11px] font-bold transition outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          :class="costInputMode === 'total' ? 'bg-success text-white shadow' : 'text-text-secondary hover:bg-gray-50'"
        >
          Total Nota
        </button>
        <button
          type="button"
          :aria-pressed="costInputMode === 'per_unit'"
          @click="setMode('per_unit')"
          class="px-3 py-1.5 rounded-lg text-[11px] font-bold transition outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          :class="costInputMode === 'per_unit' ? 'bg-success text-white shadow' : 'text-text-secondary hover:bg-gray-50'"
        >
          Harga per Satuan
        </button>
      </div>
    </div>

    <!-- Nominal utama -->
    <div>
      <label :for="amountId" class="block text-[10px] font-semibold text-text-secondary mb-1.5">
        {{ amountLabel }} <span class="text-error" aria-hidden="true">*</span>
      </label>
      <input
        :id="amountId"
        :value="amountValue"
        @input="onAmountInput"
        type="text"
        inputmode="decimal"
        placeholder="0"
        :aria-invalid="!!amountError"
        class="w-full px-4 py-3 rounded-xl bg-white border text-sm font-mono font-bold outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        :class="amountError ? 'border-error' : 'border-success/30'"
      />
      <p v-if="amountError" class="mt-1.5 text-[10px] text-error font-medium">
        {{ amountError }}
      </p>
      <p v-else class="mt-1.5 text-[10px] text-text-secondary">
        {{ amountHint }}
      </p>
    </div>

    <!-- Accordion diskon & biaya tambahan -->
    <div class="border-t border-success/15 pt-2">
      <button
        type="button"
        :aria-expanded="isExtrasOpen"
        :aria-controls="extrasPanelId"
        @click="isExtrasOpen = !isExtrasOpen"
        class="w-full flex items-center justify-between gap-2 py-1 text-[11px] font-bold text-text-secondary hover:text-text-primary transition outline-none focus-visible:ring-2 focus-visible:ring-primary/40 rounded"
      >
        <span class="flex items-center gap-1.5">
          Diskon &amp; biaya tambahan
          <span class="text-[9px] font-normal text-text-disabled">(opsional)</span>
          <span
            v-if="discountAmount !== '' || allocatedExtraCost !== ''"
            class="px-1.5 py-0.5 rounded bg-warning/15 text-warning text-[9px] font-bold"
          >
            diisi
          </span>
        </span>
        <svg
          class="w-3.5 h-3.5 transition-transform"
          :class="isExtrasOpen ? 'rotate-180' : ''"
          fill="none"
          stroke="currentColor"
          stroke-width="2.5"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
        </svg>
      </button>

      <div v-show="isExtrasOpen" :id="extrasPanelId" class="grid sm:grid-cols-2 gap-3 mt-2">
        <div>
          <label :for="discountId" class="block text-[10px] font-semibold text-text-secondary mb-1.5">
            Diskon (Rp)
          </label>
          <input
            :id="discountId"
            :value="discountAmount"
            @input="onDiscountInput"
            type="text"
            inputmode="decimal"
            placeholder="0"
            class="w-full px-3 py-2 rounded-lg bg-white border border-gray-200 text-xs font-mono outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
          />
          <p v-if="errors.discount_amount" class="mt-1 text-[10px] text-error font-medium">
            {{ errors.discount_amount[0] }}
          </p>
        </div>
        <div>
          <label :for="extraId" class="block text-[10px] font-semibold text-text-secondary mb-1.5">
            Biaya tambahan / ongkir (Rp)
          </label>
          <input
            :id="extraId"
            :value="allocatedExtraCost"
            @input="onExtraInput"
            type="text"
            inputmode="decimal"
            placeholder="0"
            class="w-full px-3 py-2 rounded-lg bg-white border border-gray-200 text-xs font-mono outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
          />
          <p v-if="errors.allocated_extra_cost" class="mt-1 text-[10px] text-error font-medium">
            {{ errors.allocated_extra_cost[0] }}
          </p>
        </div>
        <p class="sm:col-span-2 text-[10px] text-text-disabled">
          Diskon mengurangi total nota; biaya tambahan menambahkannya kembali.
        </p>
      </div>
    </div>

    <p class="text-[9px] text-text-disabled">
      Mode aktif: <span class="font-semibold">{{ modeLabel }}</span>. Nilai dikirim sebagai decimal string bertitik.
    </p>
  </div>
</template>
