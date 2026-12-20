<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import AffectedVariantsAlert from '@/shared/components/common/AffectedVariantsAlert.vue';
import type { AffectedVariant } from '@/shared/utils/affectedVariants';
import type {
  ConversionSummary,
  Unit,
  UnitConversion,
  UnitConversionPayload,
  UnitConversionScope,
} from '../types/unit';
import { summarizeConversion } from '../composables/useConversionChain';
import ConversionChainSummary from './ConversionChainSummary.vue';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  scope: UnitConversionScope;
  ingredient: { id: number; name: string } | null;
  conversionToEdit: UnitConversion | null;
  units: Unit[];
  /** Konversi yang sudah ada (global + bahan terpilih) untuk preview rantai. */
  pool: UnitConversion[];
  baseUnitId: number | null;
  errors: Record<string, string[]>;
  /** Varian yang memblokir perubahan ini (409 affected_variants). */
  affectedVariants?: AffectedVariant[];
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: UnitConversionPayload): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const descriptionId = useId();
const fromId = useId();
const toId = useId();
const multiplierId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

// ==========================================
// FORM STATE
// ==========================================
interface ConversionFormState {
  from_unit_id: number | '';
  to_unit_id: number | '';
  multiplier: number | '';
  is_active: boolean;
}

const form = ref<ConversionFormState>({
  from_unit_id: '',
  to_unit_id: '',
  multiplier: '',
  is_active: true,
});

const isEditing = computed(() => !!props.conversionToEdit);
const conflictVariants = computed(() => props.affectedVariants ?? []);

const unitOptions = computed(() => {
  const referenced = new Set<number>();

  // Satuan nonaktif yang sudah dipakai konversi ini tetap harus muncul
  // agar nilai select tidak hilang saat edit.
  if (props.conversionToEdit) {
    referenced.add(props.conversionToEdit.from_unit_id);
    referenced.add(props.conversionToEdit.to_unit_id);
  }

  return props.units.filter((unit) => unit.is_active || referenced.has(unit.id));
});

const codeOf = (unitId: number | ''): string =>
  unitId === '' ? '?' : props.units.find((unit) => unit.id === unitId)?.code ?? `#${unitId}`;

// ==========================================
// RESET FORM ON OPEN
// ==========================================
watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    if (props.conversionToEdit) {
      form.value = {
        from_unit_id: props.conversionToEdit.from_unit_id,
        to_unit_id: props.conversionToEdit.to_unit_id,
        multiplier: Number(props.conversionToEdit.multiplier),
        is_active: props.conversionToEdit.is_active,
      };
    } else {
      form.value = { from_unit_id: '', to_unit_id: '', multiplier: '', is_active: true };
    }
  },
  { immediate: true }
);

// ==========================================
// LIVE PREVIEW
// ==========================================
const draftConversion = computed<UnitConversion | null>(() => {
  if (form.value.from_unit_id === '' || form.value.to_unit_id === '' || form.value.multiplier === '') {
    return null;
  }

  return {
    id: props.conversionToEdit?.id ?? -1,
    ingredient_id: props.scope === 'ingredient' ? props.ingredient?.id ?? null : null,
    scope: props.scope,
    from_unit_id: Number(form.value.from_unit_id),
    to_unit_id: Number(form.value.to_unit_id),
    multiplier: String(form.value.multiplier),
    is_active: true,
    created_at: null,
    updated_at: null,
  };
});

const previewSummary = computed<ConversionSummary | null>(() => {
  if (!draftConversion.value) return null;

  const draft = draftConversion.value;
  const pool = props.pool.filter((conversion) => conversion.id !== draft.id);

  return summarizeConversion(draft, props.units, [...pool, draft], props.baseUnitId);
});

// ==========================================
// VALIDATION
// ==========================================
const multiplierValid = computed(() => {
  const value = Number(form.value.multiplier);
  if (!Number.isFinite(value) || value <= 0) return false;

  const decimals = String(form.value.multiplier).split('.')[1]?.length ?? 0;
  return decimals <= 4;
});

const isValid = computed(
  () =>
    form.value.from_unit_id !== '' &&
    form.value.to_unit_id !== '' &&
    form.value.from_unit_id !== form.value.to_unit_id &&
    multiplierValid.value
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  emit('submit', {
    ingredient_id: props.scope === 'ingredient' ? props.ingredient?.id ?? null : null,
    from_unit_id: Number(form.value.from_unit_id),
    to_unit_id: Number(form.value.to_unit_id),
    multiplier: Number(form.value.multiplier),
    is_active: form.value.is_active,
  });
};

const handleClose = () => {
  if (props.isLoading) return;
  emit('close');
};

const toggleActive = () => {
  form.value.is_active = !form.value.is_active;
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
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="descriptionId"
          tabindex="-1"
          class="w-full max-w-xl bg-white rounded-3xl shadow-2xl overflow-hidden my-8 outline-none"
        >
          <!-- HEADER -->
          <div class="px-6 py-5 border-b border-custom-border/60 flex items-center justify-between">
            <div class="min-w-0">
              <h3 :id="titleId" class="text-lg font-bold">
                {{ isEditing ? 'Edit Konversi' : 'Tambah Konversi' }}
              </h3>
              <p :id="descriptionId" class="text-xs text-text-secondary mt-0.5">
                {{
                  scope === 'ingredient'
                    ? `Aturan khusus bahan${ingredient ? ` ${ingredient.name}` : ''} — menimpa aturan global untuk pasangan unit yang sama.`
                    : 'Aturan global berlaku untuk semua bahan.'
                }}
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center shrink-0 ml-2"
              @click="handleClose"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- BODY -->
          <div class="px-6 py-5 space-y-5 max-h-[70vh] overflow-y-auto">
            <AffectedVariantsAlert
              v-if="conflictVariants.length > 0"
              :variants="conflictVariants"
              title="Konversi masih dibutuhkan resep aktif"
              description="Perubahan ini ditolak. Sesuaikan resep varian berikut terlebih dahulu, lalu simpan ulang."
            />

            <!-- Scope indicator -->
            <div
              class="p-3 rounded-xl border text-xs flex gap-2"
              :class="scope === 'ingredient' ? 'bg-primary/5 border-primary/20 text-primary' : 'bg-info/5 border-info/20 text-info'"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
              <span v-if="scope === 'ingredient'">
                Ruang lingkup:
                <strong>{{ ingredient?.name ?? 'Bahan terpilih' }}</strong>.
                Konversi global untuk pasangan yang sama tetap dipakai bahan lain.
              </span>
              <span v-else>
                Ruang lingkup: <strong>Global</strong> — berlaku untuk semua bahan yang belum punya aturan khusus.
              </span>
            </div>

            <!-- From / To -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label :for="fromId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Dari Satuan <span class="text-error">*</span>
                </label>
                <div class="relative">
                  <select
                    :id="fromId"
                    v-model="form.from_unit_id"
                    :aria-invalid="!!errors.from_unit_id"
                    class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-gray-50 border text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
                    :class="errors.from_unit_id ? 'border-error' : 'border-gray-200'"
                  >
                    <option value="" disabled>-- Pilih satuan --</option>
                    <option v-for="unit in unitOptions" :key="unit.id" :value="unit.id">
                      {{ unit.code }} — {{ unit.name }}
                    </option>
                  </select>
                  <svg class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-disabled pointer-events-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                  </svg>
                </div>
                <p v-if="errors.from_unit_id" class="mt-1.5 text-[10px] text-error font-medium">
                  {{ errors.from_unit_id[0] }}
                </p>
              </div>

              <div>
                <label :for="toId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Ke Satuan <span class="text-error">*</span>
                </label>
                <div class="relative">
                  <select
                    :id="toId"
                    v-model="form.to_unit_id"
                    :aria-invalid="!!errors.to_unit_id"
                    class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-gray-50 border text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
                    :class="errors.to_unit_id ? 'border-error' : 'border-gray-200'"
                  >
                    <option value="" disabled>-- Pilih satuan --</option>
                    <option v-for="unit in unitOptions" :key="unit.id" :value="unit.id">
                      {{ unit.code }} — {{ unit.name }}
                    </option>
                  </select>
                  <svg class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-disabled pointer-events-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                  </svg>
                </div>
                <p v-if="errors.to_unit_id" class="mt-1.5 text-[10px] text-error font-medium">
                  {{ errors.to_unit_id[0] }}
                </p>
              </div>
            </div>

            <!-- Multiplier -->
            <div>
              <label :for="multiplierId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Pengali <span class="text-error">*</span>
              </label>
              <div class="flex items-center gap-3">
                <span class="font-mono text-sm font-bold text-text-secondary whitespace-nowrap">
                  1 {{ codeOf(form.from_unit_id) }} =
                </span>
                <input
                  :id="multiplierId"
                  v-model.number="form.multiplier"
                  type="number"
                  step="0.0001"
                  min="0.0001"
                  inputmode="decimal"
                  placeholder="12"
                  :aria-invalid="!!errors.multiplier || (form.multiplier !== '' && !multiplierValid)"
                  class="flex-1 min-w-0 px-4 py-2.5 rounded-xl bg-gray-50 border text-sm font-mono font-bold outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.multiplier ? 'border-error' : 'border-gray-200'"
                />
                <span class="font-mono text-sm font-bold text-text-secondary whitespace-nowrap">
                  {{ codeOf(form.to_unit_id) }}
                </span>
              </div>
              <p v-if="errors.multiplier" class="mt-1.5 text-[10px] text-error font-medium">
                {{ errors.multiplier[0] }}
              </p>
              <p v-else-if="form.multiplier !== '' && !multiplierValid" class="mt-1.5 text-[10px] text-error font-medium">
                Pengali harus lebih dari 0 dan maksimal 4 angka desimal.
              </p>
              <p v-else class="mt-1.5 text-[10px] text-disabled">
                Contoh: 1 KARTON = 12 KOTAK diisi dengan Dari KARTON, Ke KOTAK, pengali 12.
              </p>
            </div>

            <!-- Live preview -->
            <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 space-y-2">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
                Pratinjau Rantai
              </p>
              <ConversionChainSummary :summary="previewSummary" />
              <p v-if="!previewSummary" class="text-xs text-disabled">
                Isi satuan asal, tujuan, dan pengali untuk melihat ringkasan.
              </p>
            </div>

            <!-- Active toggle -->
            <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-between gap-4">
              <div>
                <p class="text-sm font-bold">Status Aktif</p>
                <p class="text-xs text-text-secondary mt-0.5">
                  Konversi nonaktif diabaikan saat menghitung rantai.
                </p>
              </div>
              <button
                type="button"
                role="switch"
                :aria-checked="form.is_active"
                aria-label="Status aktif konversi"
                class="w-12 h-6 rounded-full relative transition-colors shrink-0 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                :class="form.is_active ? 'bg-success' : 'bg-gray-300'"
                @click="toggleActive"
              >
                <span
                  class="absolute top-0.5 w-5 h-5 rounded-full bg-white shadow transition-[left,right]"
                  :class="form.is_active ? 'right-0.5' : 'left-0.5'"
                ></span>
              </button>
            </div>
          </div>

          <!-- FOOTER -->
          <div class="px-6 py-4 bg-gray-50 border-t border-custom-border/60 flex justify-end gap-3">
            <button
              type="button"
              :disabled="isLoading"
              class="px-5 py-2.5 rounded-xl border border-gray-200 text-sm font-semibold hover:bg-white transition disabled:opacity-50 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="handleClose"
            >
              Batal
            </button>
            <button
              type="button"
              :disabled="isLoading || !isValid"
              class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="handleSubmit"
            >
              <svg v-if="isLoading" class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
              </svg>
              {{ isEditing ? 'Simpan Perubahan' : 'Tambah Konversi' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
