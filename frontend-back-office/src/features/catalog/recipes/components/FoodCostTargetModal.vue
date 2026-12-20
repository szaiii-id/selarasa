<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import { formatPercentInput, normalizePercentInput } from '../utils/percent';
import type { CatalogSetting, CatalogSettingPayload } from '../types/recipe';

const props = defineProps<{
  isOpen: boolean;
  /** Reading the current policy from the API. */
  isLoading: boolean;
  /** Saving the new policy. */
  isSaving: boolean;
  setting: CatalogSetting | null;
  /** Admin only: managers see the value without the save action. */
  canEdit: boolean;
  errors: Record<string, string[]>;
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: CatalogSettingPayload): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isSaving,
  onClose: () => emit('close'),
});

// ==========================================
// FORM STATE
// ==========================================
/** Displayed the id-ID way; normalized to a dot decimal on submit. */
const form = ref('');
/** Last value written into the input, to tell typing from a late API response. */
const seeded = ref('');

const normalized = computed(() => normalizePercentInput(form.value));
const isInvalid = computed(() => form.value.trim() !== '' && normalized.value === null);
const isValid = computed(() => normalized.value !== null);

const fieldError = computed(() => props.errors.target_food_cost_percent?.[0] ?? null);

const { formatDateTime } = useDateFormat();

const settingMeta = computed(() => {
  if (!props.setting?.updated_at) return null;
  const author = props.setting.updated_by ? ` oleh ${props.setting.updated_by}` : '';
  return `Terakhir diubah ${formatDateTime(props.setting.updated_at)}${author}.`;
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;
    form.value = formatPercentInput(props.setting?.target_food_cost_percent);
    seeded.value = form.value;
  },
  { immediate: true },
);

// A fetch that resolves after opening may refresh the field, but never
// overwrites what the user has already typed.
watch(
  () => props.setting,
  (setting) => {
    if (!props.isOpen || !setting) return;
    if (form.value !== seeded.value) return;

    form.value = formatPercentInput(setting.target_food_cost_percent);
    seeded.value = form.value;
  },
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!props.canEdit || props.isSaving || normalized.value === null) return;
  emit('submit', { target_food_cost_percent: normalized.value });
};

const handleClose = () => {
  if (props.isSaving) return;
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
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-sm"
        @click.self="handleClose"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          class="w-full max-w-md bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none max-h-[90vh] flex flex-col"
        >
          <!-- Header -->
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between gap-3 shrink-0">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">Target food cost</h2>
              <p class="text-xs text-text-secondary mt-0.5">
                Batas food cost yang dipakai untuk menandai margin varian.
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog"
              @click="handleClose"
              class="w-8 h-8 shrink-0 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- Body -->
          <form class="px-6 py-5 space-y-5 overflow-y-auto overscroll-contain" @submit.prevent="handleSubmit">
            <div
              v-if="generalError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex gap-2"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
              </svg>
              <span>{{ generalError }}</span>
            </div>

            <!-- Loading the current policy -->
            <div v-if="isLoading && !setting" class="flex items-center gap-3 text-xs text-text-secondary" role="status">
              <span
                class="w-4 h-4 rounded-full border-2 border-primary border-t-transparent animate-spin"
                aria-hidden="true"
              ></span>
              Memuat target food cost…
            </div>

            <!-- Target -->
            <div>
              <label for="food-cost-target" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Target food cost (%)
                <span v-if="canEdit" class="text-error" aria-hidden="true">*</span>
              </label>
              <input
                id="food-cost-target"
                v-model="form"
                type="text"
                inputmode="decimal"
                name="target_food_cost_percent"
                autocomplete="off"
                placeholder="Contoh: 35"
                :disabled="!canEdit || (isLoading && !setting)"
                :aria-invalid="(isInvalid && form.trim() !== '') || !!fieldError"
                :aria-describedby="
                  fieldError || (isInvalid && form.trim() !== '')
                    ? 'food-cost-target-error'
                    : 'food-cost-target-hint'
                "
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30 disabled:opacity-60 disabled:cursor-not-allowed"
                :class="
                  fieldError || (isInvalid && form.trim() !== '')
                    ? 'border-error'
                    : 'border-white/70'
                "
              />

              <p
                v-if="fieldError || (isInvalid && form.trim() !== '')"
                id="food-cost-target-error"
                class="mt-1.5 text-[11px] text-error font-medium"
              >
                {{ fieldError ?? 'Masukkan angka antara 0,01 dan 100 dengan maksimal dua desimal.' }}
              </p>
              <p v-else id="food-cost-target-hint" class="mt-1.5 text-[10px] text-text-secondary">
                Antara 0,01 dan 100. Ditampilkan format id-ID, dikirim sebagai desimal titik
                {{ normalized ? `(${normalized})` : '(contoh: 35.00)' }}.
              </p>
            </div>

            <!-- Read-only notice (manager) -->
            <div
              v-if="!canEdit"
              class="p-3 rounded-xl bg-info/5 border border-info/20 text-xs text-info flex gap-2"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
              <span>Hanya admin yang dapat mengubah target food cost.</span>
            </div>

            <p v-if="settingMeta" class="text-[10px] text-text-secondary">
              {{ settingMeta }}
            </p>
          </form>

          <!-- Footer -->
          <div class="px-6 py-4 border-t border-white/60 flex justify-end gap-3 shrink-0">
            <button
              type="button"
              @click="handleClose"
              :disabled="isSaving"
              class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
            >
              {{ canEdit ? 'Batal' : 'Tutup' }}
            </button>
            <button
              v-if="canEdit"
              type="button"
              @click="handleSubmit"
              :disabled="isSaving || !isValid"
              class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
            >
              <svg v-if="isSaving" class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
              </svg>
              Simpan target
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
