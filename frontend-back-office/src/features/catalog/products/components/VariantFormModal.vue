<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import { formatMoneyInput, normalizeMoneyInput } from '@/features/catalog/products/utils/money';
import type {
  ProductVariant,
  VariantPayload,
} from '@/features/catalog/products/types/product';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  /** Null creates a variant; a row edits it. */
  variantToEdit: ProductVariant | null;
  /** False for inventory: the template price field is never rendered. */
  canWrite: boolean;
  errors: Record<string, string[]>;
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: VariantPayload): void;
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
interface VariantForm {
  name: string;
  sku: string;
  default_price: string;
  is_active: boolean;
  sort_order: number;
}

const emptyForm = (): VariantForm => ({
  name: '',
  sku: '',
  default_price: '',
  is_active: true,
  sort_order: 0,
});

const form = ref<VariantForm>(emptyForm());

const isEditing = computed(() => props.variantToEdit !== null);
const normalizedPrice = computed(() => normalizeMoneyInput(form.value.default_price));

const priceIsInvalid = computed(() => {
  if (!props.canWrite) return false;
  if (form.value.default_price.trim() === '') return !isEditing.value;
  return normalizedPrice.value === null;
});

const isValid = computed(() => {
  const name = form.value.name.trim();
  const sku = form.value.sku.trim();
  const order = Number(form.value.sort_order);

  return (
    name.length > 0 &&
    name.length <= 100 &&
    sku.length > 0 &&
    sku.length <= 100 &&
    !priceIsInvalid.value &&
    Number.isInteger(order) &&
    order >= 0
  );
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    const editing = props.variantToEdit;
    form.value = editing
      ? {
          name: editing.name,
          sku: editing.sku,
          default_price: formatMoneyInput(editing.default_price),
          is_active: editing.is_active,
          sort_order: editing.sort_order,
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

  const payload: VariantPayload = {
    name: form.value.name.trim(),
    sku: form.value.sku.trim().toUpperCase(),
    is_active: form.value.is_active,
    sort_order: Number(form.value.sort_order),
  };

  if (props.canWrite && normalizedPrice.value !== null) {
    payload.default_price = normalizedPrice.value;
  }

  emit('submit', payload);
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
                {{ isEditing ? 'Edit Variant' : 'Add Variant' }}
              </h2>
              <p class="text-xs text-text-secondary mt-0.5">
                {{ isEditing ? 'Update this variant or its template price' : 'A new variant starts with the template price' }}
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

            <!-- Name + SKU -->
            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="variant-name" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Name <span class="text-error">*</span>
                </label>
                <input
                  id="variant-name"
                  v-model="form.name"
                  type="text"
                  name="name"
                  autocomplete="off"
                  placeholder="e.g., Large"
                  maxlength="100"
                  :aria-invalid="!!errors.name"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.name ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.name" class="mt-1.5 text-[11px] text-error font-medium">{{ errors.name[0] }}</p>
              </div>

              <div>
                <label for="variant-sku" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  SKU <span class="text-error">*</span>
                </label>
                <input
                  id="variant-sku"
                  v-model="form.sku"
                  type="text"
                  name="sku"
                  autocomplete="off"
                  placeholder="e.g., NASI-LARGE"
                  maxlength="100"
                  :aria-invalid="!!errors.sku"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm font-mono uppercase outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.sku ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.sku" class="mt-1.5 text-[11px] text-error font-medium">{{ errors.sku[0] }}</p>
              </div>
            </div>

            <!-- Template price + sort order -->
            <div class="flex flex-wrap items-end gap-4">
              <div v-if="canWrite" class="flex-1 min-w-[160px]">
                <label for="variant-price" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Template price <span v-if="!isEditing" class="text-error">*</span>
                </label>
                <input
                  id="variant-price"
                  v-model="form.default_price"
                  type="text"
                  inputmode="decimal"
                  name="default_price"
                  placeholder="e.g., 30000"
                  :aria-invalid="priceIsInvalid || !!errors.default_price"
                  :aria-describedby="errors.default_price || priceIsInvalid ? 'variant-price-error' : 'variant-price-hint'"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.default_price || priceIsInvalid ? 'border-error' : 'border-white/70'"
                />
                <p
                  v-if="errors.default_price"
                  id="variant-price-error"
                  class="mt-1.5 text-[11px] text-error font-medium"
                >
                  {{ errors.default_price[0] }}
                </p>
                <p
                  v-else-if="priceIsInvalid"
                  id="variant-price-error"
                  class="mt-1.5 text-[11px] text-error font-medium"
                >
                  Enter an amount with at most two decimals.
                </p>
                <p v-else id="variant-price-hint" class="mt-1.5 text-[10px] text-text-secondary">
                  {{ normalizedPrice ? `Sent as ${normalizedPrice}` : 'Sent as a decimal string, e.g. 30000.00' }}
                </p>
              </div>

              <div class="flex-1 min-w-[140px]">
                <label for="variant-sort" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Sort order
                </label>
                <input
                  id="variant-sort"
                  v-model.number="form.sort_order"
                  type="number"
                  name="sort_order"
                  min="0"
                  step="1"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                />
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
                {{ isEditing ? 'Save changes' : 'Create variant' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
