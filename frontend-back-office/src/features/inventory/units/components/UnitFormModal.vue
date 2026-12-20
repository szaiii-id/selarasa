<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import AffectedVariantsAlert from '@/shared/components/common/AffectedVariantsAlert.vue';
import type { AffectedVariant } from '@/shared/utils/affectedVariants';
import type { Unit, UnitDimension, UnitPayload } from '../types/unit';
import { UNIT_DIMENSION_OPTIONS } from '../types/unit';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  unitToEdit: Unit | null;
  errors: Record<string, string[]>;
  /** Varian yang memblokir perubahan ini (409 affected_variants). */
  affectedVariants?: AffectedVariant[];
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: UnitPayload): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const descriptionId = useId();
const codeId = useId();
const nameId = useId();
const dimensionId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

// ==========================================
// FORM STATE
// ==========================================
interface UnitFormState {
  code: string;
  name: string;
  dimension: UnitDimension | '';
  is_active: boolean;
}

const form = ref<UnitFormState>({
  code: '',
  name: '',
  dimension: '',
  is_active: true,
});

const isEditing = computed(() => !!props.unitToEdit);

const conflictVariants = computed(() => props.affectedVariants ?? []);

const isValid = computed(
  () =>
    form.value.code.trim().length > 0 &&
    form.value.name.trim().length > 0 &&
    form.value.dimension !== ''
);

// ==========================================
// RESET FORM ON OPEN
// ==========================================
watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    if (props.unitToEdit) {
      form.value = {
        code: props.unitToEdit.code,
        name: props.unitToEdit.name,
        dimension: props.unitToEdit.dimension,
        is_active: props.unitToEdit.is_active,
      };
    } else {
      form.value = { code: '', name: '', dimension: '', is_active: true };
    }
  },
  { immediate: true }
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  emit('submit', {
    code: form.value.code.trim().toUpperCase(),
    name: form.value.name.trim(),
    dimension: form.value.dimension as UnitDimension,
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
          class="w-full max-w-lg bg-white rounded-3xl shadow-2xl overflow-hidden my-8 outline-none"
        >
          <!-- HEADER -->
          <div class="px-6 py-5 border-b border-custom-border/60 flex items-center justify-between">
            <div>
              <h3 :id="titleId" class="text-lg font-bold">
                {{ isEditing ? 'Edit Satuan' : 'Tambah Satuan' }}
              </h3>
              <p :id="descriptionId" class="text-xs text-text-secondary mt-0.5">
                {{
                  isEditing
                    ? 'Perbarui data satuan. Kode satuan harus unik.'
                    : 'Daftarkan satuan baru untuk master inventori.'
                }}
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center"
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
              title="Satuan masih dipakai resep aktif"
              description="Perubahan ini ditolak. Sesuaikan resep varian berikut terlebih dahulu, lalu simpan ulang."
            />

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <!-- Code -->
              <div>
                <label :for="codeId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Kode <span class="text-error">*</span>
                </label>
                <input
                  :id="codeId"
                  v-model="form.code"
                  type="text"
                  placeholder="cth. KARTON"
                  maxlength="20"
                  autocomplete="off"
                  spellcheck="false"
                  :aria-invalid="!!errors.code"
                  :aria-describedby="errors.code ? `${codeId}-error` : `${codeId}-hint`"
                  class="w-full px-4 py-2.5 rounded-xl bg-gray-50 border text-sm font-mono uppercase outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.code ? 'border-error' : 'border-gray-200'"
                />
                <p v-if="errors.code" :id="`${codeId}-error`" class="mt-1.5 text-[10px] text-error font-medium">
                  {{ errors.code[0] }}
                </p>
                <p v-else :id="`${codeId}-hint`" class="mt-1.5 text-[10px] text-disabled">
                  Disimpan dalam huruf kapital, maks. 20 karakter.
                </p>
              </div>

              <!-- Dimension -->
              <div>
                <label :for="dimensionId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Dimensi <span class="text-error">*</span>
                </label>
                <div class="relative">
                  <select
                    :id="dimensionId"
                    v-model="form.dimension"
                    :aria-invalid="!!errors.dimension"
                    class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-gray-50 border text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
                    :class="errors.dimension ? 'border-error' : 'border-gray-200'"
                  >
                    <option value="" disabled>-- Pilih dimensi --</option>
                    <option v-for="option in UNIT_DIMENSION_OPTIONS" :key="option.value" :value="option.value">
                      {{ option.label }}
                    </option>
                  </select>
                  <svg
                    class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-disabled pointer-events-none"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2.5"
                    viewBox="0 0 24 24"
                    aria-hidden="true"
                  >
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                  </svg>
                </div>
                <p v-if="errors.dimension" class="mt-1.5 text-[10px] text-error font-medium">
                  {{ errors.dimension[0] }}
                </p>
                <p v-else class="mt-1.5 text-[10px] text-disabled">
                  Massa, volume, hitungan, atau kemasan.
                </p>
              </div>
            </div>

            <!-- Name -->
            <div>
              <label :for="nameId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Nama Satuan <span class="text-error">*</span>
              </label>
              <input
                :id="nameId"
                v-model="form.name"
                type="text"
                placeholder="cth. Karton"
                maxlength="100"
                :aria-invalid="!!errors.name"
                class="w-full px-4 py-2.5 rounded-xl bg-gray-50 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="errors.name ? 'border-error' : 'border-gray-200'"
              />
              <p v-if="errors.name" class="mt-1.5 text-[10px] text-error font-medium">
                {{ errors.name[0] }}
              </p>
              <p v-else class="mt-1.5 text-[10px] text-disabled">
                {{ form.name.length }}/100 karakter
              </p>
            </div>

            <!-- Active toggle -->
            <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 flex items-center justify-between gap-4">
              <div>
                <p class="text-sm font-bold">Status Aktif</p>
                <p class="text-xs text-text-secondary mt-0.5">
                  Satuan nonaktif tidak muncul di pilihan form bahan atau movement baru.
                </p>
              </div>
              <button
                type="button"
                role="switch"
                :aria-checked="form.is_active"
                aria-label="Status aktif satuan"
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
              {{ isEditing ? 'Simpan Perubahan' : 'Tambah Satuan' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
