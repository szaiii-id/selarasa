<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type {
  ProductCategory,
  ProductCategoryPayload,
} from '@/features/catalog/categories/types/productCategory';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  categoryToEdit: ProductCategory | null;
  /** Whole category list, used to build the parent dropdown. */
  parentOptions: ProductCategory[];
  errors: Record<string, string[]>;
  /** Non-field failure, e.g. a 409 conflict from the backend. */
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: ProductCategoryPayload): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

// ==========================================
// FORM STATE
// ==========================================
interface CategoryForm {
  name: string;
  parent_id: string;
  sort_order: number;
  is_active: boolean;
}

const emptyForm = (): CategoryForm => ({
  name: '',
  parent_id: '',
  sort_order: 0,
  is_active: true,
});

const form = ref<CategoryForm>(emptyForm());

const isEditing = computed(() => props.categoryToEdit !== null);

/**
 * Only level-0 categories can be parents (the API caps the tree at two
 * levels) and a category can never be its own parent.
 */
const allowedParentOptions = computed(() =>
  props.parentOptions.filter(
    (category) =>
      category.parent_id === null && category.id !== props.categoryToEdit?.id,
  ),
);

const isValid = computed(() => {
  const name = form.value.name.trim();
  const order = Number(form.value.sort_order);
  return name.length > 0 && name.length <= 100 && Number.isInteger(order) && order >= 0;
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    const editing = props.categoryToEdit;
    form.value = editing
      ? {
          name: editing.name,
          parent_id: editing.parent_id !== null ? String(editing.parent_id) : '',
          sort_order: editing.sort_order,
          is_active: editing.is_active,
        }
      : emptyForm();
  },
  { immediate: true },
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  emit('submit', {
    name: form.value.name.trim(),
    parent_id: form.value.parent_id === '' ? null : Number(form.value.parent_id),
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
          <!-- Header -->
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between shrink-0">
            <div>
              <h2 :id="titleId" class="text-lg font-bold">
                {{ isEditing ? 'Edit Category' : 'Add Category' }}
              </h2>
              <p class="text-xs text-text-secondary mt-0.5">
                {{
                  isEditing
                    ? 'Update this category or move it in the hierarchy'
                    : 'Create a parent category or a subcategory'
                }}
              </p>
            </div>
            <button
              type="button"
              aria-label="Close dialog"
              @click="handleClose"
              class="w-8 h-8 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- Body -->
          <form class="px-6 py-5 space-y-4 overflow-y-auto overscroll-contain" @submit.prevent="handleSubmit">
            <!-- General error (409 / network) -->
            <div
              v-if="generalError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex gap-2"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
                />
              </svg>
              <span>{{ generalError }}</span>
            </div>

            <!-- Name -->
            <div>
              <label
                for="menu-category-name"
                class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2"
              >
                Name <span class="text-error">*</span>
              </label>
              <input
                id="menu-category-name"
                v-model="form.name"
                type="text"
                name="name"
                autocomplete="off"
                placeholder="e.g., Traditional Drink"
                maxlength="100"
                :aria-invalid="!!errors.name"
                :aria-describedby="
                  errors.name ? 'menu-category-name-error' : 'menu-category-name-hint'
                "
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="errors.name ? 'border-error' : 'border-white/70'"
              />
              <p
                v-if="errors.name"
                id="menu-category-name-error"
                class="mt-1.5 text-[11px] text-error font-medium"
              >
                {{ errors.name[0] }}
              </p>
              <p v-else id="menu-category-name-hint" class="mt-1.5 text-[10px] text-text-secondary">
                {{ form.name.length }}/100 characters
              </p>
            </div>

            <!-- Parent -->
            <div>
              <label
                for="menu-category-parent"
                class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2"
              >
                Parent category
              </label>
              <select
                id="menu-category-parent"
                v-model="form.parent_id"
                name="parent_id"
                aria-label="Parent category"
                :aria-invalid="!!errors.parent_id"
                :aria-describedby="
                  errors.parent_id ? 'menu-category-parent-error' : 'menu-category-parent-hint'
                "
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="errors.parent_id ? 'border-error' : 'border-white/70'"
              >
                <option value="">No parent (top level)</option>
                <option
                  v-for="option in allowedParentOptions"
                  :key="option.id"
                  :value="String(option.id)"
                >
                  {{ option.name }}
                </option>
              </select>
              <p
                v-if="errors.parent_id"
                id="menu-category-parent-error"
                class="mt-1.5 text-[11px] text-error font-medium"
              >
                {{ errors.parent_id[0] }}
              </p>
              <p
                v-else
                id="menu-category-parent-hint"
                class="mt-1.5 text-[10px] text-text-secondary"
              >
                Subcategories cannot become parents.
              </p>
            </div>

            <!-- Sort order + active -->
            <div class="flex flex-wrap items-end gap-4">
              <div class="flex-1 min-w-[140px]">
                <label
                  for="menu-category-sort"
                  class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2"
                >
                  Sort order
                </label>
                <input
                  id="menu-category-sort"
                  v-model.number="form.sort_order"
                  type="number"
                  name="sort_order"
                  min="0"
                  step="1"
                  :aria-invalid="!!errors.sort_order"
                  :aria-describedby="
                    errors.sort_order ? 'menu-category-sort-error' : undefined
                  "
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.sort_order ? 'border-error' : 'border-white/70'"
                />
                <p
                  v-if="errors.sort_order"
                  id="menu-category-sort-error"
                  class="mt-1.5 text-[11px] text-error font-medium"
                >
                  {{ errors.sort_order[0] }}
                </p>
              </div>

              <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
                <input
                  v-model="form.is_active"
                  type="checkbox"
                  name="is_active"
                  class="w-4 h-4 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                />
                <span class="text-sm font-semibold">Active</span>
              </label>
            </div>
            <p v-if="errors.is_active" class="text-[11px] text-error font-medium">
              {{ errors.is_active[0] }}
            </p>

            <!-- Footer -->
            <div class="pt-4 border-t border-white/60 flex justify-end gap-3">
              <button
                type="button"
                @click="handleClose"
                :disabled="isLoading"
                class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                :disabled="isLoading || !isValid"
                class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
              >
                <svg v-if="isLoading" class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                  <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                  <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                </svg>
                {{ isEditing ? 'Save changes' : 'Create category' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
