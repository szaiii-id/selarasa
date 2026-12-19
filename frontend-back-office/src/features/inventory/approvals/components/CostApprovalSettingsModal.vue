<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import {
  DEFAULT_COST_VARIANCE_THRESHOLD,
  type InventorySetting,
} from '../types/approval';
import {
  parseApiDecimal,
  parseLocaleNumber,
} from '@/features/inventory/shared/utils/inventoryNumber';

const props = defineProps<{
  isOpen: boolean;
  setting: InventorySetting | null;
  isLoading: boolean;
  isSaving: boolean;
  errors: Record<string, string[]>;
  serverError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'save', thresholdPercent: number): void;
  (e: 'retry'): void;
}>();

// ==========================================
// A11Y & FOCUS
// ==========================================
const titleId = useId();
const descriptionId = useId();
const inputId = useId();
const helpId = useId();
const errorId = useId();

const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isSaving,
  onClose: () => emit('close'),
});

// ==========================================
// STATE
// ==========================================
const thresholdInput = ref('');
const touched = ref(false);

const currentThreshold = computed(
  () =>
    parseApiDecimal(props.setting?.cost_variance_threshold_percent ?? null) ??
    DEFAULT_COST_VARIANCE_THRESHOLD,
);

watch(
  () => [props.isOpen, props.setting?.cost_variance_threshold_percent] as const,
  ([isOpen]) => {
    if (!isOpen) return;
    thresholdInput.value = String(currentThreshold.value);
    touched.value = false;
  },
  { immediate: true },
);

// ==========================================
// VALIDATION
// ==========================================
const parsedThreshold = computed(() => parseLocaleNumber(thresholdInput.value, 'quantity'));

const localError = computed<string | null>(() => {
  if (!touched.value) return null;
  if (thresholdInput.value.trim() === '') return 'Ambang deviasi wajib diisi.';

  const parsed = parsedThreshold.value;
  if (parsed === null) return 'Masukkan angka yang valid.';
  if (parsed < 0 || parsed > 100) return 'Ambang harus di antara 0 dan 100 persen.';
  return null;
});

const fieldServerError = computed(
  () => props.errors.cost_variance_threshold_percent?.[0] ?? null,
);
const displayError = computed(() => localError.value ?? fieldServerError.value);

const canSave = computed(
  () => !props.isSaving && parsedThreshold.value !== null && parsedThreshold.value >= 0 && parsedThreshold.value <= 100,
);

// ==========================================
// ACTIONS
// ==========================================
const submit = (): void => {
  touched.value = true;
  if (!canSave.value) return;

  const parsed = parsedThreshold.value;
  if (parsed === null) return;

  emit('save', Number(parsed.toFixed(2)));
};

const close = (): void => {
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
        @click.self="close"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="descriptionId"
          tabindex="-1"
          class="w-full max-w-md bg-white rounded-3xl shadow-2xl overflow-hidden outline-none"
        >
          <!-- HEADER -->
          <div class="px-6 py-5 border-b border-gray-100 flex items-start justify-between gap-3">
            <div>
              <h2 :id="titleId" class="text-lg font-bold">Pengaturan Ambang Deviasi</h2>
              <p :id="descriptionId" class="text-xs text-text-secondary mt-0.5">
                Batas selisih harga yang memicu persetujuan.
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog pengaturan"
              :disabled="isSaving"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center shrink-0 disabled:opacity-50"
              @click="close"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- BODY -->
          <div class="px-6 py-5 space-y-4">
            <!-- Loading awal -->
            <div v-if="isLoading && !setting" class="space-y-3" role="status" aria-label="Memuat pengaturan">
              <div class="h-4 w-2/3 rounded bg-gray-100 animate-pulse"></div>
              <div class="h-10 rounded-xl bg-gray-100 animate-pulse"></div>
              <span class="sr-only">Memuat pengaturan...</span>
            </div>

            <!-- Gagal memuat -->
            <div v-else-if="serverError && !setting" class="text-center py-2">
              <p class="text-xs font-semibold text-error">{{ serverError }}</p>
              <button
                type="button"
                class="mt-3 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold hover:opacity-90 transition"
                @click="$emit('retry')"
              >
                Coba Lagi
              </button>
            </div>

            <!-- FORM -->
            <template v-else>
              <div v-if="setting" class="rounded-xl bg-background/60 border border-white/60 p-3 text-[11px] text-text-secondary">
                Outlet:
                <strong class="text-text-primary">
                  {{ setting.outlet_name ?? setting.outlet_code ?? `#${setting.outlet_id}` }}
                </strong>
                · Ambang saat ini
                <strong class="text-text-primary">{{ currentThreshold }}%</strong>
              </div>

              <div>
                <label :for="inputId" class="block text-xs font-bold text-text-primary mb-1.5">
                  Ambang deviasi biaya (%)
                </label>
                <div class="relative">
                  <input
                    :id="inputId"
                    v-model="thresholdInput"
                    type="text"
                    inputmode="decimal"
                    :disabled="isSaving"
                    :aria-describedby="`${helpId}${displayError ? ` ${errorId}` : ''}`"
                    :aria-invalid="displayError ? 'true' : 'false'"
                    class="w-full pl-3.5 pr-9 py-2.5 rounded-xl border bg-white text-sm font-mono outline-none transition focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-60"
                    :class="displayError ? 'border-error/50' : 'border-gray-200'"
                    placeholder="30"
                    @blur="touched = true"
                  />
                  <span class="absolute inset-y-0 right-3 flex items-center text-xs font-bold text-text-secondary" aria-hidden="true">
                    %
                  </span>
                </div>
                <p :id="helpId" class="text-[10px] text-text-secondary mt-1.5">
                  Pembelian dengan deviasi harga di atas nilai ini masuk antrean Persetujuan Biaya. Nilai 0–100.
                </p>
                <p
                  v-if="displayError"
                  :id="errorId"
                  role="alert"
                  class="text-[10px] font-semibold text-error mt-1"
                >
                  {{ displayError }}
                </p>
              </div>
            </template>
          </div>

          <!-- FOOTER -->
          <div class="px-6 py-4 border-t border-gray-100 bg-white/60 flex items-center justify-end gap-2">
            <button
              type="button"
              :disabled="isSaving"
              class="px-4 py-2.5 rounded-xl border border-gray-200 text-text-primary text-xs font-bold hover:bg-gray-50 transition disabled:opacity-60"
              @click="close"
            >
              Batal
            </button>
            <button
              type="button"
              :disabled="!canSave"
              class="px-4 py-2.5 rounded-xl bg-primary text-white text-xs font-bold shadow hover:opacity-90 transition inline-flex items-center gap-1.5 disabled:opacity-60 disabled:cursor-not-allowed"
              @click="submit"
            >
              <span
                v-if="isSaving"
                class="w-3 h-3 rounded-full border-2 border-white border-t-transparent animate-spin"
                aria-hidden="true"
              ></span>
              Simpan Ambang
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
