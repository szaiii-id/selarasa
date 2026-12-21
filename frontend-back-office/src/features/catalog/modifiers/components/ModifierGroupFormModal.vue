<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type {
  ModifierGroup,
  ModifierGroupPayload,
  ModifierSelectionType,
} from '../types/modifier';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  groupToEdit: ModifierGroup | null;
  errors: Record<string, string[]>;
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: ModifierGroupPayload): void;
}>();

const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

interface GroupForm {
  name: string;
  selection_type: ModifierSelectionType;
  min_select: number;
  max_select: number;
  sort_order: number;
  is_active: boolean;
}

const emptyForm = (): GroupForm => ({
  name: '',
  selection_type: 'single',
  min_select: 0,
  max_select: 1,
  sort_order: 0,
  is_active: true,
});

const form = ref<GroupForm>(emptyForm());
const isEditing = computed(() => props.groupToEdit !== null);

const isValid = computed(() => {
  const name = form.value.name.trim();
  const min = Number(form.value.min_select);
  const max = Number(form.value.max_select);

  return (
    name.length > 0 &&
    name.length <= 100 &&
    Number.isInteger(min) &&
    min >= 0 &&
    Number.isInteger(max) &&
    max >= min &&
    (form.value.selection_type !== 'single' || max <= 1)
  );
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    const editing = props.groupToEdit;
    form.value = editing
      ? {
          name: editing.name,
          selection_type: editing.selection_type,
          min_select: editing.min_select,
          max_select: editing.max_select,
          sort_order: editing.sort_order,
          is_active: editing.is_active,
        }
      : emptyForm();
  },
  { immediate: true },
);

// A single-select group can never allow more than one option.
watch(
  () => form.value.selection_type,
  (type) => {
    if (type === 'single' && form.value.max_select > 1) {
      form.value.max_select = 1;
    }
  },
);

const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  emit('submit', {
    name: form.value.name.trim(),
    selection_type: form.value.selection_type,
    min_select: Number(form.value.min_select),
    max_select: Number(form.value.max_select),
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
          class="w-full max-w-lg bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none max-h-[90vh] flex flex-col"
        >
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between shrink-0">
            <div>
              <h2 :id="titleId" class="text-lg font-bold">
                {{ isEditing ? 'Edit Modifier Group' : 'Add Modifier Group' }}
              </h2>
              <p class="text-xs text-text-secondary mt-0.5">
                Group options such as milk choice, sugar level or toppings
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
              <label for="modifier-group-name" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Name <span class="text-error">*</span>
              </label>
              <input
                id="modifier-group-name"
                v-model="form.name"
                type="text"
                name="name"
                autocomplete="off"
                maxlength="100"
                placeholder="e.g., Pilihan Susu"
                :aria-invalid="!!errors.name"
                :aria-describedby="errors.name ? 'modifier-group-name-error' : undefined"
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="errors.name ? 'border-error' : 'border-white/70'"
              />
              <p v-if="errors.name" id="modifier-group-name-error" class="mt-1.5 text-[11px] text-error font-medium">
                {{ errors.name[0] }}
              </p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="modifier-group-type" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Selection type
                </label>
                <select
                  id="modifier-group-type"
                  v-model="form.selection_type"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                >
                  <option value="single">Single choice</option>
                  <option value="multiple">Multiple choice</option>
                </select>
              </div>

              <div>
                <label for="modifier-group-sort" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Sort order
                </label>
                <input
                  id="modifier-group-sort"
                  v-model.number="form.sort_order"
                  type="number"
                  min="0"
                  step="1"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                />
              </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="modifier-group-min" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Min select
                </label>
                <input
                  id="modifier-group-min"
                  v-model.number="form.min_select"
                  type="number"
                  min="0"
                  step="1"
                  :aria-invalid="!!errors.min_select"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.min_select ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.min_select" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.min_select[0] }}
                </p>
              </div>

              <div>
                <label for="modifier-group-max" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Max select
                </label>
                <input
                  id="modifier-group-max"
                  v-model.number="form.max_select"
                  type="number"
                  min="0"
                  step="1"
                  :max="form.selection_type === 'single' ? 1 : undefined"
                  :aria-invalid="!!errors.max_select"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.max_select ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.max_select" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.max_select[0] }}
                </p>
              </div>
            </div>

            <p class="text-[10px] text-text-secondary">
              Effective limits per product come from the product override, falling back to these values.
            </p>

            <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
              <input
                v-model="form.is_active"
                type="checkbox"
                class="w-4 h-4 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              />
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
                {{ isEditing ? 'Save changes' : 'Create group' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
