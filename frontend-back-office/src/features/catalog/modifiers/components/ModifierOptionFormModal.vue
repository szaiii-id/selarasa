<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { ModifierOption, ModifierOptionPayload } from '../types/modifier';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  optionToEdit: ModifierOption | null;
  errors: Record<string, string[]>;
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: ModifierOptionPayload): void;
}>();

const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);
const PRICE_PATTERN = /^\d{1,16}(\.\d{1,2})?$/;

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

interface OptionForm {
  name: string;
  default_price_delta: string;
  sort_order: number;
  is_active: boolean;
}

const emptyForm = (): OptionForm => ({
  name: '',
  default_price_delta: '0.00',
  sort_order: 0,
  is_active: true,
});

const form = ref<OptionForm>(emptyForm());
const isEditing = computed(() => props.optionToEdit !== null);

const isValid = computed(() => {
  const name = form.value.name.trim();
  return (
    name.length > 0 &&
    name.length <= 100 &&
    PRICE_PATTERN.test(form.value.default_price_delta) &&
    Number.isInteger(Number(form.value.sort_order)) &&
    Number(form.value.sort_order) >= 0
  );
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    const editing = props.optionToEdit;
    form.value = editing
      ? {
          name: editing.name,
          default_price_delta: editing.default_price_delta ?? '0.00',
          sort_order: editing.sort_order,
          is_active: editing.is_active,
        }
      : emptyForm();
  },
  { immediate: true },
);

const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  emit('submit', {
    name: form.value.name.trim(),
    default_price_delta: form.value.default_price_delta,
    sort_order: Number(form.value.sort_order),
    is_active: form.value.is_active,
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
              <h2 :id="titleId" class="text-lg font-bold">
                {{ isEditing ? 'Edit Modifier Option' : 'Add Modifier Option' }}
              </h2>
              <p class="text-xs text-text-secondary mt-0.5">
                The default price delta only seeds the outlet setting.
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
              <label for="modifier-option-name" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Name <span class="text-error">*</span>
              </label>
              <input
                id="modifier-option-name"
                v-model="form.name"
                type="text"
                maxlength="100"
                placeholder="e.g., Oat Milk"
                :aria-invalid="!!errors.name"
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="errors.name ? 'border-error' : 'border-white/70'"
              />
              <p v-if="errors.name" class="mt-1.5 text-[11px] text-error font-medium">{{ errors.name[0] }}</p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="modifier-option-price" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Default price delta
                </label>
                <input
                  id="modifier-option-price"
                  v-model="form.default_price_delta"
                  type="text"
                  inputmode="decimal"
                  placeholder="0.00"
                  :aria-invalid="!!errors.default_price_delta"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.default_price_delta ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.default_price_delta" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.default_price_delta[0] }}
                </p>
              </div>

              <div>
                <label for="modifier-option-sort" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Sort order
                </label>
                <input
                  id="modifier-option-sort"
                  v-model.number="form.sort_order"
                  type="number"
                  min="0"
                  step="1"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                />
              </div>
            </div>

            <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
              <input v-model="form.is_active" type="checkbox" class="w-4 h-4 rounded accent-primary" />
              <span class="text-sm font-semibold">Active</span>
            </label>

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
                {{ isEditing ? 'Save changes' : 'Create option' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
