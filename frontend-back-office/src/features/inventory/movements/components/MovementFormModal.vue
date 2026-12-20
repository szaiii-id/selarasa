<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import type { UserRole } from '@shared/types/auth';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type {
  CostInputMode,
  MovementType,
  RawMaterial,
  StockMovementPayload,
} from '@/features/inventory/types/inventory';
import type { MaterialOption } from '@/features/inventory/materials/composables/useMaterialOptions';
import {
  parseApiDecimal,
  parseLocaleNumber,
  toApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';
import { useMaterialUnits } from '../composables/useMaterialUnits';
import { useMovementPreview } from '../composables/useMovementPreview';
import { isAdjustmentType, movementCategory } from '../utils/movementTypeMeta';
import MovementMaterialField from './MovementMaterialField.vue';
import MovementTypeField from './MovementTypeField.vue';
import MovementQuantityUnitField from './MovementQuantityUnitField.vue';
import MovementCostFields from './MovementCostFields.vue';
import MovementPreviewPanel from './MovementPreviewPanel.vue';
import MovementReasonReferenceFields from './MovementReasonReferenceFields.vue';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  materialOptions: MaterialOption[];
  errors: Record<string, string[]>;
  userRole: UserRole | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: StockMovementPayload): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const descriptionId = useId();
const previewToggleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

// ==========================================
// FORM STATE
// ==========================================
interface MovementFormState {
  raw_material_id: number | '';
  movement_type: '' | MovementType;
  quantity: string;
  input_unit_id: number | '';
  cost_input_mode: CostInputMode;
  gross_total_cost: string;
  unit_cost: string;
  discount_amount: string;
  allocated_extra_cost: string;
  reason: string;
  reference_id: string;
  acknowledged: boolean;
}

const createInitialForm = (): MovementFormState => ({
  raw_material_id: '',
  movement_type: '',
  quantity: '',
  input_unit_id: '',
  cost_input_mode: 'total',
  gross_total_cost: '',
  unit_cost: '',
  discount_amount: '',
  allocated_extra_cost: '',
  reason: '',
  reference_id: '',
  acknowledged: false,
});

const form = ref<MovementFormState>(createInitialForm());
const unitTouched = ref(false);
const isPreviewOpen = ref(true);

// ==========================================
// SATUAN VALID UNTUK BAHAN
// ==========================================
const materialId = computed(() => form.value.raw_material_id);

const {
  units,
  baseUnit,
  isLoading: unitsLoading,
  error: unitsError,
  resolveDefaultUnitId,
  findUnit,
} = useMaterialUnits(materialId);

const selectedUnit = computed(
  () => findUnit(form.value.input_unit_id) ?? baseUnit.value,
);

const selectedMaterial = computed<RawMaterial | null>(() => {
  if (materialId.value === '') return null;

  const option = props.materialOptions.find((item) => item.value === materialId.value);
  if (!option) return null;

  return {
    id: option.value,
    name: option.label,
    sku: option.sku,
    unit: baseUnit.value?.code ?? option.unit,
    current_stock: option.currentStock,
    minimum_stock: option.minimumStock,
    is_low_stock: option.isLowStock,
    is_active: option.isActive,
    category_id: 0,
    created_at: null,
    updated_at: null,
  };
});

// Bahan berganti: satuan & ack lama tidak berlaku lagi.
watch(
  () => form.value.raw_material_id,
  () => {
    unitTouched.value = false;
    form.value.input_unit_id = '';
    form.value.acknowledged = false;
  },
);

// Daftar satuan tiba / tipe berubah: pilih default bila belum disentuh.
watch(
  [units, () => form.value.movement_type, () => form.value.raw_material_id],
  () => {
    if (units.value.length === 0) return;

    // Tanpa satuan dasar, satuan input tidak bisa dipakai: backend
    // menafsirkan jumlah dalam satuan lama bahan.
    if (baseUnit.value === null) {
      form.value.input_unit_id = '';
      return;
    }

    const stillValid = findUnit(form.value.input_unit_id) !== null;
    if (unitTouched.value && stillValid) return;

    form.value.input_unit_id = resolveDefaultUnitId(form.value.movement_type);
  },
);

const onUnitChange = (value: number | '') => {
  unitTouched.value = true;
  form.value.input_unit_id = value;
};

// ==========================================
// TIPE MOVEMENT
// ==========================================
const isAdjustment = computed(
  () => form.value.movement_type !== '' && isAdjustmentType(form.value.movement_type),
);
const isPurchase = computed(() => form.value.movement_type === 'PURCHASE_IN');

const onTypeChange = (type: MovementType) => {
  const previous = form.value.movement_type;
  const categoryChanged =
    previous === '' || movementCategory(previous) !== movementCategory(type);

  form.value.movement_type = type;
  form.value.acknowledged = false;

  // Pindah antar kategori: satuan kembali ke default kategori baru.
  if (categoryChanged) unitTouched.value = false;
};

// ==========================================
// ANGKA & BIAYA
// ==========================================
const parsedQuantity = computed(() => parseLocaleNumber(form.value.quantity, 'quantity'));
const parsedGross = computed(() => parseLocaleNumber(form.value.gross_total_cost, 'money'));
const parsedUnitCost = computed(() => parseLocaleNumber(form.value.unit_cost, 'money'));
const parsedDiscount = computed(() => parseLocaleNumber(form.value.discount_amount, 'money'));
const parsedExtra = computed(() => parseLocaleNumber(form.value.allocated_extra_cost, 'money'));

const costInputReady = computed(() => {
  if (!isPurchase.value) return true;
  if (form.value.cost_input_mode === 'total') return parsedGross.value !== null;
  return parsedUnitCost.value !== null;
});

const netCostEstimate = computed<number | null>(() => {
  if (!isPurchase.value) return null;

  const quantity = parsedQuantity.value ?? 0;
  const gross =
    form.value.cost_input_mode === 'total'
      ? parsedGross.value
      : parsedUnitCost.value === null
        ? null
        : parsedUnitCost.value * quantity;

  if (gross === null) return null;
  return gross - (parsedDiscount.value ?? 0) + (parsedExtra.value ?? 0);
});

const isNetCostValid = computed(
  () => netCostEstimate.value === null || netCostEstimate.value >= 0,
);

const buildPayload = (forPreview: boolean, acknowledge = false): StockMovementPayload | null => {
  if (form.value.raw_material_id === '' || form.value.movement_type === '') return null;

  const quantity = parsedQuantity.value;
  if (quantity === null || quantity === 0) return null;
  if (!isAdjustment.value && quantity < 0) return null;
  if (!costInputReady.value || !isNetCostValid.value) return null;

  const payload: StockMovementPayload = {
    raw_material_id: form.value.raw_material_id,
    movement_type: form.value.movement_type,
    reason: form.value.reason.trim(),
    reference_id: form.value.reference_id.trim() || null,
  };

  // Hanya dikirim saat admin/manager sudah memverifikasi anomali; backend
  // mengabaikannya untuk movement yang tidak memerlukan persetujuan.
  if (acknowledge) {
    payload.anomaly_acknowledged = true;
  }

  // Satuan input hanya valid bila bahan punya satuan dasar.
  if (form.value.input_unit_id !== '' && baseUnit.value !== null) {
    payload.input_qty = toApiDecimal(quantity, 4);
    payload.input_unit_id = form.value.input_unit_id;
  } else {
    payload.quantity = toApiDecimal(quantity, 4);
  }

  if (isPurchase.value) {
    payload.cost_input_mode = form.value.cost_input_mode;

    if (form.value.cost_input_mode === 'total') {
      payload.gross_total_cost = toApiDecimal(parsedGross.value, 2, 'money');
    } else {
      payload.unit_cost = toApiDecimal(parsedUnitCost.value, 2, 'money');
    }

    if (parsedDiscount.value !== null) {
      payload.discount_amount = toApiDecimal(parsedDiscount.value, 2, 'money');
    }
    if (parsedExtra.value !== null) {
      payload.allocated_extra_cost = toApiDecimal(parsedExtra.value, 2, 'money');
    }
  }

  // Reason wajib di backend; pratinjau tetap jalan sebelum alasan diisi.
  if (forPreview && payload.reason.length < 3) payload.reason = 'Pratinjau';

  return payload;
};

// ==========================================
// PRATINJAU (debounce 300 ms, server-side)
// ==========================================
const previewPayload = computed(() => buildPayload(true));

const { preview, isLoading: previewLoading, error: previewError } = useMovementPreview(previewPayload);

// ==========================================
// VALIDASI SUBMIT
// ==========================================
const ackRequired = computed(
  () =>
    preview.value?.requires_approval === true &&
    (props.userRole === 'admin' || props.userRole === 'manager'),
);

const ackSatisfied = computed(() => !ackRequired.value || form.value.acknowledged);

const submitPayload = computed(
  () => buildPayload(false, ackRequired.value && form.value.acknowledged)
);
const isReasonValid = computed(
  () => form.value.reason.trim().length >= (ackRequired.value ? 10 : 3)
);

const isStockValid = computed(() => {
  const after = parseApiDecimal(preview.value?.stock_after ?? null);
  return after === null || after >= 0;
});

const canSubmit = computed(
  () =>
    submitPayload.value !== null &&
    isReasonValid.value &&
    ackSatisfied.value &&
    isStockValid.value,
);

// ==========================================
// RESET SAAT DIBUKA
// ==========================================
watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;
    form.value = createInitialForm();
    unitTouched.value = false;
    isPreviewOpen.value = true;
  },
  { immediate: true },
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  const payload = submitPayload.value;
  if (!canSubmit.value || props.isLoading || payload === null) return;
  emit('submit', payload);
};

const handleClose = () => {
  if (props.isLoading) return;
  emit('close');
};

const setAcknowledged = (value: boolean) => {
  form.value.acknowledged = value;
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
        class="fixed inset-0 z-50 flex items-start sm:items-center justify-center p-3 sm:p-4 bg-black/40 backdrop-blur-sm overflow-y-auto"
        @click.self="handleClose"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="descriptionId"
          tabindex="-1"
          class="w-full max-w-5xl bg-white rounded-3xl shadow-2xl overflow-hidden my-3 sm:my-8 outline-none"
        >
          <!-- ========================================== -->
          <!-- HEADER                                     -->
          <!-- ========================================== -->
          <div class="px-5 sm:px-8 py-5 border-b border-gray-100 flex items-center justify-between gap-3">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">Catat Stock Movement</h2>
              <p :id="descriptionId" class="text-xs text-text-secondary mt-0.5">
                Masukkan material, satuan, dan biaya nota. Pratinjau dihitung server sebelum disimpan.
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog"
              @click="handleClose"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center shrink-0"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- ========================================== -->
          <!-- BODY                                       -->
          <!-- ========================================== -->
          <div class="max-h-[72vh] overflow-y-auto">
            <div class="grid lg:grid-cols-[minmax(0,1fr)_340px]">
              <!-- Form -->
              <div class="px-5 sm:px-8 py-6 space-y-5">
                <MovementMaterialField
                  :model-value="form.raw_material_id"
                  :material-options="materialOptions"
                  :selected-material="selectedMaterial"
                  :errors="errors"
                  @update:model-value="form.raw_material_id = $event"
                />

                <MovementTypeField
                  :movement-type="form.movement_type"
                  :errors="errors"
                  @update:movement-type="onTypeChange"
                />

                <MovementQuantityUnitField
                  :quantity="form.quantity"
                  :unit-id="form.input_unit_id"
                  :units="units"
                  :base-unit="baseUnit"
                  :units-loading="unitsLoading"
                  :units-error="unitsError"
                  :is-adjustment="isAdjustment"
                  :errors="errors"
                  @update:quantity="form.quantity = $event"
                  @update:unit-id="onUnitChange"
                />

                <MovementCostFields
                  v-if="isPurchase"
                  :cost-input-mode="form.cost_input_mode"
                  :gross-total-cost="form.gross_total_cost"
                  :unit-cost="form.unit_cost"
                  :discount-amount="form.discount_amount"
                  :allocated-extra-cost="form.allocated_extra_cost"
                  :input-unit-code="selectedUnit?.code ?? ''"
                  :errors="errors"
                  @update:cost-input-mode="form.cost_input_mode = $event"
                  @update:gross-total-cost="form.gross_total_cost = $event"
                  @update:unit-cost="form.unit_cost = $event"
                  @update:discount-amount="form.discount_amount = $event"
                  @update:allocated-extra-cost="form.allocated_extra_cost = $event"
                />

                <p
                  v-if="isPurchase && netCostEstimate !== null && netCostEstimate < 0"
                  class="text-[10px] text-error font-medium"
                >
                  Total bersih tidak boleh negatif: diskon melebihi total nota.
                </p>

                <MovementReasonReferenceFields
                  :reason="form.reason"
                  :reference-id="form.reference_id ?? ''"
                  :errors="errors"
                  @update:reason="form.reason = $event"
                  @update:reference-id="form.reference_id = $event"
                />
              </div>

              <!-- Preview -->
              <aside class="px-5 sm:px-8 lg:px-5 py-5 border-t lg:border-t-0 lg:border-l border-gray-100 bg-gray-50/50">
                <button
                  type="button"
                  class="lg:hidden w-full flex items-center justify-between gap-2 pb-3 text-[10px] font-bold uppercase tracking-widest text-text-secondary outline-none focus-visible:ring-2 focus-visible:ring-primary/40 rounded"
                  :aria-expanded="isPreviewOpen"
                  :aria-controls="previewToggleId"
                  @click="isPreviewOpen = !isPreviewOpen"
                >
                  Pratinjau Perhitungan
                  <svg
                    class="w-3.5 h-3.5 transition-transform"
                    :class="isPreviewOpen ? 'rotate-180' : ''"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2.5"
                    viewBox="0 0 24 24"
                    aria-hidden="true"
                  >
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                  </svg>
                </button>

                <div
                  :id="previewToggleId"
                  :class="isPreviewOpen ? 'block' : 'hidden lg:block'"
                >
                  <div class="lg:sticky lg:top-0">
                    <MovementPreviewPanel
                      :preview="preview"
                      :is-loading="previewLoading"
                      :error="previewError"
                      :errors="errors"
                      :user-role="userRole"
                      :acknowledged="form.acknowledged"
                      :reason-length="form.reason.trim().length"
                      :has-material="form.raw_material_id !== ''"
                      @update:acknowledged="setAcknowledged"
                    />
                  </div>
                </div>
              </aside>
            </div>
          </div>

          <!-- ========================================== -->
          <!-- FOOTER                                     -->
          <!-- ========================================== -->
          <div class="px-5 sm:px-8 py-4 bg-gray-50 border-t border-gray-100 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-[10px] text-text-disabled">
              <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
              </svg>
              Movement permanen — tidak bisa diubah atau dihapus
            </div>
            <div class="flex gap-3 ml-auto">
              <button
                type="button"
                @click="handleClose"
                :disabled="isLoading"
                class="px-5 py-2.5 rounded-xl border border-gray-200 text-sm font-semibold hover:bg-white transition disabled:opacity-50"
              >
                Batal
              </button>
              <button
                type="button"
                @click="handleSubmit"
                :disabled="!canSubmit || isLoading"
                class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
              >
                <svg
                  v-if="isLoading"
                  class="w-3.5 h-3.5 animate-spin"
                  fill="none"
                  viewBox="0 0 24 24"
                  aria-hidden="true"
                >
                  <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                  <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                </svg>
                <svg v-else class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                </svg>
                Simpan Movement
              </button>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
