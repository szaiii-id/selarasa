<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type {
  ModifierOption,
  OutletModifierSetting,
  OutletModifierSettingPayload,
} from '../types/modifier';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  option: ModifierOption | null;
  setting: OutletModifierSetting | null;
  errors: Record<string, string[]>;
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: OutletModifierSettingPayload): void;
}>();

const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);
const PRICE_PATTERN = /^\d{1,16}(\.\d{1,2})?$/;

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

interface SettingForm {
  price_delta: string;
  is_available: boolean;
  unavailable_reason: string;
}

const form = ref<SettingForm>({ price_delta: '', is_available: true, unavailable_reason: '' });

const isValid = computed(
  () =>
    PRICE_PATTERN.test(form.value.price_delta) &&
    (form.value.is_available || form.value.unavailable_reason.length <= 255),
);

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    form.value = {
      price_delta: props.setting?.price_delta ?? '',
      is_available: props.setting?.is_available ?? true,
      unavailable_reason: props.setting?.unavailable_reason ?? '',
    };
  },
  { immediate: true },
);

const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  emit('submit', {
    price_delta: form.value.price_delta,
    is_available: form.value.is_available,
    unavailable_reason: form.value.is_available
      ? null
      : form.value.unavailable_reason.trim() || null,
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
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between shrink-0">
            <div>
              <h2 :id="titleId" class="text-lg font-bold">Outlet Setting</h2>
              <p class="text-xs text-text-secondary mt-0.5">
                {{ option?.name }} - price delta and availability for this outlet
              </p>
            </div>
            <button
              type="button"
              aria-label="Close dialog"
              class="w-8 h-8 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="handleClose"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <form class="px-6 py-5 space-y-4 overflow-y-auto overscroll-contain" @submit.prevent="handleSubmit">
            <div
              v-if="generalError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error"
            >
              {{ generalError }}
            </div>

            <div>
              <label for="modifier-outlet-price" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Outlet price delta <span class="text-error">*</span>
              </label>
              <input
                id="modifier-outlet-price"
                v-model="form.price_delta"
                type="text"
                inputmode="decimal"
                placeholder="0.00"
                :aria-invalid="!!errors.price_delta"
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="errors.price_delta ? 'border-error' : 'border-white/70'"
              />
              <p v-if="errors.price_delta" class="mt-1.5 text-[11px] text-error font-medium">
                {{ errors.price_delta[0] }}
              </p>
              <p v-else class="mt-1.5 text-[10px] text-text-secondary">
                Template: {{ option?.default_price_delta ?? '-' }} (not a fallback).
              </p>
            </div>

            <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
              <input v-model="form.is_available" type="checkbox" class="w-4 h-4 rounded accent-primary" />
              <span class="text-sm font-semibold">Available at this outlet</span>
            </label>

            <div v-if="!form.is_available">
              <label for="modifier-outlet-reason" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Unavailable reason
              </label>
              <input
                id="modifier-outlet-reason"
                v-model="form.unavailable_reason"
                type="text"
                maxlength="255"
                placeholder="e.g., Sold out"
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
              />
            </div>

            <div class="pt-4 border-t border-white/60 flex justify-end gap-3">
              <button
                type="button"
                :disabled="isLoading"
                class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
                @click="handleClose"
              >
                Cancel
              </button>
              <button
                type="submit"
                :disabled="isLoading || !isValid"
                class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed"
              >
                Save setting
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
