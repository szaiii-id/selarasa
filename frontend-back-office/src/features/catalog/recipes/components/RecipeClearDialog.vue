<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';

const props = defineProps<{
  isOpen: boolean;
  isClearing: boolean;
  /** Lines that will be removed; the revision history keeps the snapshot. */
  itemCount: number;
  variantLabel: string;
  errorMessage: string | null;
  validationErrors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'clear', reason: string): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const reasonId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isClearing,
  onClose: () => emit('close'),
});

// ==========================================
// FORM
// ==========================================
const reason = ref('');

watch(
  () => props.isOpen,
  (isOpen) => {
    if (isOpen) reason.value = '';
  },
);

const serverReasonError = computed(() => props.validationErrors.reason?.[0] ?? null);

const localReasonError = computed(() => {
  const value = reason.value.trim();
  if (value === '') return null;
  if (value.length > 500) return 'Alasan maksimal 500 karakter.';
  return null;
});

const reasonError = computed(() => serverReasonError.value ?? localReasonError.value);

const canSubmit = computed(
  () => !props.isClearing && reason.value.trim() !== '' && reason.value.trim().length <= 500,
);

const close = (): void => {
  if (props.isClearing) return;
  emit('close');
};

const submit = (): void => {
  if (!canSubmit.value) return;
  emit('clear', reason.value.trim());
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
          tabindex="-1"
          class="w-full max-w-md bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none flex flex-col"
        >
          <!-- Header -->
          <div class="px-6 py-5 border-b border-white/60 flex items-start gap-3">
            <span class="w-10 h-10 shrink-0 rounded-2xl bg-error/10 text-error flex items-center justify-center">
              <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
              </svg>
            </span>
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">Kosongkan Resep?</h2>
              <p class="text-xs text-text-secondary mt-0.5 break-words">
                {{ variantLabel }}
              </p>
            </div>
          </div>

          <div class="px-6 py-4 space-y-4">
            <div class="rounded-xl border border-error/20 bg-error/10 p-3 text-[11px] text-error leading-relaxed">
              <strong class="block font-bold">{{ itemCount }} baris bahan akan dihapus.</strong>
              Resep dikosongkan sebagai versi baru; revisi lama tetap tersimpan di riwayat.
            </div>

            <div
              v-if="errorMessage"
              role="alert"
              class="rounded-xl border border-error/20 bg-error/10 p-3 text-[11px] text-error"
            >
              {{ errorMessage }}
            </div>

            <div>
              <label :for="reasonId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-1.5">
                Alasan pengosongan <span class="text-error" aria-hidden="true">*</span>
              </label>
              <textarea
                :id="reasonId"
                v-model="reason"
                rows="3"
                maxlength="500"
                placeholder="Mis. resep lama tidak lagi dipakai untuk varian ini."
                :aria-invalid="reasonError !== null"
                class="w-full px-3 py-2 rounded-xl bg-white/60 border border-white/70 text-xs outline-none focus-visible:ring-2 focus-visible:ring-primary/30 resize-y"
              ></textarea>
              <div class="mt-1 flex items-center justify-between gap-2">
                <p v-if="reasonError" role="alert" class="text-[10px] font-medium text-error">
                  {{ reasonError }}
                </p>
                <p v-else class="text-[10px] text-text-secondary">Wajib diisi, maksimal 500 karakter.</p>
                <span class="text-[10px] tabular-nums text-text-secondary shrink-0">{{ reason.length }}/500</span>
              </div>
            </div>
          </div>

          <!-- Footer -->
          <div class="px-6 py-4 border-t border-white/60 flex justify-end gap-3">
            <button
              type="button"
              :disabled="isClearing"
              @click="close"
              class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
            >
              Batal
            </button>
            <button
              type="button"
              :disabled="!canSubmit"
              @click="submit"
              class="px-5 py-2.5 rounded-xl bg-error text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center gap-2"
            >
              <svg
                v-if="isClearing"
                class="w-3.5 h-3.5 animate-spin"
                fill="none"
                viewBox="0 0 24 24"
                aria-hidden="true"
              >
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
              </svg>
              {{ isClearing ? 'Mengosongkan…' : 'Kosongkan Resep' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
