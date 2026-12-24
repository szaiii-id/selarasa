<script setup lang="ts">
import { useId } from 'vue';

const reasonId = useId();
const referenceInputId = useId();

defineProps<{
  reason: string;
  referenceId: string;
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'update:reason', value: string): void;
  (e: 'update:referenceId', value: string): void;
}>();

const REASON_SUGGESTIONS = [
  'Supplier Delivery',
  'Expired / Spillage',
  'Stock Opname',
  'Staff Meal',
  'Return to Supplier',
];

const onReasonInput = (event: Event) => {
  emit('update:reason', (event.target as HTMLInputElement).value);
};

const onReferenceInput = (event: Event) => {
  emit('update:referenceId', (event.target as HTMLInputElement).value);
};

const applyReason = (text: string) => {
  emit('update:reason', text);
};
</script>

<template>
  <!-- Reason -->
  <div>
    <label :for="reasonId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
      Alasan <span class="text-error">*</span>
    </label>
    <input
      :id="reasonId"
      :value="reason"
      @input="onReasonInput"
      type="text"
      placeholder="mis. Pengiriman supplier, barang rusak"
      maxlength="255"
      class="w-full px-4 py-3 rounded-xl bg-gray-50 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      :class="errors.reason ? 'border-error' : 'border-gray-200'"
    />
    <p v-if="errors.reason" class="mt-1.5 text-[10px] text-error font-medium">
      {{ errors.reason[0] }}
    </p>

    <!-- Quick Reason Suggestions -->
    <div v-else class="flex flex-wrap gap-1.5 mt-2">
      <button
        v-for="suggestion in REASON_SUGGESTIONS"
        :key="suggestion"
        type="button"
        @click="applyReason(suggestion)"
        class="px-2.5 py-1 rounded-md bg-gray-100 text-[10px] font-semibold text-text-secondary hover:bg-gray-200 transition"
      >
        {{ suggestion }}
      </button>
    </div>
  </div>

  <!-- Reference ID -->
  <div>
    <label :for="referenceInputId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
      ID Referensi
      <span class="text-text-disabled font-normal normal-case">(opsional)</span>
    </label>
    <input
      :id="referenceInputId"
      :value="referenceId"
      @input="onReferenceInput"
      type="text"
      placeholder="PO-2024-001 atau nomor nota"
      maxlength="100"
      class="w-full px-4 py-3 rounded-xl bg-gray-50 border border-gray-200 text-sm font-mono outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      :class="errors.reference_id ? 'border-error' : 'border-gray-200'"
    />
    <p v-if="errors.reference_id" class="mt-1.5 text-[10px] text-error font-medium">
      {{ errors.reference_id[0] }}
    </p>
  </div>
</template>
