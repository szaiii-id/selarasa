<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { useStockPreview } from '@/features/inventory/movements/composables/useStockPreview';
import type {
  StockMovementPayload,
  MovementType,
  RawMaterial,
} from '@/features/inventory/types/inventory';
import type { MaterialOption } from '@/features/inventory/materials/composables/useMaterialOptions';
import MovementMaterialField from './MovementMaterialField.vue';
import MovementTypeQuantityFields from './MovementTypeQuantityFields.vue';
import MovementStockPreview from './MovementStockPreview.vue';
import MovementReasonReferenceFields from './MovementReasonReferenceFields.vue';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  materialOptions: MaterialOption[];
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: StockMovementPayload): void;
}>();

// ==========================================
// FORM STATE
// ==========================================
const form = ref<StockMovementPayload>({
  raw_material_id: '',
  movement_type: '',
  quantity: '',
  reason: '',
  reference_id: '',
});

// ==========================================
// SELECTED MATERIAL FOR PREVIEW
// ==========================================
const selectedMaterial = computed<RawMaterial | null>(() => {
  if (form.value.raw_material_id === '') return null;

  const opt = props.materialOptions.find((o) => o.value === form.value.raw_material_id);
  if (!opt) return null;

  return {
    id: opt.value,
    name: opt.label,
    sku: opt.sku,
    unit: opt.unit,
    current_stock: opt.currentStock,
    minimum_stock: opt.minimumStock,
    is_low_stock: opt.isLowStock,
    is_active: opt.isActive,
    category_id: 0,
    created_at: null,
    updated_at: null,
  };
});

const movementType = computed(() => form.value.movement_type);
const quantity = computed(() => form.value.quantity);

// ==========================================
// LIVE STOCK PREVIEW
// ==========================================
const { preview } = useStockPreview(selectedMaterial, movementType, quantity);

// ==========================================
// VALIDATION
// ==========================================
const isAdjustment = computed(() => form.value.movement_type === 'ADJUSTMENT');

const isFormValid = computed(() => {
  if (form.value.raw_material_id === '') return false;
  if (form.value.movement_type === '') return false;

  // Quantity check
  if (form.value.quantity === '') return false;
  const qtyNum = Number(form.value.quantity);
  if (isNaN(qtyNum) || qtyNum === 0) return false;

  // For IN/OUT: quantity must be positive (backend will reject negative anyway)
  if (!isAdjustment.value && qtyNum < 0) return false;

  // Reason check (trimmed, minimal 3 chars — matches backend)
  if (form.value.reason.trim().length < 3) return false;

  return true;
});

const canSubmit = computed(() => {
  if (!isFormValid.value) return false;
  if (!preview.value) return false;
  if (preview.value.isNegative) return false;
  if (preview.value.isSameAsBefore) return false;
  return true;
});

// ==========================================
// RESET FORM ON OPEN
// ==========================================
watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;
    form.value = {
      raw_material_id: '',
      movement_type: '',
      quantity: '',
      reason: '',
      reference_id: '',
    };
  },
  { immediate: true }
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!canSubmit.value || props.isLoading) return;

  const qty = Number(form.value.quantity);

  // Resolve quantity per movement type.
  // IMPORTANT: IN and OUT always send POSITIVE quantity.
  // The backend (InventoryService) converts OUT to a negative delta internally.
  // Only ADJUSTMENT sends a signed value (delta semantics).
  let quantityToSend: number;
  switch (form.value.movement_type) {
    case 'IN':
      quantityToSend = Math.abs(qty);
      break;
    case 'OUT':
      quantityToSend = Math.abs(qty);   // POSITIVE (backend converts to negative)
      break;
    case 'ADJUSTMENT':
      quantityToSend = qty;              // signed as-is (can be + or -)
      break;
    default:
      return; // Should never happen (guarded by isFormValid)
  }

  emit('submit', {
    raw_material_id: Number(form.value.raw_material_id),
    movement_type: form.value.movement_type as MovementType,
    quantity: quantityToSend,
    reason: form.value.reason.trim(),
    reference_id: form.value.reference_id?.trim() || null,
  });
};

const handleClose = () => {
  if (props.isLoading) return;
  emit('close');
};
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="isOpen"
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-sm overflow-y-auto"
        @click.self="handleClose"
      >
        <div class="w-full max-w-2xl bg-white rounded-3xl shadow-2xl overflow-hidden my-8">

          <!-- ========================================== -->
          <!-- HEADER                                     -->
          <!-- ========================================== -->
          <div class="px-8 py-6 border-b border-gray-100 flex items-center justify-between">
            <div>
              <h3 class="text-lg font-bold">Record Stock Movement</h3>
              <p class="text-xs text-text-secondary mt-0.5">
                Log material in/out or adjustment in the audit trail
              </p>
            </div>
            <button aria-label="Close dialog"
              @click="handleClose"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- ========================================== -->
          <!-- BODY                                       -->
          <!-- ========================================== -->
          <div class="px-8 py-6 space-y-5 max-h-[70vh] overflow-y-auto">

            <MovementMaterialField
              :model-value="form.raw_material_id"
              :material-options="materialOptions"
              :selected-material="selectedMaterial"
              :errors="errors"
              @update:model-value="form.raw_material_id = $event"
            />

            <MovementTypeQuantityFields
              :movement-type="form.movement_type"
              :quantity="form.quantity"
              :unit="selectedMaterial?.unit || '—'"
              :errors="errors"
              :is-open="isOpen"
              @update:movement-type="form.movement_type = $event"
              @update:quantity="form.quantity = $event"
            />

            <MovementStockPreview :preview="preview" />

            <MovementReasonReferenceFields
              :reason="form.reason"
              :reference-id="form.reference_id ?? ''"
              :errors="errors"
              @update:reason="form.reason = $event"
              @update:reference-id="form.reference_id = $event"
            />

          </div>

          <!-- ========================================== -->
          <!-- FOOTER                                     -->
          <!-- ========================================== -->
          <div class="px-8 py-5 bg-gray-50 border-t border-gray-100 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-[10px] text-text-disabled">
              <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
              </svg>
              Movements are permanent — cannot be edited or deleted
            </div>
            <div class="flex gap-3">
              <button
                @click="handleClose"
                :disabled="isLoading"
                class="px-5 py-2.5 rounded-xl border border-gray-200 text-sm font-semibold hover:bg-white transition disabled:opacity-50"
              >
                Cancel
              </button>
              <button
                @click="handleSubmit"
                :disabled="!canSubmit || isLoading"
                class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
              >
                <svg
                  v-if="isLoading"
                  class="w-3.5 h-3.5 animate-spin"
                  fill="none"
                  viewBox="0 0 24 24"
                >
                  <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                  <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                </svg>
                <svg v-else class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                </svg>
                Record Movement
              </button>
            </div>
          </div>

        </div>
      </div>
    </Transition>
  </Teleport>
</template>
